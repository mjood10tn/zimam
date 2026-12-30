package firewall

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io/fs"
	"net/netip"
	"os"
	"slices"
	"strconv"
	"strings"
	"time"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/changes"
	"github.com/mjood10tn/zimam/agent/internal/configtx"
	"github.com/mjood10tn/zimam/agent/internal/paths"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
)

// Window is how long the owner has to confirm a firewall change (R06-D1,
// OQ2).
const Window = 120 * time.Second

func init() {
	changes.Register(changes.Firewall, changes.Hooks{Revert: Restore})
}

// webPorts are the ports Nginx serves; with the SSH ports they are the
// locked ports. Deny and limit rules together must not close them to every
// address.
var webPorts = []contract.TCPPort{80, 443}

// CheckLockout refuses deny and limit rules that together cover every IPv4 or
// every IPv6 address for an SSH port, 80 or 443: they would cut off the owner
// or every site, and the contract can't check it because the SSH ports, ssh,
// come from sshd -T.
func CheckLockout(ssh []contract.TCPPort, rules []contract.FirewallRule) error {
	f := contract.FieldErrors{}
	for _, port := range append(slices.Clone(ssh), webPorts...) {
		for _, fam := range families {
			var sources []netip.Prefix
			var from []int // the rules they come from
			for i, r := range rules {
				if r.Action == "allow" || r.Proto != "tcp" || port < r.PortFrom || port > r.PortTo {
					continue
				}
				from = append(from, i)
				if len(r.From) == 0 {
					sources = append(sources, fam.all)
				}
				for _, e := range r.From {
					if p, err := contract.ParseIPEntry(e); err == nil { // Validate refused the rest
						sources = append(sources, p)
					}
				}
			}
			if !covers(sources, fam.all) {
				continue
			}
			for _, i := range from {
				f[fmt.Sprintf("rules.%d.action", i)] = fmt.Sprintf("would %s port %d for every %s address, on its own or with other rules, and SSH or the sites need it", rules[i].Action, port, fam.name)
			}
		}
	}
	return f.Err()
}

// families are the two address families, each with the prefix of all of it.
var families = []struct {
	name string
	all  netip.Prefix
}{
	{"IPv4", netip.PrefixFrom(netip.IPv4Unspecified(), 0)},
	{"IPv6", netip.PrefixFrom(netip.IPv6Unspecified(), 0)},
}

// covers reports whether the prefixes of all's family together hold every
// address of it.
func covers(prefixes []netip.Prefix, all netip.Prefix) bool {
	sorted := slices.DeleteFunc(slices.Clone(prefixes), func(p netip.Prefix) bool { return p.Addr().Is4() != all.Addr().Is4() })
	slices.SortFunc(sorted, func(a, b netip.Prefix) int { return a.Addr().Compare(b.Addr()) })
	next := all.Addr() // the lowest address not yet held
	for _, p := range sorted {
		if next.Less(p.Addr()) {
			return false
		}
		last := p.Addr().AsSlice()
		for i := p.Bits(); i < len(last)*8; i++ {
			last[i/8] |= 0x80 >> (i % 8)
		}
		if a, _ := netip.AddrFromSlice(last); !a.Less(next) {
			if next = a.Next(); !next.IsValid() {
				return true
			}
		}
	}
	return false
}

// CheckNewSSHPorts refuses to move SSH to a port UFW's deny or reject rules,
// Zimam's or not, already close to a whole family, or to all of it but the
// addresses an earlier rule allows: the new port's allow rule would come after
// them.
func CheckNewSSHPorts(d sysexec.Deps, current, ports []contract.TCPPort) error {
	tuples, err := readTuples(d.Paths)
	if err != nil {
		return err
	}
	for _, port := range ports {
		for _, fam := range families {
			if slices.Contains(current, port) {
				continue
			}
			if t, ok := closed(tuples, port, fam.all); ok {
				return &contract.AgentError{Code: contract.ErrConflict, Message: fmt.Sprintf(
					"UFW's rule %s closes port %d to every %s address that no earlier rule allows, so a new SSH rule there would have no effect. Remove that rule first.", t, port, fam.name)}
			}
		}
	}
	return nil
}

// closed reports whether the deny rules for port together hold every address
// of the family, and returns the one that completes them, unless rules before
// it already allow the whole family (UFW stops at the first match).
func closed(tuples []tuple, port contract.TCPPort, all netip.Prefix) (tuple, bool) {
	v6 := all.Addr().Is6()
	var denied, allowed []netip.Prefix
	for _, t := range tuples {
		if t.IPv6 != v6 || !t.blanket() || !t.holds(port) {
			continue
		}
		src, err := contract.ParseIPEntry(t.From)
		if err != nil {
			continue
		}
		switch t.Action {
		case "deny", "reject":
			if denied = append(denied, src); covers(denied, all) {
				return t, true
			}
		case "allow", "limit":
			if allowed = append(allowed, src); covers(allowed, all) {
				return tuple{}, false
			}
		}
	}
	return tuple{}, false
}

// letsIn reports whether any rule of the family lets someone reach port: an
// allow or limit rule that no single deny rule before it covers.
func letsIn(tuples []tuple, port contract.TCPPort, v6 bool) bool {
	var denied []netip.Prefix
	for _, t := range tuples {
		if t.IPv6 != v6 || t.Proto != "tcp" && t.Proto != "any" || !t.holds(port) {
			continue
		}
		src, err := contract.ParseIPEntry(t.From)
		switch {
		case err != nil:
		case t.opens():
			if !slices.ContainsFunc(denied, func(p netip.Prefix) bool { return p.Bits() <= src.Bits() && p.Contains(src.Addr()) }) {
				return true
			}
		case t.blanket():
			denied = append(denied, src)
		}
	}
	return false
}

// lockedRules are the rules the agent keeps: one per SSH port, and http
// and https unless they exist already (Cloudflare mode narrows them, R06-D9).
func lockedRules(ssh []contract.TCPPort, tuples []tuple) []contract.FirewallRule {
	var out []contract.FirewallRule
	for _, port := range ssh {
		out = append(out, contract.FirewallRule{ID: contract.FirewallRuleID("ssh-" + strconv.Itoa(int(port))), Action: "allow", Proto: "tcp", PortFrom: port, PortTo: port, From: contract.IPList{}})
	}
	for _, r := range webRules(contract.IPList{}) {
		if !slices.ContainsFunc(tuples, func(t tuple) bool { return t.ID == r.ID }) {
			out = append(out, r)
		}
	}
	return out
}

// webRules are the locked http and https rules, allowing from these sources
// (anywhere when empty).
func webRules(from contract.IPList) []contract.FirewallRule {
	return []contract.FirewallRule{
		{ID: "http", Action: "allow", Proto: "tcp", PortFrom: 80, PortTo: 80, From: from},
		{ID: "https", Action: "allow", Proto: "tcp", PortFrom: 443, PortTo: 443, From: from},
	}
}

// isWebRule reports a tuple of the http or https rule. An untagged "allow
// 80 (or 443) from anywhere" counts too: it is the installer's rule not yet
// adopted, and left in place it would keep the port open to everyone. One from
// an app profile doesn't: UFW deletes it by the profile's name only. Nor does
// a narrowed one: it is the owner's, and deleteArgs wouldn't find it.
func isWebRule(t tuple) bool {
	if t.ID == "http" || t.ID == "https" {
		return true
	}
	return t.ID == "" && t.App == "" && t.Action == "allow" && t.Proto == "tcp" && (t.Port == "80" || t.Port == "443") && t.anywhere() && !t.narrowed()
}

// webRestricted reports an http or https rule that allows less than anywhere.
func webRestricted(tuples []tuple) bool {
	return slices.ContainsFunc(tuples, func(t tuple) bool { return (t.ID == "http" || t.ID == "https") && !t.anywhere() })
}

// WebRestricted reports whether the http or https rule allows less than
// anywhere: Cloudflare's origin restriction is on (R06-D9).
func WebRestricted(d sysexec.Deps) (bool, error) {
	tuples, err := readTuples(d.Paths)
	if err != nil {
		return false, err
	}
	return webRestricted(tuples), nil
}

// OpenWebRules lists, as "allow 80,443/tcp (Nginx Full)", what lets everyone
// reach port 80 or 443 and keeps Cloudflare's restriction from working: a rule
// for every address, several that hold every address together, or UFW's default
// policy. While the restriction is off, the web rules themselves aren't listed:
// turning it on replaces them. While it is on, they are: the owner added a
// plain one since, or turned IPv6 back on with an old one in user6.rules. A
// rule for one interface or for some addresses isn't listed.
func OpenWebRules(p paths.Paths) ([]string, error) {
	tuples, err := readTuples(p)
	if err != nil {
		return nil, err
	}
	v6, err := ipv6Enabled(p.UFWDefaults())
	if err != nil {
		return nil, err
	}
	policy, err := readSetting(p.UFWDefaults(), "DEFAULT_INPUT_POLICY")
	if err != nil && !errors.Is(err, fs.ErrNotExist) {
		return nil, err
	}
	restricted := webRestricted(tuples)
	var out []string
	add := func(s string) {
		if !slices.Contains(out, s) {
			out = append(out, s)
		}
	}
	for _, port := range webPorts {
		for _, fam := range families {
			var open []tuple
			var sources []netip.Prefix
			for _, t := range tuples {
				if t.IPv6 != fam.all.Addr().Is6() || !t.opens() || !t.blanket() || !t.holds(port) || isWebRule(t) && !(restricted && t.anywhere()) {
					continue
				}
				if src, err := contract.ParseIPEntry(t.From); err == nil {
					open, sources = append(open, t), append(sources, src)
				}
			}
			one := slices.ContainsFunc(open, tuple.anywhere)
			for _, t := range open {
				if t.anywhere() || !one && covers(sources, fam.all) {
					add(t.String())
				}
			}
			if _, shut := closed(tuples, port, fam.all); policy == "accept" && !shut && (v6 || fam.all.Addr().Is4()) {
				add("default allow incoming (sudo ufw default deny incoming closes it)")
			}
		}
	}
	return out, nil
}

// WebSources makes the http and https rules allow from these sources, or
// from anywhere when from is empty (R06-D9). It doesn't guard: cloudflare.mode
// runs it inside Guarded, and a range refresh runs it as it is.
func WebSources(ctx context.Context, d sysexec.Deps, from contract.IPList) error {
	calls, err := webSourceCalls(d.Paths, from)
	if err != nil {
		return err
	}
	return runCalls(ctx, d, calls)
}

// WebSourcesSet reports whether the http and https rules already allow exactly
// these sources. The error can be the reason why WebSources can't set them.
func WebSourcesSet(p paths.Paths, from contract.IPList) (bool, error) {
	calls, err := webSourceCalls(p, from)
	return err == nil && len(calls) == 0, err
}

func webSourceCalls(p paths.Paths, from contract.IPList) ([][]string, error) {
	tuples, err := readTuples(p)
	if err != nil {
		return nil, err
	}
	v6, err := ipv6Enabled(p.UFWDefaults())
	if err != nil {
		return nil, err
	}
	if !v6 { // UFW refuses an IPv6 source then
		from = slices.DeleteFunc(slices.Clone(from), func(e string) bool { return strings.Contains(e, ":") })
	}
	return webCalls(from, tuples, v6)
}

// webCalls adds the new web rules before deleting the old ones, so the sites
// never lose their ports. With the restriction on already, an untagged rule is
// one the owner added since: it stays, and the check
// cloudflare_ranges_fresh warns of it.
func webCalls(from contract.IPList, tuples []tuple, v6 bool) ([][]string, error) {
	want := webRules(from)
	calls, _, err := adds(want, tuples, v6)
	if err != nil {
		return nil, err
	}
	wanted := allSpecs(want)
	restricted := webRestricted(tuples)
	for _, t := range tuples {
		if t.ID == "" && restricted {
			continue
		}
		// An untagged rule a wanted spec matches was just adopted by adds.
		if isWebRule(t) && !slices.ContainsFunc(wanted, func(s spec) bool { return (s.ID == t.ID || t.ID == "") && s.matches(t) }) {
			args := deleteArgs(t)
			if restricted { // "from any" would take the owner's rule in the other family too
				args[slices.Index(args, "from")+1] = t.From
			}
			calls = appendOnce(calls, args)
		}
	}
	return calls, nil
}

// plan is the ufw calls that turn the tagged rules into the wanted ones:
// deletes first, then adds, so a rule that changed action isn't skipped as
// existing. Locked rules are never deleted here. It refuses rules that would
// close an SSH port, 80 or 443 together with rules Zimam didn't make, which
// CheckLockout doesn't see. A port that those close already is the owner's
// choice, but the last rule that still lets someone in over SSH stays.
func plan(want []contract.FirewallRule, tuples []tuple, v6 bool) ([][]string, error) {
	calls, kept := deletes(want, tuples)
	a, after, err := adds(want, kept, v6)
	if err != nil {
		return nil, err
	}
	var ssh []contract.TCPPort
	for _, r := range want {
		if strings.HasPrefix(string(r.ID), "ssh-") {
			ssh = append(ssh, r.PortFrom)
		}
	}
	for _, port := range append(slices.Clone(webPorts), ssh...) {
		for _, fam := range families {
			if _, before := closed(tuples, port, fam.all); before {
				continue
			}
			if t, ok := closed(after, port, fam.all); ok {
				return nil, &contract.AgentError{Code: contract.ErrConflict, Message: fmt.Sprintf(
					"These rules, together with UFW rules that Zimam didn't make, would close port %d to every %s address that no earlier rule allows, and SSH or the sites need it. The last one is %s.", port, fam.name, t)}
			}
		}
	}
	for _, fam := range families {
		in := func(list []tuple) bool {
			return slices.ContainsFunc(ssh, func(port contract.TCPPort) bool { return letsIn(list, port, fam.all.Addr().Is6()) })
		}
		if in(tuples) && !in(after) {
			return nil, &contract.AgentError{Code: contract.ErrConflict, Message: fmt.Sprintf(
				"This change would remove the last rule that lets anyone reach SSH over %s: UFW rules that Zimam didn't make close it to all others.", fam.name)}
		}
	}
	return append(calls, a...), nil
}

// deletes are the calls for the tagged rules, locked ones aside, that want
// doesn't have, and the rules left without them.
func deletes(want []contract.FirewallRule, tuples []tuple) (out [][]string, kept []tuple) {
	wanted := allSpecs(want)
	for _, t := range tuples {
		if t.ID == "" || contract.LockedFirewallRule(t.ID) || slices.ContainsFunc(wanted, func(s spec) bool { return s.ID == t.ID && s.matches(t) }) {
			kept = append(kept, t)
			continue
		}
		out = appendOnce(out, deleteArgs(t))
	}
	return out, kept
}

// adds are the wanted rules UFW lacks, in each family it handles, and the rules
// as they stand once those are added.
func adds(want []contract.FirewallRule, tuples []tuple, v6 bool) ([][]string, []tuple, error) {
	var out [][]string
	list := slices.Clone(tuples)
	for _, s := range allSpecs(want) {
		have := func(ipv6 bool) bool {
			return slices.ContainsFunc(tuples, func(t tuple) bool { return t.IPv6 == ipv6 && t.ID == s.ID && s.matches(t) })
		}
		var missing []bool // the families, as IPv6 or not
		for _, ipv6 := range []bool{false, true} {
			applies := !ipv6 || v6
			if s.Source.IsValid() {
				applies = s.Source.Addr().Is6() == ipv6
			}
			if applies && !have(ipv6) {
				missing = append(missing, ipv6)
			}
		}
		if len(missing) == 0 {
			continue
		}
		args := s.args()
		log := ""
		for i, t := range list {
			// With IPV6=no UFW neither loads nor lists user6.rules.
			if t.App != "" || t.IPv6 && !v6 || !s.samePlace(t) {
				continue
			}
			if t.ID == "" && slices.Contains(missing, t.IPv6) {
				if t.Action != string(s.Action) {
					return nil, nil, &contract.AgentError{Code: contract.ErrConflict, Message: fmt.Sprintf(
						"Rule %s would replace a %s rule for %s port %s that Zimam didn't make. Remove that rule first.", s.ID, t.Action, s.Proto, s.port())}
				}
				// The installer's rule, or the owner's own: adding the same spec
				// with a comment tags it in place ("Rule updated", spike).
				args = slices.DeleteFunc(args, func(a string) bool { return a == "prepend" })
				list[i].ID, list[i].Taken = s.ID, true
				missing = slices.DeleteFunc(missing, func(ipv6 bool) bool { return ipv6 == t.IPv6 })
			}
			// Without its log type the add would turn the rule's logging off.
			if t.Log != "" && t.Action == string(s.Action) {
				log = t.Log
			}
		}
		// A new deny goes first, so nothing comes before it. A tagged one stays
		// where it was, even with prepend.
		for _, ipv6 := range missing {
			if args[0] == "prepend" {
				list = slices.Insert(list, 0, s.tuple(ipv6))
			} else {
				list = append(list, s.tuple(ipv6))
			}
		}
		if log != "" {
			args = slices.Insert(args, slices.Index(args, "proto"), log)
		}
		out = appendOnce(out, args)
	}
	return out, list, checkEffect(list)
}

// checkEffect refuses a list in which one of Zimam's rules decides nothing,
// because one rule before it covers it and decides otherwise. Two rules that
// were both there already are left alone, or no other change could be saved;
// taking over the first of them changes nothing for the second. A locked rule is held only against a rule at its own place: an owner may close
// 80 and 443 with a rule of their own.
func checkEffect(list []tuple) error {
	for i, t := range list {
		if t.ID == "" {
			continue
		}
		j := slices.IndexFunc(list[:i], func(u tuple) bool { return u.shadows(t) })
		if j < 0 {
			continue
		}
		u := list[j]
		same := u.opens() == t.opens() && (t.Action != "limit" || u.Action == "limit")
		if same || !t.Added && !t.Taken && !u.Added || contract.LockedFirewallRule(t.ID) && (u.Proto != t.Proto || u.Port != t.Port || u.From != t.From) {
			continue
		}
		if u.ID != "" {
			return &contract.AgentError{Code: contract.ErrConflict, Message: fmt.Sprintf(
				"Rule %s would have no effect, because rule %s (%s) comes before it. Change or remove one of them.", t.ID, u.ID, u)}
		}
		return &contract.AgentError{Code: contract.ErrConflict, Message: fmt.Sprintf(
			"Rule %s would have no effect: UFW's rule %s, which Zimam didn't make, comes before it. Remove that rule first.", t.ID, u)}
	}
	return nil
}

func allSpecs(rules []contract.FirewallRule) []spec {
	var out []spec
	for _, r := range rules {
		out = append(out, specs(r)...)
	}
	return out
}

func appendOnce(list [][]string, args []string) [][]string {
	if slices.ContainsFunc(list, func(a []string) bool { return slices.Equal(a, args) }) {
		return list
	}
	return append(list, args)
}

// Check refuses rules that Apply would refuse before it runs ufw.
func Check(ctx context.Context, d sysexec.Deps, rules []contract.FirewallRule) error {
	_, err := prepare(ctx, d, rules)
	return err
}

// prepare checks the owner's rules and returns the ufw calls for them.
func prepare(ctx context.Context, d sysexec.Deps, rules []contract.FirewallRule) ([][]string, error) {
	ssh, err := SSHPorts(ctx, d)
	if err != nil {
		return nil, err
	}
	if err := CheckLockout(ssh, rules); err != nil {
		return nil, err
	}
	tuples, err := readTuples(d.Paths)
	if err != nil {
		return nil, err
	}
	v6, err := ipv6Enabled(d.Paths.UFWDefaults())
	if err != nil {
		return nil, err
	}
	return plan(append(slices.Clone(rules), lockedRules(ssh, tuples)...), tuples, v6)
}

// Apply makes the owner's rules, plus the locked ones, the tagged rules, as a
// guarded change. Every call is dry-run first, so a rule UFW refuses changes
// nothing.
func Apply(ctx context.Context, d sysexec.Deps, rules []contract.FirewallRule) (contract.ChangeID, time.Time, error) {
	calls, err := prepare(ctx, d, rules)
	if err != nil {
		return "", time.Time{}, err
	}
	for _, args := range calls {
		if err := runUFW(ctx, d, append([]string{"--dry-run"}, args...)...); err != nil {
			return "", time.Time{}, fmt.Errorf("ufw refused %s: %w", strings.Join(args, " "), err)
		}
	}
	return Guarded(ctx, d, func() error {
		for _, args := range calls {
			d.Logf("ufw %s", strings.Join(args, " "))
			if err := runUFW(ctx, d, args...); err != nil {
				return err
			}
		}
		return nil
	})
}

// AddSSHRules adds the locked rule of every SSH port that lacks one, before
// sshd moves to a new port (R06-D4).
func AddSSHRules(ctx context.Context, d sysexec.Deps, ports []contract.TCPPort) error {
	tuples, err := readTuples(d.Paths)
	if err != nil {
		return err
	}
	v6, err := ipv6Enabled(d.Paths.UFWDefaults())
	if err != nil {
		return err
	}
	calls, _, err := adds(lockedRules(ports, tuples)[:len(ports)], tuples, v6)
	if err != nil {
		return err
	}
	return runCalls(ctx, d, calls)
}

// RemoveStaleSSHRules deletes the locked rules of ports sshd no longer
// listens on, once the owner confirmed the SSH change (R06-D4).
func RemoveStaleSSHRules(ctx context.Context, d sysexec.Deps) error {
	ports, err := SSHPorts(ctx, d)
	if err != nil {
		return err
	}
	tuples, err := readTuples(d.Paths)
	if err != nil {
		return err
	}
	var calls [][]string
	for _, t := range tuples {
		port, ok := strings.CutPrefix(string(t.ID), "ssh-")
		if ok && !slices.ContainsFunc(ports, func(p contract.TCPPort) bool { return strconv.Itoa(int(p)) == port }) {
			calls = appendOnce(calls, deleteArgs(t))
		}
	}
	return runCalls(ctx, d, calls)
}

// runCalls dry-runs every call, then runs them.
func runCalls(ctx context.Context, d sysexec.Deps, calls [][]string) error {
	for _, args := range calls {
		if err := runUFW(ctx, d, append([]string{"--dry-run"}, args...)...); err != nil {
			return fmt.Errorf("ufw refused %s: %w", strings.Join(args, " "), err)
		}
	}
	for _, args := range calls {
		d.Logf("ufw %s", strings.Join(args, " "))
		if err := runUFW(ctx, d, args...); err != nil {
			return err
		}
	}
	return nil
}

// Guarded snapshots UFW's rules, starts a firewall change and applies it,
// reverting at once if applying fails. SSH port changes and Cloudflare's
// origin restriction use it too.
func Guarded(ctx context.Context, d sysexec.Deps, apply func() error) (contract.ChangeID, time.Time, error) {
	prev, err := Snapshot(d)
	if err != nil {
		return "", time.Time{}, err
	}
	id, deadline, err := changes.Begin(ctx, d, changes.Firewall, prev, Window)
	if err != nil {
		return "", time.Time{}, err
	}
	if err := apply(); err != nil {
		return "", time.Time{}, errors.Join(err, changes.Revert(ctx, d, id))
	}
	return id, deadline, nil
}

// rulesFile is one of UFW's rules files as it was.
type rulesFile struct {
	Content []byte      `json:"content"`
	Mode    fs.FileMode `json:"mode"`
	Missing bool        `json:"missing,omitempty"`
}

type rulesSnapshot struct {
	V4 rulesFile `json:"v4"`
	V6 rulesFile `json:"v6"`
}

// Snapshot copies user.rules and user6.rules: the whole files, so a revert
// is UFW's own state exactly (spike).
func Snapshot(d sysexec.Deps) ([]byte, error) {
	var s rulesSnapshot
	for _, f := range []struct {
		path string
		into *rulesFile
	}{{d.Paths.UFWUserRules(), &s.V4}, {d.Paths.UFWUser6Rules(), &s.V6}} {
		fi, err := os.Stat(f.path)
		if errors.Is(err, fs.ErrNotExist) {
			f.into.Missing = true
			continue
		}
		if err != nil {
			return nil, err
		}
		if f.into.Content, err = os.ReadFile(f.path); err != nil {
			return nil, err
		}
		f.into.Mode = fi.Mode().Perm()
	}
	return json.Marshal(s)
}

// Restore puts a snapshot's rules files back and reloads UFW, the revert of
// every firewall change.
func Restore(ctx context.Context, d sysexec.Deps, previous []byte) error {
	var s rulesSnapshot
	if err := json.Unmarshal(previous, &s); err != nil {
		return fmt.Errorf("firewall snapshot: %w", err)
	}
	var files []configtx.Change
	for _, f := range []struct {
		path string
		from rulesFile
	}{{d.Paths.UFWUserRules(), s.V4}, {d.Paths.UFWUser6Rules(), s.V6}} {
		if !f.from.Missing {
			files = append(files, configtx.RootFile(f.path, f.from.Content, f.from.Mode))
		}
	}
	return configtx.Apply(ctx, files, func(ctx context.Context) error {
		return configtx.RunTest(ctx, d.Run, sysexec.Cmd{Path: ufw, Args: []string{"reload"}})
	})
}
