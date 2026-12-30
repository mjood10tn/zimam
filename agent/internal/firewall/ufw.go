// Package firewall manages the UFW rules Zimam owns: the ones whose comment
// is zimam:<id> (R06-D3). Rules it didn't make are listed, never changed.
package firewall

import (
	"bufio"
	"bytes"
	"context"
	"encoding/hex"
	"errors"
	"fmt"
	"io/fs"
	"net/netip"
	"os"
	"slices"
	"strconv"
	"strings"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/paths"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
)

const (
	ufw  = "/usr/sbin/ufw"
	sshd = "/usr/sbin/sshd"
)

// commentPrefix tags the rules Zimam owns.
const commentPrefix = "zimam:"

// tuple is one "### tuple ###" line of user.rules or user6.rules: UFW's own
// record of a rule, with its comment hex-encoded (spike, Step 1).
type tuple struct {
	Action string // allow, deny, limit, or UFW's others for external rules
	Log    string // "log" or "log-all" for a logged rule, else ""
	Proto  string // tcp, udp, any
	Port   string // "22", "9000:9010", "80,443", "any"
	To     string // the destination: "0.0.0.0/0" or "::/0" unless narrowed
	SPort  string // the source port, "any" unless narrowed
	App    string // the UFW app profile the ports come from, such as "Nginx HTTP", else ""
	Dir    string // "in", or "in_<interface>"
	From   string // as UFW wrote it: "0.0.0.0/0", "::/0", "192.0.2.9", "203.0.113.0/24"
	IPv6   bool
	ID     contract.FirewallRuleID // "" when the comment isn't zimam:<id>
	Added  bool                    // set by adds: a new rule
	Taken  bool                    // set by adds: the owner's rule, taken over where it is
}

// anywhere reports a source of every address in its family.
func (t tuple) anywhere() bool { return t.From == "0.0.0.0/0" || t.From == "::/0" }

// narrowed reports a rule that isn't for everything sent to this server: one
// for forwarded traffic ("ufw route"), a destination, a source port or an
// interface.
func (t tuple) narrowed() bool {
	return strings.HasPrefix(t.Action, "route:") || t.To != "0.0.0.0/0" && t.To != "::/0" || t.SPort != "any" || t.Dir != "in"
}

// blanket reports a TCP rule narrowed by nothing but its port and source. A
// rule for a protocol without ports, such as esp, has "any" as its port too.
func (t tuple) blanket() bool { return (t.Proto == "tcp" || t.Proto == "any") && !t.narrowed() }

// String names the rule for the owner: "deny 2222/tcp (My SSH) from 192.0.2.9".
func (t tuple) String() string {
	s := t.Action + " " + t.Port + "/" + t.Proto
	if t.App != "" {
		s += " (" + t.App + ")"
	}
	if !t.anywhere() {
		s += " from " + t.From
	}
	return s
}

// opens reports a rule that lets connections in. A limit rule lets in what an
// allow rule would, only not as often.
func (t tuple) opens() bool { return t.Action == "allow" || t.Action == "limit" }

// holds reports whether the rule's ports include port.
func (t tuple) holds(port contract.TCPPort) bool { return t.holdsRange(port, port) }

func (t tuple) holdsRange(from, to contract.TCPPort) bool {
	if t.Port == "any" {
		return true
	}
	for part := range strings.SplitSeq(t.Port, ",") {
		if lo, hi := parsePorts(part); lo <= from && to <= hi {
			return true
		}
	}
	return false
}

// shadows reports whether everything u matches also matches t: where t comes
// first, u decides nothing.
func (t tuple) shadows(u tuple) bool {
	from, to := parsePorts(u.Port)
	if t.IPv6 != u.IPv6 || t.narrowed() || t.Proto != u.Proto && t.Proto != "any" || !t.holdsRange(from, to) {
		return false
	}
	wide, err := contract.ParseIPEntry(t.From)
	src, err2 := contract.ParseIPEntry(u.From)
	return err == nil && err2 == nil && wide.Bits() <= src.Bits() && wide.Contains(src.Addr())
}

// readTuples reads the rules of user.rules and, when it exists, user6.rules.
// With IPV6=no UFW may leave old rules in user6.rules, but it neither loads
// nor lists them and can't delete them, so they aren't read.
func readTuples(p paths.Paths) ([]tuple, error) {
	v6, err := ipv6Enabled(p.UFWDefaults())
	if err != nil {
		return nil, err
	}
	var out []tuple
	for _, f := range []struct {
		path string
		v6   bool
	}{{p.UFWUserRules(), false}, {p.UFWUser6Rules(), true}} {
		if f.v6 && !v6 {
			continue
		}
		b, err := os.ReadFile(f.path)
		if errors.Is(err, fs.ErrNotExist) {
			continue
		}
		if err != nil {
			return nil, err
		}
		out = append(out, parseTuples(b, f.v6)...)
	}
	return out, nil
}

// parseTuples reads "### tuple ### <action> <proto> <dport> <dst> <sport>
// <src> [<dapp> <sapp>] <direction> [comment=<hex>]". Only inbound rules
// count; Zimam manages no others.
func parseTuples(b []byte, v6 bool) []tuple {
	var out []tuple
	s := bufio.NewScanner(bytes.NewReader(b))
	for s.Scan() {
		rest, ok := strings.CutPrefix(s.Text(), "### tuple ### ")
		if !ok {
			continue
		}
		f := strings.Fields(rest)
		var comment string
		if n := len(f); n > 0 && strings.HasPrefix(f[n-1], "comment=") {
			c, err := hex.DecodeString(strings.TrimPrefix(f[n-1], "comment="))
			if err == nil {
				comment = string(c)
			}
			f = f[:n-1]
		}
		if len(f) < 7 || !strings.HasPrefix(f[len(f)-1], "in") {
			continue
		}
		// A logged rule's action carries how it logs: "deny_log", "deny_log-all".
		action, log, _ := strings.Cut(f[0], "_")
		t := tuple{Action: action, Log: log, Proto: f[1], Port: f[2], To: f[3], SPort: f[4], From: f[5], Dir: f[len(f)-1], IPv6: v6}
		if len(f) == 9 && f[6] != "-" {
			t.App = strings.ReplaceAll(f[6], "%20", " ")
		}
		if id, ok := strings.CutPrefix(comment, commentPrefix); ok && contract.FirewallRuleID(id).Validate() == nil {
			t.ID = contract.FirewallRuleID(id)
		}
		out = append(out, t)
	}
	return out
}

// ipv6Enabled reads IPV6= from /etc/default/ufw; UFW's default is yes.
func ipv6Enabled(path string) (bool, error) {
	v, err := readSetting(path, "IPV6")
	if errors.Is(err, fs.ErrNotExist) {
		return true, nil
	}
	return v == "yes", err
}

// readSetting returns a setting in lower case, since UFW takes any, or "". The
// last line counts, as it does for UFW.
func readSetting(path, key string) (string, error) {
	b, err := os.ReadFile(path)
	if err != nil {
		return "", err
	}
	value := ""
	for line := range strings.Lines(string(b)) {
		if v, ok := strings.CutPrefix(strings.TrimSpace(line), key+"="); ok {
			value = strings.ToLower(strings.Trim(v, `"'`))
		}
	}
	return value, nil
}

// spec is one UFW rule Zimam wants: a rule's ports and one of its sources
// (an invalid prefix means anywhere).
type spec struct {
	ID     contract.FirewallRuleID
	Action contract.FirewallAction
	Proto  contract.FirewallProto
	From   contract.TCPPort
	To     contract.TCPPort
	Source netip.Prefix
}

func (s spec) port() string {
	if s.From == s.To {
		return strconv.Itoa(int(s.From))
	}
	return strconv.Itoa(int(s.From)) + ":" + strconv.Itoa(int(s.To))
}

func (s spec) source() string {
	switch {
	case !s.Source.IsValid():
		return "any"
	case s.Source.IsSingleIP():
		return s.Source.Addr().String()
	}
	return s.Source.String()
}

// specs splits a rule into one spec per source.
func specs(r contract.FirewallRule) []spec {
	base := spec{ID: r.ID, Action: r.Action, Proto: r.Proto, From: r.PortFrom, To: r.PortTo}
	if len(r.From) == 0 {
		return []spec{base}
	}
	out := make([]spec, 0, len(r.From))
	for _, e := range r.From {
		p, err := contract.ParseIPEntry(e)
		if err != nil {
			continue // Validate refused it already
		}
		s := base
		s.Source = p
		out = append(out, s)
	}
	return out
}

// matches reports whether a tuple is this spec's rule in one family, the
// comment aside.
func (s spec) matches(t tuple) bool {
	if t.Action != string(s.Action) || t.Proto != string(s.Proto) || t.Port != s.port() {
		return false
	}
	if !s.Source.IsValid() {
		return t.anywhere()
	}
	p, err := contract.ParseIPEntry(t.From)
	return err == nil && p == s.Source
}

// samePlace reports whether a tuple that isn't narrowed has this spec's proto,
// ports and source, whatever its action. UFW keeps one plain rule there, and
// any app profile's rules beside it.
func (s spec) samePlace(t tuple) bool {
	u := s
	u.Action = contract.FirewallAction(t.Action)
	return !t.narrowed() && u.matches(t)
}

// tuple is the new rule UFW records for the spec in one family.
func (s spec) tuple(ipv6 bool) tuple {
	all := "0.0.0.0/0"
	if ipv6 {
		all = "::/0"
	}
	t := tuple{Action: string(s.Action), Proto: string(s.Proto), Port: s.port(), To: all, SPort: "any", Dir: "in", From: s.source(), IPv6: ipv6, ID: s.ID, Added: true}
	if !s.Source.IsValid() {
		t.From = all
	}
	return t
}

// args is the spec as ufw arguments, each a separate argument and never
// through a shell (R06-D3). New deny rules go first in their family's list,
// since UFW stops at the first match and appends by default (spike); allow
// and limit rules are appended.
func (s spec) args() []string {
	a := []string{string(s.Action), "proto", string(s.Proto), "from", s.source(), "to", "any", "port", s.port(), "comment", commentPrefix + string(s.ID)}
	if s.Action == "deny" {
		return append([]string{"prepend"}, a...)
	}
	return a
}

// deleteArgs deletes the rule a tuple records. UFW matches by spec and log
// type and ignores the comment; "from any" deletes both families.
func deleteArgs(t tuple) []string {
	from := t.From
	if t.anywhere() {
		from = "any"
	}
	args := []string{"delete", t.Action}
	if t.Log != "" {
		args = append(args, t.Log)
	}
	return append(args, "proto", t.Proto, "from", from, "to", "any", "port", t.Port)
}

// runUFW runs ufw. A delete that finds no rule exits 0 and only says so, once
// per family, so one that deleted in neither is made an error here. UFW says
// "Rules updated" instead of "Rule deleted" while it is inactive. A dry run
// never says that a rule is missing.
func runUFW(ctx context.Context, d sysexec.Deps, args ...string) error {
	res, err := d.Run.Run(ctx, sysexec.Cmd{Path: ufw, Args: args})
	if err != nil {
		return err
	}
	out := string(res.Stdout)
	if strings.Contains(out, "Could not delete non-existent rule") && !strings.Contains(out, "Rule deleted") && !strings.Contains(out, "Rules updated") {
		return fmt.Errorf("ufw found no rule for %s", strings.Join(args, " "))
	}
	return nil
}

// PrepareSSHD makes the directory sshd -t and -T refuse to run without.
// Under socket activation it exists only while ssh.service runs.
func PrepareSSHD(d sysexec.Deps) error {
	return os.MkdirAll(d.Paths.SSHDRunDir(), 0o755)
}

// SSHPorts reads the ports sshd listens on from sshd -T, the effective
// configuration whichever drop-in set them.
func SSHPorts(ctx context.Context, d sysexec.Deps) ([]contract.TCPPort, error) {
	if err := PrepareSSHD(d); err != nil {
		return nil, err
	}
	res, err := d.Run.Run(ctx, sysexec.Cmd{Path: sshd, Args: []string{"-T"}})
	if err != nil {
		return nil, fmt.Errorf("reading sshd's ports: %w", err)
	}
	return ParseSSHPorts(res.Stdout)
}

// ParseSSHPorts reads the ports from sshd -T's output. A ListenAddress with a
// port of its own overrides Port, and sshd -T prints every address it listens
// on with its port, so those lines win over the port lines.
func ParseSSHPorts(out []byte) ([]contract.TCPPort, error) {
	var ports, listen []contract.TCPPort
	for line := range strings.Lines(string(out)) {
		key, value, _ := strings.Cut(strings.TrimSpace(line), " ")
		port, into := value, &ports
		switch key {
		case "port":
		case "listenaddress":
			addr, _, _ := strings.Cut(value, " ") // "[::]:22 rdomain x"
			port, into = addr[strings.LastIndex(addr, ":")+1:], &listen
		default:
			continue
		}
		n, err := strconv.Atoi(port)
		if err != nil || contract.TCPPort(n).Validate() != nil {
			return nil, fmt.Errorf("sshd -T gave %s %q", key, value)
		}
		if !slices.Contains(*into, contract.TCPPort(n)) {
			*into = append(*into, contract.TCPPort(n))
		}
	}
	if len(ports) == 0 {
		return nil, errors.New("sshd -T gave no port")
	}
	if len(listen) > 0 {
		return listen, nil
	}
	return ports, nil
}
