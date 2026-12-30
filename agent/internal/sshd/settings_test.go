package sshd

import (
	"context"
	"encoding/hex"
	"errors"
	"io/fs"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"testing"
	"time"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/changes"
	"github.com/mjood10tn/zimam/agent/internal/paths"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
)

const (
	ufw       = "/usr/sbin/ufw"
	systemctl = "/usr/bin/systemctl"
)

func settings(ports ...contract.TCPPort) contract.SSHSettingsParams {
	return contract.SSHSettingsParams{RootLogin: "prohibit-password", Ports: ports, MaxAuthTries: 6, LoginGraceSeconds: 120}
}

func sshdT(ports ...string) sysexec.Script {
	out := ""
	for _, p := range ports {
		out += "port " + p + "\n"
	}
	return sysexec.Script{Path: sshd, Args: []string{"-T"}, Result: sysexec.Result{Stdout: []byte(out)}}
}

// pinnedT is sshd -T where the owner's own ListenAddress line sets port 2222,
// whatever Port says.
func pinnedT(port string) sysexec.Script {
	s := sshdT(port)
	s.Result.Stdout = append(s.Result.Stdout, "listenaddress 203.0.113.10:2222\n"...)
	return s
}

func call(path string, args ...string) sysexec.Script { return sysexec.Script{Path: path, Args: args} }

func ufwRule(port, comment string) string {
	return "### tuple ### allow tcp " + port + " 0.0.0.0/0 any 0.0.0.0/0 in comment=" + hex.EncodeToString([]byte(comment)) + "\n"
}

// newEnv is a server whose UFW has the locked ssh-22 rule (IPv6 off) and an
// earlier drop-in of Zimam's, when dropIn isn't "".
func newEnv(t *testing.T, dropIn string, scripts ...sysexec.Script) (sysexec.Deps, *sysexec.FakeRunner) {
	t.Helper()
	p := paths.Paths{Root: t.TempDir()}
	for _, dir := range []string{filepath.Dir(p.UFWUserRules()), filepath.Dir(p.UFWDefaults()), filepath.Dir(p.SSHDropIn()), p.LocksDir()} {
		if err := os.MkdirAll(dir, 0o755); err != nil {
			t.Fatal(err)
		}
	}
	files := map[string]string{p.UFWUserRules(): ufwRule("22", "zimam:ssh-22"), p.UFWDefaults(): "IPV6=no\n"}
	if dropIn != "" {
		files[p.SSHDropIn()] = dropIn
	}
	for path, s := range files {
		if err := os.WriteFile(path, []byte(s), 0o644); err != nil {
			t.Fatal(err)
		}
	}
	run := sysexec.NewFakeRunner(append(scripts, sysexec.Script{Path: "/usr/bin/systemd-run", AnyArgs: true}, sysexec.Script{Path: systemctl, AnyArgs: true})...)
	return sysexec.Deps{Paths: p, Run: run, Logf: t.Logf, Now: func() time.Time { return time.Date(2026, 11, 24, 12, 0, 0, 0, time.UTC) }}, run
}

// lines is each command run, as one line, timer calls left out.
func lines(run *sysexec.FakeRunner) []string {
	var out []string
	for _, c := range run.Calls() {
		if c.Path == "/usr/bin/systemd-run" || c.Path == systemctl && len(c.Args) > 0 && c.Args[0] == "stop" {
			continue
		}
		out = append(out, strings.Join(append([]string{filepath.Base(c.Path)}, c.Args...), " "))
	}
	return out
}

var add2222 = []string{"allow", "proto", "tcp", "from", "any", "to", "any", "port", "2222", "comment", "zimam:ssh-2222"}

func TestRootLoginYesNotRenderable(t *testing.T) {
	p := settings(22)
	p.RootLogin = "yes"
	if _, err := Render(p); err == nil {
		t.Error("Render accepted PermitRootLogin yes")
	}
	b, err := Render(settings(22, 2222))
	if err != nil || !strings.Contains(string(b), "Port 22\nPort 2222\n") || !strings.Contains(string(b), "PermitRootLogin prohibit-password\n") {
		t.Errorf("Render = %q, %v", b, err)
	}
}

// sshd keeps the first value it reads, so Zimam's drop-in must sort before
// Ubuntu's and cloud-init's (spike).
func TestDropInSortsFirst(t *testing.T) {
	names := []string{"50-cloud-init.conf", "60-cloudimg-settings.conf", filepath.Base(paths.Paths{}.SSHDropIn())}
	slices.Sort(names)
	if names[0] != "10-zimam.conf" {
		t.Errorf("sorted drop-ins = %v", names)
	}
}

func TestPortChangeAddsNewRuleFirstAndOldRuleAfterConfirm(t *testing.T) {
	d, run := newEnv(t, "",
		sshdT("22"),
		call(ufw, append([]string{"--dry-run"}, add2222...)...), call(ufw, add2222...),
		call(sshd, "-t"),
		call(systemctl, "is-active", "--quiet", "ssh.socket"),
		call(systemctl, "daemon-reload"), call(systemctl, "restart", "ssh.socket"),
		sshdT("2222"),
		call(ufw, "--dry-run", "delete", "allow", "proto", "tcp", "from", "any", "to", "any", "port", "22"),
		call(ufw, "delete", "allow", "proto", "tcp", "from", "any", "to", "any", "port", "22"),
	)
	id, deadline, err := Apply(context.Background(), d, settings(2222))
	if err != nil {
		t.Fatal(err)
	}
	if !deadline.Equal(d.Now().Add(Window)) {
		t.Errorf("deadline = %v", deadline)
	}
	b, _ := os.ReadFile(d.Paths.SSHDropIn())
	if !strings.Contains(string(b), "Port 2222\n") || strings.Contains(string(b), "Port 22\n") {
		t.Errorf("drop-in = %q", b)
	}
	before := lines(run)
	want := []string{
		"sshd -T",
		"ufw --dry-run " + strings.Join(add2222, " "), "ufw " + strings.Join(add2222, " "),
		"sshd -t", "sshd -T",
		"systemctl is-active --quiet ssh.socket", "systemctl daemon-reload", "systemctl restart ssh.socket",
	}
	if !slices.Equal(before, want) {
		t.Errorf("before confirm:\n%s\nwant\n%s", strings.Join(before, "\n"), strings.Join(want, "\n"))
	}
	// The old port's rule goes only now.
	if err := changes.Confirm(context.Background(), d, id); err != nil {
		t.Fatal(err)
	}
	after := lines(run)[len(before):]
	if len(after) != 3 || after[0] != "sshd -T" || !strings.HasPrefix(after[2], "ufw delete allow proto tcp from any to any port 22") {
		t.Errorf("after confirm: %q", after)
	}
}

func TestPortChangeReloadsServiceWhenServiceActive(t *testing.T) {
	inactive := call(systemctl, "is-active", "--quiet", "ssh.socket")
	inactive.Result.ExitCode = 3
	d, run := newEnv(t, "",
		sshdT("22"),
		call(ufw, append([]string{"--dry-run"}, add2222...)...), call(ufw, add2222...),
		call(sshd, "-t"), sshdT("2222"), inactive, call(systemctl, "try-reload-or-restart", "ssh.service"),
	)
	if _, _, err := Apply(context.Background(), d, settings(2222)); err != nil {
		t.Fatal(err)
	}
	got := lines(run)
	if got[len(got)-1] != "systemctl try-reload-or-restart ssh.service" || slices.Contains(got, "systemctl daemon-reload") {
		t.Errorf("calls = %q", got)
	}
}

func TestSettingsOnlyReloadService(t *testing.T) {
	d, run := newEnv(t, "", sshdT("22"), call(sshd, "-t"), call(systemctl, "try-reload-or-restart", "ssh.service"))
	if _, _, err := Apply(context.Background(), d, settings(22)); err != nil {
		t.Fatal(err)
	}
	if got := lines(run); !slices.Equal(got, []string{"sshd -T", "sshd -t", "sshd -T", "systemctl try-reload-or-restart ssh.service"}) {
		t.Errorf("calls = %q", got)
	}
	if _, err := os.Stat(d.Paths.SSHDRunDir()); err != nil {
		t.Errorf("no %s for sshd -t: %v", d.Paths.SSHDRunDir(), err)
	}
}

func TestBadConfigRestoresPrevious(t *testing.T) {
	const old = "# the earlier settings\nPort 22\n"
	bad := call(sshd, "-t")
	bad.Result.ExitCode = 255
	bad.Result.Stderr = []byte("MaxAuthTries integer value invalid.")
	ok := call(sshd, "-t")
	d, _ := newEnv(t, old, sshdT("22"), bad, ok, call(systemctl, "try-reload-or-restart", "ssh.service"), call(ufw, "reload"))
	_, _, err := Apply(context.Background(), d, settings(22))
	if err == nil || !strings.Contains(err.Error(), "integer value invalid") {
		t.Fatalf("Apply = %v, want the sshd -t failure", err)
	}
	if b, _ := os.ReadFile(d.Paths.SSHDropIn()); string(b) != old {
		t.Errorf("drop-in = %q, want the earlier one", b)
	}
	if entries, _ := os.ReadDir(d.Paths.ChangesDir()); len(entries) != 0 {
		t.Errorf("the failed change is still pending: %v", entries)
	}
}

// A new port something else holds fails ssh.socket's restart, which also
// stops ssh.service: the revert must restart the socket on the old ports,
// not reload a stopped service, or SSH stays down (seen on a VPS).
func TestFailedSocketRestartRevertRestartsSocket(t *testing.T) {
	busy := call(systemctl, "restart", "ssh.socket")
	busy.Result.ExitCode = 1
	failed := call(systemctl, "is-active", "--quiet", "ssh.socket")
	failed.Result.ExitCode = 3
	d, run := newEnv(t, "",
		sshdT("22"),
		call(ufw, append([]string{"--dry-run"}, add2222...)...), call(ufw, add2222...),
		call(sshd, "-t"), sshdT("22", "2222"), call(systemctl, "is-active", "--quiet", "ssh.socket"),
		call(systemctl, "daemon-reload"), busy,
		failed, call(systemctl, "is-failed", "--quiet", "ssh.socket"),
		call(systemctl, "restart", "ssh.socket"), call(ufw, "reload"),
	)
	if _, _, err := Apply(context.Background(), d, settings(22, 2222)); err == nil {
		t.Fatal("Apply succeeded with ssh.socket failing")
	}
	got := lines(run)
	i := slices.Index(got, "systemctl restart ssh.socket")
	want := []string{"systemctl restart ssh.socket", "sshd -t", "systemctl is-active --quiet ssh.socket",
		"systemctl is-failed --quiet ssh.socket", "systemctl daemon-reload", "systemctl restart ssh.socket", "ufw reload"}
	if i < 0 || !slices.Equal(got[i:], want) {
		t.Errorf("calls = %q, want them to end %q", got, want)
	}
	if _, err := os.Stat(d.Paths.SSHDropIn()); !errors.Is(err, fs.ErrNotExist) {
		t.Errorf("drop-in still there: %v", err)
	}
}

func TestRevertRestoresDropinsAndRules(t *testing.T) {
	d, run := newEnv(t, "",
		sshdT("22"),
		call(ufw, append([]string{"--dry-run"}, add2222...)...), call(ufw, add2222...),
		call(sshd, "-t"), call(systemctl, "is-active", "--quiet", "ssh.socket"),
		call(systemctl, "daemon-reload"), call(systemctl, "restart", "ssh.socket"),
		sshdT("2222"), call(ufw, "reload"),
	)
	rulesBefore, _ := os.ReadFile(d.Paths.UFWUserRules())
	id, _, err := Apply(context.Background(), d, settings(2222))
	if err != nil {
		t.Fatal(err)
	}
	// What the ufw call would have written.
	if err := os.WriteFile(d.Paths.UFWUserRules(), append(rulesBefore, ufwRule("2222", "zimam:ssh-2222")...), 0o644); err != nil {
		t.Fatal(err)
	}
	n := len(run.Calls())
	if err := changes.Revert(context.Background(), d, id); err != nil {
		t.Fatal(err)
	}
	if _, err := os.Stat(d.Paths.SSHDropIn()); !errors.Is(err, fs.ErrNotExist) {
		t.Errorf("drop-in still there: %v", err)
	}
	if b, _ := os.ReadFile(d.Paths.UFWUserRules()); string(b) != string(rulesBefore) {
		t.Errorf("rules = %q, want %q", b, rulesBefore)
	}
	var got []string
	for _, c := range run.Calls()[n:] {
		if c.Path != systemctl || c.Args[0] != "stop" {
			got = append(got, filepath.Base(c.Path)+" "+strings.Join(c.Args, " "))
		}
	}
	want := []string{"sshd -t", "systemctl is-active --quiet ssh.socket", "systemctl daemon-reload", "systemctl restart ssh.socket", "ufw reload"}
	if !slices.Equal(got, want) {
		t.Errorf("revert ran %q, want %q", got, want)
	}
}

// Zimam writes only Port, which a ListenAddress with a port of its own
// overrides: sshd would stay on 2222, so the move is refused.
func TestPinnedPortChangeRefused(t *testing.T) {
	const old = "# the earlier settings\nPort 2222\n"
	add2200 := []string{"allow", "proto", "tcp", "from", "any", "to", "any", "port", "2200", "comment", "zimam:ssh-2200"}
	d, run := newEnv(t, old,
		pinnedT("2222"), pinnedT("2200"),
		call(ufw, append([]string{"--dry-run"}, add2200...)...), call(ufw, add2200...),
		call(sshd, "-t"), call(ufw, "reload"),
	)
	rules, _ := os.ReadFile(d.Paths.UFWUserRules())
	_, _, err := Apply(context.Background(), d, settings(2200))
	if err == nil || !strings.Contains(err.Error(), "sshd would still listen on port 2222, not 2200: a ListenAddress line") {
		t.Fatalf("Apply = %v, want a refusal that names ListenAddress", err)
	}
	// Only the write is checked for its ports, never the old file.
	if strings.Contains(err.Error(), "restored configuration") {
		t.Errorf("the old file was checked too: %v", err)
	}
	if b, _ := os.ReadFile(d.Paths.SSHDropIn()); string(b) != old {
		t.Errorf("drop-in = %q, want the earlier one", b)
	}
	if b, _ := os.ReadFile(d.Paths.UFWUserRules()); string(b) != string(rules) {
		t.Errorf("rules = %q, want %q", b, rules)
	}
	// UFW reads its restored files again, which drops the rule for 2200.
	if got := lines(run); got[len(got)-1] != "ufw reload" {
		t.Errorf("calls = %q, want ufw reload last", got)
	}
	if entries, _ := os.ReadDir(d.Paths.ChangesDir()); len(entries) != 0 {
		t.Errorf("the refused change is still pending: %v", entries)
	}
}

func TestPinnedPortKeptSavesOtherSettings(t *testing.T) {
	d, run := newEnv(t, "",
		pinnedT("22"), pinnedT("2222"),
		call(ufw, append([]string{"--dry-run"}, add2222...)...), call(ufw, add2222...),
		call(sshd, "-t"),
	)
	p := settings(2222)
	p.MaxAuthTries = 3
	if _, _, err := Apply(context.Background(), d, p); err != nil {
		t.Fatal(err)
	}
	if b, _ := os.ReadFile(d.Paths.SSHDropIn()); !strings.Contains(string(b), "MaxAuthTries 3\n") {
		t.Errorf("drop-in = %q", b)
	}
	// sshd was on 2222 already, so its ports don't change.
	if got := lines(run); got[len(got)-1] != "systemctl try-reload-or-restart ssh.service" || slices.Contains(got, "systemctl restart ssh.socket") {
		t.Errorf("calls = %q", got)
	}
}

// Port lines add up, so a Port line of the owner's own keeps its port beside
// the new one. SSH answers on the new port, so the move goes through.
func TestPortOfTheOwnersOwnLineStays(t *testing.T) {
	d, _ := newEnv(t, "",
		sshdT("22"), sshdT("2222", "22"),
		call(ufw, append([]string{"--dry-run"}, add2222...)...), call(ufw, add2222...),
		call(sshd, "-t"),
	)
	if _, _, err := Apply(context.Background(), d, settings(2222)); err != nil {
		t.Fatal(err)
	}
}

// A move to a port UFW already denies everyone would leave SSH closed once
// the old port's rule goes, so nothing is changed.
func TestNewPortDeniedByUFWRefused(t *testing.T) {
	tuple := func(action, port, from string) string {
		zero := "0.0.0.0/0"
		if strings.Contains(from, ":") {
			zero = "::/0"
		}
		return "### tuple ### " + action + " tcp " + port + " " + zero + " any " + from + " in\n"
	}
	for name, tc := range map[string]struct {
		rules  string
		refuse string // the rule the message names
	}{
		"deny everyone":                       {tuple("deny", "2222", "0.0.0.0/0"), "deny 2222/tcp"},
		"deny range in halves":                {tuple("deny", "2000:3000", "0.0.0.0/1") + tuple("deny", "80,2222", "128.0.0.0/1"), "deny 80,2222/tcp from 128.0.0.0/1"},
		"logged deny":                         {tuple("deny_log", "2222", "0.0.0.0/0"), "deny 2222/tcp"},
		"logged range, all":                   {tuple("deny_log-all", "2000:3000", "0.0.0.0/0"), "deny 2000:3000/tcp"},
		"reject everyone":                     {tuple("reject", "any", "0.0.0.0/0"), "reject any/tcp"},
		"one address allowed before the deny": {tuple("allow", "2222", "192.0.2.9") + tuple("deny", "2000:3000", "0.0.0.0/0"), "deny 2000:3000/tcp"},
		"the same, no protocol":               {tuple("allow", "2222", "192.0.2.9") + strings.Replace(tuple("deny", "2222", "0.0.0.0/0"), " tcp ", " any ", 1), "deny 2222/any"},
		"the same, app profile":               {tuple("allow", "2222", "192.0.2.9") + strings.Replace(tuple("deny", "2200,2222", "0.0.0.0/0"), " in\n", " My%20SSH - in\n", 1), "deny 2200,2222/tcp (My SSH)"},
		"deny another protocol":               {strings.Replace(tuple("deny", "any", "0.0.0.0/0"), " tcp ", " igmp ", 1), ""},
		"another protocol allowed before":     {strings.Replace(tuple("allow", "any", "0.0.0.0/0"), " tcp ", " esp ", 1) + tuple("deny", "2222", "0.0.0.0/0"), "deny 2222/tcp"},
		"deny one half":                       {tuple("deny", "2222", "0.0.0.0/1"), ""},
		"deny another port":                   {tuple("deny", "3306", "0.0.0.0/0"), ""},
		"halves allowed before the deny":      {tuple("allow", "2222", "0.0.0.0/1") + tuple("limit", "2222", "128.0.0.0/1") + tuple("deny", "2000:3000", "0.0.0.0/0"), ""},
		"limit from everywhere":               {tuple("limit", "2000:3000", "0.0.0.0/0"), ""},
	} {
		d, run := newEnv(t, "", sshdT("22"), sshdT("2222"), call("/usr/sbin/sshd", "-t"), sysexec.Script{Path: ufw, AnyArgs: true})
		if err := os.WriteFile(d.Paths.UFWUserRules(), []byte(ufwRule("22", "zimam:ssh-22")+tc.rules), 0o644); err != nil {
			t.Fatal(err)
		}
		_, _, err := Apply(context.Background(), d, settings(2222))
		var ae *contract.AgentError
		switch {
		case tc.refuse == "" && err != nil:
			t.Errorf("%s: refused: %v", name, err)
		case tc.refuse != "" && (!errors.As(err, &ae) || ae.Code != contract.ErrConflict || !strings.Contains(ae.Message, "UFW's rule "+tc.refuse+" ")):
			t.Errorf("%s: Apply = %v, want a conflict that names %s", name, err, tc.refuse)
		case tc.refuse != "" && len(run.Calls()) != 1:
			t.Errorf("%s: ran %v, want only sshd -T", name, lines(run))
		}
	}
}
