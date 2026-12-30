package firewall

import (
	"context"
	"encoding/hex"
	"errors"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"testing"
	"time"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/paths"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
)

// tupleLine writes a user.rules tuple as UFW does.
func tupleLine(action, proto, port, src, comment string) string {
	dst := "0.0.0.0/0"
	if strings.Contains(src, ":") {
		dst = "::/0"
	}
	line := "### tuple ### " + action + " " + proto + " " + port + " " + dst + " any " + src + " in"
	if comment != "" {
		line += " comment=" + hex.EncodeToString([]byte(comment))
	}
	return line + "\n-A ufw-user-input -p " + proto + " --dport " + port + " -j ACCEPT\n"
}

// installerRules are installer step 6's rules, untagged, in both families.
func installerRules() (v4, v6 string) {
	for _, port := range []string{"22", "80", "443"} {
		v4 += tupleLine("allow", "tcp", port, "0.0.0.0/0", "")
		v6 += tupleLine("allow", "tcp", port, "::/0", "")
	}
	return v4, v6
}

type env struct {
	d   sysexec.Deps
	run *sysexec.FakeRunner
}

func newEnv(t *testing.T, v4, v6 string, scripts ...sysexec.Script) env {
	t.Helper()
	p := paths.Paths{Root: t.TempDir()}
	for _, dir := range []string{filepath.Dir(p.UFWUserRules()), filepath.Dir(p.UFWDefaults()), p.LocksDir()} {
		if err := os.MkdirAll(dir, 0o755); err != nil {
			t.Fatal(err)
		}
	}
	write := func(path, s string, mode os.FileMode) {
		if err := os.WriteFile(path, []byte(s), mode); err != nil {
			t.Fatal(err)
		}
	}
	write(p.UFWUserRules(), "*filter\n### RULES ###\n"+v4+"### END RULES ###\n", 0o640)
	write(p.UFWUser6Rules(), "*filter\n### RULES ###\n"+v6+"### END RULES ###\n", 0o640)
	write(p.UFWConf(), "ENABLED=yes\nLOGLEVEL=low\n", 0o644)
	write(p.UFWDefaults(), "IPV6=yes\n", 0o644)
	run := sysexec.NewFakeRunner(scripts...)
	return env{d: sysexec.Deps{Paths: p, Run: run, Logf: t.Logf, Now: func() time.Time { return time.Date(2026, 11, 24, 12, 0, 0, 0, time.UTC) }}, run: run}
}

func sshdT(ports ...string) sysexec.Script {
	out := "addressfamily any\n"
	for _, p := range ports {
		out += "port " + p + "\n"
	}
	return sysexec.Script{Path: sshd, Args: []string{"-T"}, Result: sysexec.Result{Stdout: []byte(out + "permitrootlogin prohibit-password\n")}}
}

func ufwScript(args ...string) sysexec.Script { return sysexec.Script{Path: ufw, Args: args} }

func appRule() contract.FirewallRule {
	return contract.FirewallRule{ID: "app", Action: "allow", Proto: "tcp", PortFrom: 8080, PortTo: 8080, From: contract.IPList{"203.0.113.0/24", "2001:db8::/32"}}
}

func TestPlanAddsAndDeletesOnlyTaggedRules(t *testing.T) {
	v4, v6 := installerRules()
	v4 += tupleLine("allow", "tcp", "9000", "0.0.0.0/0", "zimam:old")
	v6 += tupleLine("allow", "tcp", "9000", "::/0", "zimam:old")
	v4 += tupleLine("allow", "udp", "51820", "0.0.0.0/0", "wireguard") // the owner's own
	tuples := append(parseTuples([]byte(v4), false), parseTuples([]byte(v6), true)...)
	got, err := plan(append([]contract.FirewallRule{appRule()}, lockedRules([]contract.TCPPort{22}, tuples)...), tuples, true)
	if err != nil {
		t.Fatal(err)
	}
	want := [][]string{
		{"delete", "allow", "proto", "tcp", "from", "any", "to", "any", "port", "9000"},
		{"allow", "proto", "tcp", "from", "203.0.113.0/24", "to", "any", "port", "8080", "comment", "zimam:app"},
		{"allow", "proto", "tcp", "from", "2001:db8::/32", "to", "any", "port", "8080", "comment", "zimam:app"},
		// The installer's rules are tagged in place.
		{"allow", "proto", "tcp", "from", "any", "to", "any", "port", "22", "comment", "zimam:ssh-22"},
		{"allow", "proto", "tcp", "from", "any", "to", "any", "port", "80", "comment", "zimam:http"},
		{"allow", "proto", "tcp", "from", "any", "to", "any", "port", "443", "comment", "zimam:https"},
	}
	if !slices.EqualFunc(got, want, slices.Equal) {
		t.Errorf("plan =\n%q\nwant\n%q", got, want)
	}
}

func TestPlanIsEmptyWhenRulesMatch(t *testing.T) {
	v4 := tupleLine("allow", "tcp", "22", "0.0.0.0/0", "zimam:ssh-22") + tupleLine("allow", "tcp", "8080", "203.0.113.0/24", "zimam:app")
	v6 := tupleLine("allow", "tcp", "22", "::/0", "zimam:ssh-22") + tupleLine("allow", "tcp", "8080", "2001:db8::/32", "zimam:app")
	v4 += tupleLine("allow", "tcp", "80", "0.0.0.0/0", "zimam:http") + tupleLine("allow", "tcp", "443", "0.0.0.0/0", "zimam:https")
	tuples := append(parseTuples([]byte(v4), false), parseTuples([]byte(v6), true)...)
	got, err := plan(append([]contract.FirewallRule{appRule()}, lockedRules([]contract.TCPPort{22}, tuples)...), tuples, false)
	if err != nil || len(got) != 0 {
		t.Errorf("plan = %q, %v; want nothing to do", got, err)
	}
}

func TestDenyIsPrepended(t *testing.T) {
	r := contract.FirewallRule{ID: "block", Action: "deny", Proto: "tcp", PortFrom: 22, PortTo: 22, From: contract.IPList{"192.0.2.9", "2001:db8::9"}}
	got, err := plan([]contract.FirewallRule{r}, nil, true)
	if err != nil {
		t.Fatal(err)
	}
	for _, args := range got {
		if args[0] != "prepend" || args[5] == "192.0.2.9/32" {
			t.Errorf("deny args %q: want prepend and a bare address", args)
		}
	}
}

func TestLockedRulesAlwaysPresent(t *testing.T) {
	got := lockedRules([]contract.TCPPort{22, 2222}, nil)
	var ids []contract.FirewallRuleID
	for _, r := range got {
		ids = append(ids, r.ID)
	}
	if !slices.Equal(ids, []contract.FirewallRuleID{"ssh-22", "ssh-2222", "http", "https"}) {
		t.Errorf("locked = %v", ids)
	}
	// An http rule already there (Cloudflare mode narrows it) is left alone.
	cf := parseTuples([]byte(tupleLine("allow", "tcp", "80", "173.245.48.0/20", "zimam:http")), false)
	for _, r := range lockedRules([]contract.TCPPort{22}, cf) {
		if r.ID == "http" {
			t.Error("lockedRules replaces an existing http rule")
		}
	}
}

func TestRemovingSSHRuleRefused(t *testing.T) {
	// ssh-2222 is from a port sshd no longer uses: only the SSH change's
	// confirmation removes it, never firewall.rules.
	v4 := tupleLine("allow", "tcp", "2222", "0.0.0.0/0", "zimam:ssh-2222")
	tuples := parseTuples([]byte(v4), false)
	got, err := plan(lockedRules([]contract.TCPPort{22}, tuples), tuples, false)
	if err != nil {
		t.Fatal(err)
	}
	for _, args := range got {
		if args[0] == "delete" {
			t.Errorf("plan deletes a locked rule: %q", args)
		}
	}
}

func TestExternalRulesUntouched(t *testing.T) {
	v4 := tupleLine("deny", "tcp", "8080", "203.0.113.0/24", "")
	tuples := parseTuples([]byte(v4), false)
	_, err := plan([]contract.FirewallRule{appRule()}, tuples, false)
	var ae *contract.AgentError
	if !errors.As(err, &ae) || ae.Code != contract.ErrConflict {
		t.Errorf("plan over an external rule with another action = %v, want conflict", err)
	}
	other := parseTuples([]byte(tupleLine("allow", "udp", "53", "0.0.0.0/0", "")), false)
	got, err := plan(nil, other, false)
	if err != nil || len(got) != 0 {
		t.Errorf("plan touched an external rule: %q, %v", got, err)
	}
}

// UFW stops at the first rule that matches. It keeps an app profile's rule
// beside a plain one, and tagging the owner's own plain rule doesn't move it,
// so a rule that would come after a profile's rule that decides otherwise is
// refused, in either family. A rule for one interface or destination, or for
// forwarded traffic, decides nothing for the others.
func TestRulesBesideOthers(t *testing.T) {
	const v4, v6 = "0.0.0.0/0", "::/0"
	plain := func(action, src string) string { return tupleLine(action, "tcp", "25", src, "") }
	app := func(action, src string) string {
		return strings.Replace(plain(action, src), " in\n", " My%20App - in\n", 1)
	}
	onInterface := func(line string) string { return strings.Replace(line, " in\n", " in_eth9\n", 1) }
	toOneAddress := func(line string) string {
		return strings.Replace(line, "25 0.0.0.0/0 any", "25 192.0.2.1 any", 1)
	}
	const added, tagged, refused = "added", "tagged", "refused"
	for name, tc := range map[string]struct {
		action contract.FirewallAction
		v4, v6 string // with v6 empty, IPv6 is off
		want   string
	}{
		"allow, limit profile":                     {"allow", app("limit", v4), "", added},
		"allow, deny profile":                      {"allow", app("deny", v4), "", refused},
		"allow, reject profile":                    {"allow", app("reject", v4), "", refused},
		"allow, deny profile after a narrow one":   {"allow", plain("allow", "10.0.0.1") + app("deny", v4), "", refused},
		"own allow after a limit profile":          {"allow", app("limit", v4) + plain("allow", v4), "", tagged},
		"own allow, deny profile in IPv6":          {"allow", plain("allow", v4), app("deny", v6), refused},
		"limit, limit profile":                     {"limit", app("limit", v4), "", added},
		"limit, allow profile":                     {"limit", app("allow", v4), "", refused},
		"limit, deny profile":                      {"limit", app("deny", v4), "", refused},
		"deny, allow profile":                      {"deny", app("allow", v4), "", added},
		"own deny after an allow profile":          {"deny", app("allow", v4) + plain("deny", v4), "", refused},
		"own deny after a deny profile":            {"deny", app("deny", v4) + plain("deny", v4), "", tagged},
		"own deny before an allow profile":         {"deny", plain("deny", v4) + app("allow", v4), plain("deny", v6) + app("allow", v6), tagged},
		"own deny after a limit profile in IPv6":   {"deny", plain("deny", v4), app("limit", v6) + plain("deny", v6), refused},
		"own deny, only a profile in IPv6":         {"deny", plain("deny", v4), app("limit", v6), refused},
		"allow, deny on one interface":             {"allow", onInterface(plain("deny", v4)), "", added},
		"own allow, deny profile on one interface": {"allow", onInterface(app("deny", v4)) + plain("allow", v4), "", tagged},
		"deny, own deny on one interface":          {"deny", onInterface(plain("deny", v4)) + app("allow", v4), "", added},
		"deny, own deny to one address":            {"deny", toOneAddress(plain("deny", v4)) + app("allow", v4), "", added},
		"allow, route rules":                       {"allow", plain("route:allow", v4) + app("route:deny", v4), "", added},
	} {
		t.Run(name, func(t *testing.T) {
			tuples := append(parseTuples([]byte(tc.v4), false), parseTuples([]byte(tc.v6), true)...)
			calls, err := plan([]contract.FirewallRule{{ID: "r", Action: tc.action, Proto: "tcp", PortFrom: 25, PortTo: 25}}, tuples, tc.v6 != "")
			if tc.want == refused {
				var ae *contract.AgentError
				if !errors.As(err, &ae) || ae.Code != contract.ErrConflict || !strings.Contains(ae.Message, "no effect") || !strings.Contains(ae.Message, "(My App)") {
					t.Fatalf("plan = %q, %v; want a conflict that names the profile", calls, err)
				}
				return
			}
			want := []string{string(tc.action), "proto", "tcp", "from", "any", "to", "any", "port", "25", "comment", "zimam:r"}
			if tc.action == "deny" && tc.want == added {
				want = append([]string{"prepend"}, want...)
			}
			if err != nil || len(calls) != 1 || !slices.Equal(calls[0], want) {
				t.Errorf("plan = %q, %v; want %q", calls, err, want)
			}
		})
	}
}

// UFW would replace the owner's own IPv6 rule too, without a word. A rule left
// in user6.rules with IPV6=no is neither loaded nor listed, so it is ignored.
func TestOwnIPv6RuleWithAnotherAction(t *testing.T) {
	tuples := append(parseTuples([]byte(tupleLine("allow", "tcp", "22", "0.0.0.0/0", "")), false),
		parseTuples([]byte(tupleLine("deny", "tcp", "22", "::/0", "")), true)...)
	ssh := lockedRules([]contract.TCPPort{22}, nil)[:1]
	var ae *contract.AgentError
	if got, err := plan(ssh, tuples, true); !errors.As(err, &ae) || !strings.Contains(ae.Message, "would replace a deny rule") {
		t.Errorf("IPv6 on: plan = %q, %v; want a conflict", got, err)
	}
	if got, err := plan(ssh, tuples, false); err != nil || len(got) != 1 {
		t.Errorf("IPv6 off: plan = %q, %v; want the tag", got, err)
	}
}

// Zimam's rule is there in IPv4, before the profile's, and only the IPv6 one
// is missing: the profile's rule isn't in the way.
func TestProfileRuleAfterZimamsOwn(t *testing.T) {
	tuples := parseTuples([]byte(tupleLine("limit", "tcp", "25", "0.0.0.0/0", "zimam:mail")+
		"### tuple ### allow tcp 25 0.0.0.0/0 any 0.0.0.0/0 Postfix - in\n"), false)
	got, err := plan([]contract.FirewallRule{{ID: "mail", Action: "limit", Proto: "tcp", PortFrom: 25, PortTo: 25}}, tuples, true)
	if err != nil || len(got) != 1 {
		t.Errorf("plan = %q, %v; want one add", got, err)
	}
}

func TestRulesApplyToBothFamilies(t *testing.T) {
	// The v4 rule exists, the v6 one doesn't: "from any" adds it (UFW skips
	// the v4 one).
	tuples := parseTuples([]byte(tupleLine("allow", "tcp", "22", "0.0.0.0/0", "zimam:ssh-22")), false)
	ssh := lockedRules([]contract.TCPPort{22}, tuples)[:1]
	got, _ := plan(ssh, tuples, true)
	if len(got) != 1 || got[0][4] != "any" {
		t.Errorf("with IPv6 on: plan = %q, want one from-any add", got)
	}
	if got, _ := plan(ssh, tuples, false); len(got) != 0 {
		t.Errorf("with IPv6 off: plan = %q, want nothing", got)
	}
}

func TestDenyFromAnywhereOnLockedPortRefused(t *testing.T) {
	anywhere := func(action contract.FirewallAction, proto contract.FirewallProto, from, to contract.TCPPort, src ...string) contract.FirewallRule {
		return contract.FirewallRule{ID: "r", Action: action, Proto: proto, PortFrom: from, PortTo: to, From: contract.IPList(append([]string{}, src...))}
	}
	for name, tc := range map[string]struct {
		rule contract.FirewallRule
		ok   bool
	}{
		"deny range over 2222": {anywhere("deny", "tcp", 2000, 3000), false},
		"limit 443":            {anywhere("limit", "tcp", 443, 443), false},
		"deny 80":              {anywhere("deny", "tcp", 80, 80), false},
		"deny one address":     {anywhere("deny", "tcp", 22, 22, "192.0.2.9"), true},
		"allow 22":             {anywhere("allow", "tcp", 22, 22), true},
		"deny udp 443":         {anywhere("deny", "udp", 443, 443), true},
		"deny 3306":            {anywhere("deny", "tcp", 3306, 3306), true},
	} {
		err := CheckLockout([]contract.TCPPort{22, 2222}, []contract.FirewallRule{tc.rule})
		var ae *contract.AgentError
		switch {
		case tc.ok && err != nil:
			t.Errorf("%s: refused: %v", name, err)
		case !tc.ok && (!errors.As(err, &ae) || ae.Code != contract.ErrValidationFailed):
			t.Errorf("%s: CheckLockout = %v, want validation_failed", name, err)
		}
	}
}

func TestDryRunFailureChangesNothing(t *testing.T) {
	v4, v6 := installerRules()
	bad := ufwScript("--dry-run", "allow", "proto", "tcp", "from", "any", "to", "any", "port", "22", "comment", "zimam:ssh-22")
	bad.Result.ExitCode = 1
	e := newEnv(t, v4, v6, sshdT("22"), bad)
	_, _, err := Apply(context.Background(), e.d, nil)
	if err == nil {
		t.Fatal("Apply succeeded after a failed dry run")
	}
	for _, c := range e.run.Calls() {
		if c.Path == ufw && c.Args[0] != "--dry-run" || c.Path == "/usr/bin/systemd-run" {
			t.Errorf("ran %s %q after the dry run failed", c.Path, c.Args)
		}
	}
	if entries, _ := os.ReadDir(e.d.Paths.ChangesDir()); len(entries) != 0 {
		t.Errorf("left change records %v", entries)
	}
}

func TestApplyRunsDryRunsThenGuardedCalls(t *testing.T) {
	v4, v6 := installerRules()
	adopt := func(port, id string) []string {
		return []string{"allow", "proto", "tcp", "from", "any", "to", "any", "port", port, "comment", "zimam:" + id}
	}
	calls := [][]string{adopt("22", "ssh-22"), adopt("80", "http"), adopt("443", "https")}
	var scripts []sysexec.Script
	for _, c := range calls {
		scripts = append(scripts, ufwScript(append([]string{"--dry-run"}, c...)...), ufwScript(c...))
	}
	scripts = append(scripts, sysexec.Script{Path: "/usr/bin/systemd-run", AnyArgs: true}, sshdT("22"))
	e := newEnv(t, v4, v6, scripts...)
	id, deadline, err := Apply(context.Background(), e.d, []contract.FirewallRule{})
	if err != nil {
		t.Fatal(err)
	}
	if id.Validate() != nil || !deadline.Equal(e.d.Now().Add(Window)) {
		t.Errorf("Apply = %q, %v", id, deadline)
	}
	var sawTimer bool
	for _, c := range e.run.Calls() {
		switch {
		case c.Path == "/usr/bin/systemd-run":
			sawTimer = true
		case c.Path == ufw && c.Args[0] != "--dry-run" && !sawTimer:
			t.Errorf("ufw %q ran before the revert timer started", c.Args)
		}
		// TestArgvHasNoShell: every argument is a plain word.
		for _, a := range c.Args {
			if strings.ContainsAny(a, " ;|&$`'\"\n") {
				t.Errorf("%s argument %q", c.Path, a)
			}
		}
		if c.Path == "/bin/sh" || c.Path == "/usr/bin/bash" {
			t.Errorf("ran a shell: %v", c)
		}
	}
	if _, err := os.Stat(e.d.Paths.ChangeRecord(id)); err != nil {
		t.Errorf("no change record: %v", err)
	}
}

func TestRevertRestoresPreviousTaggedRules(t *testing.T) {
	v4, v6 := installerRules()
	e := newEnv(t, v4, v6, ufwScript("reload"))
	prev, err := Snapshot(e.d)
	if err != nil {
		t.Fatal(err)
	}
	before, _ := os.ReadFile(e.d.Paths.UFWUserRules())
	if err := os.WriteFile(e.d.Paths.UFWUserRules(), []byte("changed"), 0o640); err != nil {
		t.Fatal(err)
	}
	if err := Restore(context.Background(), e.d, prev); err != nil {
		t.Fatal(err)
	}
	after, _ := os.ReadFile(e.d.Paths.UFWUserRules())
	fi, _ := os.Stat(e.d.Paths.UFWUserRules())
	if string(after) != string(before) || fi.Mode().Perm() != 0o640 {
		t.Errorf("restored %q (%v)", after, fi.Mode())
	}
	if last := e.run.Calls()[len(e.run.Calls())-1]; last.Path != ufw || !slices.Equal(last.Args, []string{"reload"}) {
		t.Errorf("last call %v, want ufw reload", last)
	}
}

func TestStatusGroupsRules(t *testing.T) {
	v4, v6 := installerRules()
	v4 += tupleLine("allow", "tcp", "8080", "203.0.113.0/24", "zimam:app") + tupleLine("deny", "udp", "53", "198.51.100.7", "zimam:dns") +
		tupleLine("allow", "tcp", "22", "0.0.0.0/0", "zimam:ssh-22") + tupleLine("allow", "tcp", "9000:9010", "0.0.0.0/0", "zimam:range")
	v6 += tupleLine("allow", "tcp", "8080", "2001:db8::/32", "zimam:app") + tupleLine("allow", "tcp", "22", "::/0", "zimam:ssh-22")
	e := newEnv(t, v4, v6, ufwActiveScript())
	s, err := Status(context.Background(), e.d)
	if err != nil {
		t.Fatal(err)
	}
	if !s.Active || len(s.External) != 6 || len(s.Locked) != 1 || len(s.Rules) != 3 {
		t.Fatalf("status = %+v", s)
	}
	app := s.Rules[0]
	if app.ID != "app" || !slices.Equal(app.From, contract.IPList{"203.0.113.0/24", "2001:db8::/32"}) {
		t.Errorf("app = %+v", app)
	}
	if dns := s.Rules[1]; dns.Action != "deny" || dns.Proto != "udp" || !slices.Equal(dns.From, contract.IPList{"198.51.100.7"}) {
		t.Errorf("dns = %+v", dns)
	}
	if r := s.Rules[2]; r.PortFrom != 9000 || r.PortTo != 9010 || len(r.From) != 0 {
		t.Errorf("range = %+v", r)
	}
	if s.Locked[0].ID != "ssh-22" || len(s.Locked[0].From) != 0 {
		t.Errorf("locked = %+v", s.Locked)
	}
	// A status rule is valid params again, so the panel can round-trip it.
	if err := (&contract.FirewallRulesParams{Rules: s.Rules}).Validate(); err != nil {
		t.Errorf("status rules don't validate: %v", err)
	}
}

// ufw.conf can say ENABLED=yes while UFW isn't running (an LXD container
// installed with --skip-firewall): active is what ufw status says.
func TestStatusActiveIsUFWsOwnAnswer(t *testing.T) {
	inactive := ufwScript("status")
	inactive.Result.Stdout = []byte("Status: inactive\n")
	e := newEnv(t, "", "", inactive)
	if s, err := Status(context.Background(), e.d); err != nil || s.Active {
		t.Errorf("Status = active %v, %v; want inactive", s.Active, err)
	}
}

func TestSSHPorts(t *testing.T) {
	e := newEnv(t, "", "", sshdT("22", "2222", "22"))
	ports, err := SSHPorts(context.Background(), e.d)
	if err != nil || !slices.Equal(ports, []contract.TCPPort{22, 2222}) {
		t.Errorf("SSHPorts = %v, %v", ports, err)
	}
	// Without it sshd -T refuses to run (socket-activated ssh, seen on a VPS).
	if fi, err := os.Stat(e.d.Paths.SSHDRunDir()); err != nil || !fi.IsDir() {
		t.Errorf("SSHPorts left no %s: %v", e.d.Paths.SSHDRunDir(), err)
	}
	e = newEnv(t, "", "", sysexec.Script{Path: sshd, Args: []string{"-T"}, Result: sysexec.Result{Stdout: []byte("port 0\n")}})
	if _, err := SSHPorts(context.Background(), e.d); err == nil {
		t.Error("SSHPorts accepted port 0")
	}
	// A ListenAddress with a port of its own: sshd still prints Port, which
	// nothing listens on.
	ports, err = ParseSSHPorts([]byte("port 22\nlistenaddress 10.0.0.1:2222\n"))
	if err != nil || !slices.Equal(ports, []contract.TCPPort{2222}) {
		t.Errorf("ParseSSHPorts of a pinned port = %v, %v", ports, err)
	}
	if _, err := ParseSSHPorts([]byte("port 22\nlistenaddress 0.0.0.0\n")); err == nil || !strings.Contains(err.Error(), "listenaddress") {
		t.Errorf("a listenaddress without a port: %v", err)
	}
}

// sshd listens on a pinned port, so its rule is in use although no Port line
// names it: deleting it would lock the owner out.
func TestStaleRuleOfAPinnedPortStays(t *testing.T) {
	pinned := sysexec.Script{Path: sshd, Args: []string{"-T"}, Result: sysexec.Result{Stdout: []byte("port 22\nlistenaddress 203.0.113.10:2222\n")}}
	e := newEnv(t, tupleLine("allow", "tcp", "2222", "0.0.0.0/0", "zimam:ssh-2222"), tupleLine("allow", "tcp", "2222", "::/0", "zimam:ssh-2222"),
		pinned, sysexec.Script{Path: ufw, AnyArgs: true})
	if err := RemoveStaleSSHRules(context.Background(), e.d); err != nil {
		t.Fatal(err)
	}
	for _, c := range e.run.Calls() {
		if c.Path == ufw {
			t.Errorf("ran ufw %q", c.Args)
		}
	}
}

func TestOriginRestrictionReplacesWebRules(t *testing.T) {
	// The installer's untagged web rules would keep 80 and 443 open to
	// everyone, so they go too; the owner's other rules stay.
	v4, v6 := installerRules()
	v4 += tupleLine("allow", "tcp", "8080", "0.0.0.0/0", "")
	tuples := append(parseTuples([]byte(v4), false), parseTuples([]byte(v6), true)...)
	got, err := webCalls(contract.IPList{"173.245.48.0/20", "2400:cb00::/32"}, tuples, true)
	if err != nil {
		t.Fatal(err)
	}
	add := func(src, port, id string) []string {
		return []string{"allow", "proto", "tcp", "from", src, "to", "any", "port", port, "comment", "zimam:" + id}
	}
	del := func(port string) []string {
		return []string{"delete", "allow", "proto", "tcp", "from", "any", "to", "any", "port", port}
	}
	// Adds first, so the sites never lose their ports.
	want := [][]string{
		add("173.245.48.0/20", "80", "http"), add("2400:cb00::/32", "80", "http"),
		add("173.245.48.0/20", "443", "https"), add("2400:cb00::/32", "443", "https"),
		del("80"), del("443"),
	}
	if !slices.EqualFunc(got, want, slices.Equal) {
		t.Errorf("webCalls =\n%q\nwant\n%q", got, want)
	}

	// Lifting it again: anywhere first, then each range goes.
	cf := tupleLine("allow", "tcp", "80", "173.245.48.0/20", "zimam:http") + tupleLine("allow", "tcp", "443", "173.245.48.0/20", "zimam:https")
	tuples = parseTuples([]byte(cf), false)
	got, err = webCalls(contract.IPList{}, tuples, false)
	if err != nil {
		t.Fatal(err)
	}
	want = [][]string{
		add("any", "80", "http"), add("any", "443", "https"),
		{"delete", "allow", "proto", "tcp", "from", "173.245.48.0/20", "to", "any", "port", "80"},
		{"delete", "allow", "proto", "tcp", "from", "173.245.48.0/20", "to", "any", "port", "443"},
	}
	if !slices.EqualFunc(got, want, slices.Equal) {
		t.Errorf("webCalls =\n%q\nwant\n%q", got, want)
	}
}

func TestWebRestricted(t *testing.T) {
	v4, v6 := installerRules()
	e := newEnv(t, v4, v6)
	if on, err := WebRestricted(e.d); err != nil || on {
		t.Errorf("installer rules: WebRestricted = %v, %v", on, err)
	}
	e = newEnv(t, tupleLine("allow", "tcp", "443", "173.245.48.0/20", "zimam:https"), "")
	if on, err := WebRestricted(e.d); err != nil || !on {
		t.Errorf("Cloudflare-only https: WebRestricted = %v, %v", on, err)
	}
}

func TestOpenWebRules(t *testing.T) {
	on := func(line, iface string) string { return strings.Replace(line, " in\n", " in_"+iface+"\n", 1) }
	open := func(t *testing.T, e env) []string {
		t.Helper()
		got, err := OpenWebRules(e.d.Paths)
		if err != nil {
			t.Fatal(err)
		}
		return got
	}

	for _, tc := range []struct{ name, v4, v6, want string }{
		{"Nginx Full, in both families", "### tuple ### allow tcp 80,443 0.0.0.0/0 any 0.0.0.0/0 Nginx%20Full - in\n",
			"### tuple ### allow tcp 80,443 ::/0 any ::/0 Nginx%20Full - in\n", "allow 80,443/tcp (Nginx Full)"},
		{"a one-port app profile", "### tuple ### allow tcp 80 0.0.0.0/0 any 0.0.0.0/0 Nginx%20HTTP - in\n", "", "allow 80/tcp (Nginx HTTP)"},
		{"a port range", tupleLine("allow", "tcp", "1:1000", "0.0.0.0/0", ""), "", "allow 1:1000/tcp"},
		{"any port", tupleLine("allow", "any", "any", "0.0.0.0/0", ""), "", "allow any/any"},
		{"ufw allow 80, without a protocol", tupleLine("allow", "any", "80", "0.0.0.0/0", ""), "", "allow 80/any"},
		{"a limit rule", tupleLine("limit", "tcp", "443", "0.0.0.0/0", ""), "", "limit 443/tcp"},
		{"the owner's rule from the panel", tupleLine("allow", "tcp", "443", "0.0.0.0/0", "zimam:shop"), "", "allow 443/tcp"},
		{"IPv6 only", "", tupleLine("allow", "tcp", "80,443", "::/0", ""), "allow 80,443/tcp"},
		{"Zimam's own", tupleLine("allow", "tcp", "80", "0.0.0.0/0", "zimam:http") + tupleLine("allow", "tcp", "443", "0.0.0.0/0", "zimam:https"), "", ""},
		{"the installer's, not yet tagged", tupleLine("allow", "tcp", "80", "0.0.0.0/0", ""), tupleLine("allow", "tcp", "80", "::/0", ""), ""},
		{"any port on one interface", on(tupleLine("allow", "any", "any", "0.0.0.0/0", ""), "tailscale0"), on(tupleLine("allow", "any", "any", "::/0", ""), "tailscale0"), ""},
		{"one address", tupleLine("allow", "any", "443", "203.0.113.4", ""), "", ""},
		{"a deny rule", tupleLine("deny", "tcp", "80,443", "0.0.0.0/0", ""), "", ""},
		{"udp", tupleLine("allow", "udp", "443", "0.0.0.0/0", ""), "", ""},
		{"another port", tupleLine("allow", "tcp", "8080", "0.0.0.0/0", ""), "", ""},
		{"a protocol without ports", tupleLine("allow", "esp", "any", "0.0.0.0/0", ""), "", ""},
	} {
		if got := strings.Join(open(t, newEnv(t, tc.v4, tc.v6)), ", "); got != tc.want {
			t.Errorf("%s: OpenWebRules = %q, want %q", tc.name, got, tc.want)
		}
	}

	// With IPV6=no UFW neither loads nor lists user6.rules, so the owner
	// couldn't find or delete a rule left there.
	e := newEnv(t, "", tupleLine("allow", "tcp", "80,443", "::/0", ""))
	e.setIPv6(t, "no")
	if got := open(t, e); len(got) != 0 {
		t.Errorf("IPV6=no: OpenWebRules = %q, want none", got)
	}

	// UFW isn't installed.
	if got := open(t, env{d: sysexec.Deps{Paths: paths.Paths{Root: t.TempDir()}}}); len(got) != 0 {
		t.Errorf("no UFW: OpenWebRules = %q, want none", got)
	}
}

func TestLiftingRestrictionAdoptsInstallerWebRules(t *testing.T) {
	v4, v6 := installerRules()
	tuples := append(parseTuples([]byte(v4), false), parseTuples([]byte(v6), true)...)
	got, err := webCalls(contract.IPList{}, tuples, true)
	if err != nil {
		t.Fatal(err)
	}
	for _, args := range got {
		if args[0] == "delete" {
			t.Errorf("deletes the rule it adopts: %q", args)
		}
	}
	if len(got) != 2 {
		t.Errorf("webCalls = %q, want the two adoptions", got)
	}
}

func ufwActiveScript() sysexec.Script {
	s := ufwScript("status")
	s.Result.Stdout = []byte("Status: active\n")
	return s
}

// Deny and limit rules that together cover every address of a family close a
// locked port, however they are split; anything less is the owner's choice.
func TestSourcesCoveringAFamilyRefused(t *testing.T) {
	rule := func(action contract.FirewallAction, from, to contract.TCPPort, src ...string) contract.FirewallRule {
		return contract.FirewallRule{ID: "r", Action: action, Proto: "tcp", PortFrom: from, PortTo: to, From: src}
	}
	for name, tc := range map[string]struct {
		rules []contract.FirewallRule
		ok    bool
	}{
		"IPv4 /0":                     {[]contract.FirewallRule{rule("deny", 22, 22, "0.0.0.0/0")}, false},
		"IPv6 /0":                     {[]contract.FirewallRule{rule("deny", 443, 443, "::/0")}, false},
		"two halves":                  {[]contract.FirewallRule{rule("deny", 1, 65535, "128.0.0.0/1", "0.0.0.0/1")}, false},
		"halves in two rules":         {[]contract.FirewallRule{rule("deny", 80, 80, "::/1"), rule("limit", 1, 100, "8000::/1")}, false},
		"nested and overlapping":      {[]contract.FirewallRule{rule("deny", 22, 22, "0.0.0.0/2", "0.0.0.0/1", "64.0.0.0/2", "128.0.0.0/1")}, false},
		"all but one address":         {[]contract.FirewallRule{rule("deny", 22, 22, "0.0.0.0/1", "128.0.0.0/2", "192.0.0.0/3", "224.0.0.0/4", "240.0.0.0/5", "248.0.0.0/6", "252.0.0.0/7")}, true},
		"one half":                    {[]contract.FirewallRule{rule("deny", 22, 22, "0.0.0.0/1", "::/1")}, true},
		"halves on different ports":   {[]contract.FirewallRule{rule("deny", 22, 22, "0.0.0.0/1"), rule("deny", 80, 80, "128.0.0.0/1")}, true},
		"everywhere but not locked":   {[]contract.FirewallRule{rule("deny", 3306, 3306, "0.0.0.0/0", "::/0")}, true},
		"allow from everywhere twice": {[]contract.FirewallRule{rule("allow", 22, 22, "0.0.0.0/0", "::/0")}, true},
	} {
		err := CheckLockout([]contract.TCPPort{22}, tc.rules)
		var ae *contract.AgentError
		switch {
		case tc.ok && err != nil:
			t.Errorf("%s: refused: %v", name, err)
		case !tc.ok && (!errors.As(err, &ae) || ae.Code != contract.ErrValidationFailed):
			t.Errorf("%s: CheckLockout = %v, want validation_failed", name, err)
		}
	}
}

// UFW records a logged rule's action with a suffix; the rule's action is the
// plain one.
func TestLoggedRulesKeepTheirAction(t *testing.T) {
	v4 := tupleLine("deny_log", "tcp", "25", "0.0.0.0/0", "") + tupleLine("allow_log-all", "tcp", "8080", "0.0.0.0/0", "")
	e := newEnv(t, v4, "", ufwActiveScript())
	s, err := Status(context.Background(), e.d)
	if err != nil {
		t.Fatal(err)
	}
	if len(s.External) != 2 || s.External[0].Action != "deny" || s.External[1].Action != "allow" {
		t.Errorf("external = %+v", s.External)
	}
}

// UFW finds a logged rule only when the delete names its log type.
func TestDeletingALoggedRuleNamesItsLogType(t *testing.T) {
	tuples := parseTuples([]byte(tupleLine("allow_log", "tcp", "9000", "0.0.0.0/0", "zimam:old")+
		tupleLine("deny_log-all", "tcp", "9001", "192.0.2.9", "zimam:older")+
		tupleLine("allow_log", "tcp", "80", "0.0.0.0/0", "")+
		tupleLine("allow_log-all", "tcp", "443", "0.0.0.0/0", "")), false)
	got, err := plan(nil, tuples, false)
	if err != nil {
		t.Fatal(err)
	}
	web, err := webCalls(contract.IPList{"192.0.2.0/24"}, tuples, false)
	if err != nil {
		t.Fatal(err)
	}
	for _, c := range web {
		if c[0] == "delete" {
			got = append(got, c)
		}
	}
	var lines []string
	for _, c := range got {
		lines = append(lines, strings.Join(c, " "))
	}
	want := []string{
		"delete allow log proto tcp from any to any port 9000",
		"delete deny log-all proto tcp from 192.0.2.9 to any port 9001",
		"delete allow log proto tcp from any to any port 80",
		"delete allow log-all proto tcp from any to any port 443",
	}
	if !slices.Equal(lines, want) {
		t.Errorf("deletes = %q, want %q", lines, want)
	}
}

func (e env) setIPv6(t *testing.T, value string) {
	t.Helper()
	if err := os.WriteFile(e.d.Paths.UFWDefaults(), []byte("IPV6="+value+"\n"), 0o644); err != nil {
		t.Fatal(err)
	}
}

// With IPV6=no UFW neither loads nor lists user6.rules, and it can't delete
// from it either, so nothing there counts.
func TestIPv6RulesDoNotCountWhileIPv6IsOff(t *testing.T) {
	v4 := tupleLine("allow", "tcp", "80", "0.0.0.0/0", "zimam:http") + tupleLine("allow", "tcp", "8080", "203.0.113.0/24", "zimam:app")
	v6 := tupleLine("allow", "tcp", "80", "2400:cb00::/32", "zimam:http") + tupleLine("allow", "tcp", "8080", "2001:db8::/32", "zimam:app") +
		tupleLine("allow", "tcp", "2222", "::/0", "zimam:ssh-2222") + tupleLine("allow", "tcp", "9000", "2001:db8::/32", "zimam:old") +
		tupleLine("allow", "udp", "53", "::/0", "")
	// UFW takes any case.
	// The last line counts: "yes\nIPV6=no" is a line added below UFW's own.
	for value, on := range map[string]bool{"no": false, "yes": true, "YES": true, "yes\nIPV6=no": false} {
		e := newEnv(t, v4, v6, ufwActiveScript(), sshdT("22"), sysexec.Script{Path: ufw, AnyArgs: true})
		e.setIPv6(t, value)
		if got, err := WebRestricted(e.d); err != nil || got != on {
			t.Errorf("IPV6=%s: WebRestricted = %v, %v; want %v", value, got, err, on)
		}
		s, err := Status(context.Background(), e.d)
		if err != nil {
			t.Fatal(err)
		}
		if rules, external := len(s.Rules), len(s.External); on && (rules != 2 || external != 1) || !on && (rules != 1 || external != 0 || len(s.Rules[0].From) != 1) {
			t.Errorf("IPV6=%s: status = %+v", value, s)
		}
		if err := RemoveStaleSSHRules(context.Background(), e.d); err != nil {
			t.Fatal(err)
		}
		deleted := slices.ContainsFunc(e.run.Calls(), func(c sysexec.Call) bool { return c.Path == ufw && c.Args[0] == "delete" })
		if deleted != on {
			t.Errorf("IPV6=%s: ran a delete for the old SSH port: %v, want %v", value, deleted, on)
		}
	}
}

// UFW exits 0 when it finds nothing to delete. The answers are UFW 0.36.2's:
// "Rules updated" while it is inactive, "Rule deleted" while it is active.
func TestDeleteThatFindsNothingFails(t *testing.T) {
	const none, none6 = "Could not delete non-existent rule\n", "Could not delete non-existent rule (v6)\n"
	for out, ok := range map[string]bool{
		"Rule deleted\nRule deleted (v6)\n": true, "Rules updated\nRules updated (v6)\n": true,
		"Rule deleted\n" + none6: true, none + "Rule deleted (v6)\n": true, "Rules updated\n" + none6: true, none + "Rules updated (v6)\n": true,
		none + none6: false, none: false, none6: false,
	} {
		del := []string{"delete", "allow", "proto", "tcp", "from", "any", "to", "any", "port", "2222"}
		dry := ufwScript(append([]string{"--dry-run"}, del...)...)
		dry.Result.Stdout = []byte("Rules updated\n") // whether the rule exists or not
		run := ufwScript(del...)
		run.Result.Stdout = []byte(out)
		err := runCalls(context.Background(), newEnv(t, "", "", dry, run).d, [][]string{del})
		if ok != (err == nil) || err != nil && !strings.Contains(err.Error(), "port 2222") {
			t.Errorf("ufw said %q: runCalls = %v, want ok %v", out, err, ok)
		}
	}
}

// A rule for one interface, destination or source port is the owner's, and
// Zimam's delete wouldn't find it. A plain rule is replaced when the
// restriction goes on; one added since stays.
func TestOwnersWebRulesStay(t *testing.T) {
	plain := tupleLine("allow", "tcp", "80", "0.0.0.0/0", "")
	narrow := strings.Replace(plain, " in\n", " in_wg0\n", 1) + strings.Replace(plain, "80 0.0.0.0/0 any", "80 192.0.2.1 any", 1) +
		strings.Replace(plain, "80 0.0.0.0/0 any", "80 0.0.0.0/0 1024", 1)
	on := tupleLine("allow", "tcp", "80", "173.245.48.0/20", "zimam:http") + tupleLine("allow", "tcp", "443", "173.245.48.0/20", "zimam:https")
	for name, tc := range map[string]struct {
		rules string
		from  contract.IPList
		want  []string // the sources of the deleted rules
	}{
		"turning it on":     {narrow + plain, contract.IPList{"173.245.48.0/20"}, []string{"any"}},
		"a range changed":   {on + narrow + plain, contract.IPList{"198.18.0.0/24"}, []string{"173.245.48.0/20", "173.245.48.0/20"}},
		"turning it off":    {on + narrow + plain, contract.IPList{}, []string{"173.245.48.0/20", "173.245.48.0/20"}},
		"only narrow rules": {narrow, contract.IPList{"173.245.48.0/20"}, nil},
	} {
		calls, err := webCalls(tc.from, parseTuples([]byte(tc.rules), false), false)
		if err != nil {
			t.Fatal(err)
		}
		var got []string
		for _, c := range calls {
			if c[0] == "delete" {
				got = append(got, c[5])
			}
		}
		if !slices.Equal(got, tc.want) {
			t.Errorf("%s: deletes from %q, want %q", name, got, tc.want)
		}
	}
}

// UFW's delete "from any" takes the rule of both families, the owner's too.
func TestOldWebRuleGoesWithoutTheOwners(t *testing.T) {
	tuples := parseTuples([]byte(tupleLine("allow", "tcp", "80", "173.245.48.0/20", "zimam:http")+tupleLine("allow", "tcp", "443", "173.245.48.0/20", "zimam:https")+
		tupleLine("allow", "tcp", "80", "0.0.0.0/0", "")), false)
	tuples = append(tuples, parseTuples([]byte(tupleLine("allow", "tcp", "80", "::/0", "zimam:http")), true)...)
	want := [][]string{{"delete", "allow", "proto", "tcp", "from", "::/0", "to", "any", "port", "80"}}
	if got, err := webCalls(contract.IPList{"173.245.48.0/20"}, tuples, true); err != nil || !slices.EqualFunc(got, want, slices.Equal) {
		t.Errorf("webCalls = %q, %v; want %q", got, err, want)
	}
}

// With the restriction on, any rule for everyone keeps a port open: the
// owner's plain one, or Zimam's own left in user6.rules while IPv6 was off.
func TestOpenWebRulesWhileRestricted(t *testing.T) {
	e := newEnv(t, tupleLine("allow", "tcp", "80", "173.245.48.0/20", "zimam:http")+tupleLine("allow", "tcp", "80", "0.0.0.0/0", ""),
		tupleLine("allow", "tcp", "443", "::/0", "zimam:https"))
	if got, err := OpenWebRules(e.d.Paths); err != nil || !slices.Equal(got, []string{"allow 80/tcp", "allow 443/tcp"}) {
		t.Errorf("OpenWebRules = %q, %v", got, err)
	}
}

// UFW stops at the first match and new allow and limit rules go last, so one
// that an earlier rule covers decides nothing. The earlier rule can be wider
// in ports, protocol or addresses, and can be the owner's own or the panel's.
func TestRulesWithoutEffectRefused(t *testing.T) {
	const v4 = "0.0.0.0/0"
	db := func(action contract.FirewallAction, id string, src ...string) contract.FirewallRule {
		return contract.FirewallRule{ID: contract.FirewallRuleID(id), Action: action, Proto: "tcp", PortFrom: 3306, PortTo: 3306, From: src}
	}
	allow := db("allow", "db", "203.0.113.4")
	for name, tc := range map[string]struct {
		rules  []contract.FirewallRule
		have   string
		refuse string // what the message names, or "" when it is accepted
	}{
		"own deny for more addresses": {[]contract.FirewallRule{allow}, tupleLine("deny", "tcp", "3306", v4, ""), "UFW's rule deny 3306/tcp"},
		"own deny for a port range":   {[]contract.FirewallRule{allow}, tupleLine("deny", "tcp", "3000:4000", "203.0.113.0/24", ""), "deny 3000:4000/tcp from 203.0.113.0/24"},
		"own deny for several ports":  {[]contract.FirewallRule{allow}, tupleLine("reject", "tcp", "22,3306", v4, ""), "reject 22,3306/tcp"},
		"own deny for any protocol":   {[]contract.FirewallRule{allow}, tupleLine("deny", "any", "3306", v4, ""), "deny 3306/any"},
		"own limit after own allow":   {[]contract.FirewallRule{db("limit", "db")}, tupleLine("allow", "any", "3306", v4, ""), "allow 3306/any"},
		"an allow comes first":        {[]contract.FirewallRule{allow}, tupleLine("allow", "tcp", "3306", "203.0.113.0/24", "") + tupleLine("deny", "tcp", "3306", v4, ""), ""},
		"own deny for other addresses": {[]contract.FirewallRule{allow}, tupleLine("deny", "tcp", "3306", "198.51.100.0/24", "") + tupleLine("deny", "udp", "3306", v4, "") +
			tupleLine("deny", "tcp", "3307", v4, "") + strings.Replace(tupleLine("deny", "tcp", "3306", v4, ""), " in\n", " in_eth9\n", 1), ""},
		"a new deny beside a new allow":                 {[]contract.FirewallRule{allow, db("deny", "all")}, "", "rule all (deny 3306/tcp)"},
		"a new deny over a kept allow":                  {[]contract.FirewallRule{allow, db("deny", "all")}, tupleLine("allow", "tcp", "3306", "203.0.113.4", "zimam:db"), "rule all (deny 3306/tcp)"},
		"both were there: still savable":                {[]contract.FirewallRule{allow, db("deny", "all")}, tupleLine("deny", "tcp", "3306", v4, "zimam:all") + tupleLine("allow", "tcp", "3306", "203.0.113.4", "zimam:db"), ""},
		"the deny goes in the same save":                {[]contract.FirewallRule{allow}, tupleLine("deny", "tcp", "3306", v4, "zimam:all"), ""},
		"a deny for part of an allow":                   {[]contract.FirewallRule{db("allow", "db"), db("deny", "one", "198.51.100.7")}, "", ""},
		"a limit behind the kept SSH rule":              {[]contract.FirewallRule{{ID: "slow", Action: "limit", Proto: "tcp", PortFrom: 22, PortTo: 22, From: contract.IPList{"198.51.100.0/24"}}}, tupleLine("allow", "tcp", "22", v4, "zimam:ssh-22"), "rule ssh-22 (allow 22/tcp)"},
		"taking over the own allow before a kept limit": {[]contract.FirewallRule{db("allow", "db"), db("limit", "slow", "203.0.113.0/24")}, tupleLine("allow", "tcp", "3306", v4, "") + tupleLine("limit", "tcp", "3306", "203.0.113.0/24", "zimam:slow"), ""},
		"taking over an own deny after an allow":        {[]contract.FirewallRule{db("deny", "db", "203.0.113.4")}, tupleLine("allow", "tcp", "3306", "203.0.113.0/24", "") + tupleLine("deny", "tcp", "3306", "203.0.113.4", ""), "allow 3306/tcp from 203.0.113.0/24"},
		"the owner closed 80, unrelated":                {[]contract.FirewallRule{allow}, tupleLine("deny", "tcp", "80,443", v4, ""), ""},
	} {
		tuples := parseTuples([]byte(tc.have), false)
		_, err := plan(append(slices.Clone(tc.rules), lockedRules([]contract.TCPPort{22}, tuples)...), tuples, false)
		var ae *contract.AgentError
		switch {
		case tc.refuse == "" && err != nil:
			t.Errorf("%s: refused: %v", name, err)
		case tc.refuse != "" && (!errors.As(err, &ae) || ae.Code != contract.ErrConflict || !strings.Contains(ae.Message, "no effect") || !strings.Contains(ae.Message, tc.refuse)):
			t.Errorf("%s: plan = %v; want a conflict that names %q", name, err, tc.refuse)
		}
	}
}

// The panel's rules can close a port together with rules Zimam didn't make.
// Rules that closed it before the change are the owner's choice.
func TestLockoutWithOwnersRules(t *testing.T) {
	half := contract.FirewallRule{ID: "half", Action: "deny", Proto: "tcp", PortFrom: 22, PortTo: 22, From: contract.IPList{"128.0.0.0/1"}}
	ssh := tupleLine("allow", "tcp", "22", "0.0.0.0/0", "zimam:ssh-22")
	other := tupleLine("deny", "any", "22", "0.0.0.0/1", "")
	all := tupleLine("deny", "tcp", "22", "0.0.0.0/0", "")
	for name, tc := range map[string]struct {
		have string
		ok   bool
	}{
		"the other half is denied first": {other + ssh, false},
		"the SSH rule comes before it":   {ssh + other, true},
		"no other deny":                  {ssh, true},
		"closed before":                  {all + ssh, true},
	} {
		tuples := parseTuples([]byte(tc.have), false)
		_, err := plan(append([]contract.FirewallRule{half}, lockedRules([]contract.TCPPort{22}, tuples)...), tuples, false)
		var ae *contract.AgentError
		if tc.ok != (err == nil) || err != nil && (!errors.As(err, &ae) || ae.Code != contract.ErrConflict || !strings.Contains(ae.Message, "port 22")) {
			t.Errorf("%s: plan = %v, want ok %v", name, err, tc.ok)
		}
	}
}

// Behind the owner's own deny, a panel rule can be the only way in over SSH.
func TestLastWayInOverSSHStays(t *testing.T) {
	office := contract.FirewallRule{ID: "office", Action: "allow", Proto: "tcp", PortFrom: 22, PortTo: 22, From: contract.IPList{"203.0.113.0/24"}}
	block := office
	block.ID, block.Action = "block", "deny"
	home := office
	home.ID, home.From = "home", contract.IPList{"198.51.100.7"}
	web := contract.FirewallRule{ID: "web", Action: "allow", Proto: "tcp", PortFrom: 443, PortTo: 443, From: contract.IPList{"203.0.113.0/24"}}
	deny := tupleLine("deny", "tcp", "1:1024", "0.0.0.0/0", "") + tupleLine("allow", "tcp", "22", "0.0.0.0/0", "zimam:ssh-22")
	in := tupleLine("allow", "tcp", "22", "203.0.113.0/24", "zimam:office")
	vpn := strings.Replace(tupleLine("allow", "tcp", "22", "0.0.0.0/0", ""), " in\n", " in_wg0\n", 1)
	ssh := []contract.TCPPort{22}
	for name, tc := range map[string]struct {
		have  string
		rules []contract.FirewallRule
		ports []contract.TCPPort
		ok    bool
	}{
		"the last one goes":           {in + deny, nil, ssh, false},
		"the last one is denied":      {in + deny, []contract.FirewallRule{block}, ssh, false},
		"it stays":                    {in + deny, []contract.FirewallRule{office}, ssh, true},
		"another one stays":           {in + tupleLine("allow", "tcp", "22", "198.51.100.7", "zimam:home") + deny, []contract.FirewallRule{home}, ssh, true},
		"the VPN's rule stays":        {in + vpn + deny, nil, ssh, true},
		"another SSH port is open":    {in + deny + tupleLine("allow", "tcp", "2222", "0.0.0.0/0", "zimam:ssh-2222"), nil, []contract.TCPPort{22, 2222}, true},
		"there was none":              {deny, nil, ssh, true},
		"the last one for port 443":   {tupleLine("allow", "tcp", "443", "203.0.113.0/24", "zimam:web") + deny, nil, ssh, true},
		"the last one for 443, stays": {tupleLine("allow", "tcp", "443", "203.0.113.0/24", "zimam:web") + deny, []contract.FirewallRule{web}, ssh, true},
	} {
		tuples := parseTuples([]byte(tc.have), false)
		_, err := plan(append(slices.Clone(tc.rules), lockedRules(tc.ports, tuples)...), tuples, false)
		var ae *contract.AgentError
		if tc.ok != (err == nil) || err != nil && (!errors.As(err, &ae) || ae.Code != contract.ErrConflict || !strings.Contains(ae.Message, "SSH")) {
			t.Errorf("%s: plan = %v, want ok %v", name, err, tc.ok)
		}
	}
}

// Tagging a logged rule without its log type would turn its logging off.
func TestAdoptedRuleKeepsItsLogging(t *testing.T) {
	r := contract.FirewallRule{ID: "mail", Action: "allow", Proto: "tcp", PortFrom: 25, PortTo: 25}
	want := []string{"allow", "log-all", "proto", "tcp", "from", "any", "to", "any", "port", "25", "comment", "zimam:mail"}
	for name, comment := range map[string]string{"the owner's": "", "Zimam's, IPv6 missing": "zimam:mail"} {
		tuples := parseTuples([]byte(tupleLine("allow_log-all", "tcp", "25", "0.0.0.0/0", comment)), false)
		if got, err := plan([]contract.FirewallRule{r}, tuples, true); err != nil || len(got) != 1 || !slices.Equal(got[0], want) {
			t.Errorf("%s: plan = %q, %v; want %q", name, got, err, want)
		}
	}
}

func TestOpenWebRulesTogetherAndByDefault(t *testing.T) {
	on := tupleLine("allow", "tcp", "80", "173.245.48.0/20", "zimam:http") + tupleLine("allow", "tcp", "443", "173.245.48.0/20", "zimam:https")
	const accept = "IPV6=no\nDEFAULT_INPUT_POLICY=\"ACCEPT\"\n"
	for name, tc := range map[string]struct {
		v4, defaults string
		want         []string
	}{
		"two halves":             {on + tupleLine("allow", "tcp", "443", "0.0.0.0/1", "") + tupleLine("allow", "any", "443", "128.0.0.0/1", ""), "IPV6=no\n", []string{"allow 443/tcp from 0.0.0.0/1", "allow 443/any from 128.0.0.0/1"}},
		"one half":               {on + tupleLine("allow", "tcp", "443", "0.0.0.0/1", ""), "IPV6=no\n", nil},
		"halves, other ports":    {on + tupleLine("allow", "tcp", "443", "0.0.0.0/1", "") + tupleLine("allow", "tcp", "80", "128.0.0.0/1", ""), "IPV6=no\n", nil},
		"open by default":        {on, accept, []string{"default allow incoming (sudo ufw default deny incoming closes it)"}},
		"default, closed by own": {on + tupleLine("deny", "tcp", "80,443", "0.0.0.0/0", ""), accept, nil},
	} {
		e := newEnv(t, tc.v4, "")
		if err := os.WriteFile(e.d.Paths.UFWDefaults(), []byte(tc.defaults), 0o644); err != nil {
			t.Fatal(err)
		}
		if got, err := OpenWebRules(e.d.Paths); err != nil || !slices.Equal(got, tc.want) {
			t.Errorf("%s: OpenWebRules = %q, %v; want %q", name, got, err, tc.want)
		}
	}
}
