package cloudflare

import (
	"context"
	"encoding/hex"
	"errors"
	"io"
	"net/http"
	"net/netip"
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
	nginxBin   = "/usr/sbin/nginx"
	systemctl  = "/usr/bin/systemctl"
	ufw        = "/usr/sbin/ufw"
	systemdRun = "/usr/bin/systemd-run"
)

// fakeHTTP answers each URL with a body, or fails for a URL it doesn't know.
type fakeHTTP map[string]string

func (f fakeHTTP) RoundTrip(r *http.Request) (*http.Response, error) {
	body, ok := f[r.URL.String()]
	if !ok {
		return nil, errors.New("network down")
	}
	return &http.Response{StatusCode: 200, Body: io.NopCloser(strings.NewReader(body)), Header: http.Header{}, Request: r}, nil
}

type env struct {
	d   sysexec.Deps
	run *sysexec.FakeRunner
	now time.Time
}

func newEnv(t *testing.T, web fakeHTTP, scripts ...sysexec.Script) *env {
	t.Helper()
	p := paths.Paths{Root: t.TempDir()}
	for _, dir := range []string{filepath.Dir(p.NginxRealIPConf()), filepath.Dir(p.UFWUserRules()), filepath.Dir(p.UFWDefaults()), p.LocksDir(), p.StateDir(), p.ConfigTxDir()} {
		if err := os.MkdirAll(dir, 0o755); err != nil {
			t.Fatal(err)
		}
	}
	e := &env{run: sysexec.NewFakeRunner(scripts...), now: time.Date(2026, 11, 24, 12, 0, 0, 0, time.UTC)}
	e.d = sysexec.Deps{Paths: p, Run: e.run, Logf: t.Logf, Now: func() time.Time { return e.now }, HTTP: &http.Client{Transport: web}}
	e.writeRules("", "")
	if err := os.WriteFile(p.UFWDefaults(), []byte("IPV6=yes\n"), 0o644); err != nil {
		t.Fatal(err)
	}
	return e
}

func (e *env) writeRules(v4, v6 string) {
	for path, body := range map[string]string{e.d.Paths.UFWUserRules(): v4, e.d.Paths.UFWUser6Rules(): v6} {
		if err := os.WriteFile(path, []byte("*filter\n### RULES ###\n"+body+"### END RULES ###\n"), 0o640); err != nil {
			panic(err)
		}
	}
}

func tupleLine(port, src, comment string) string {
	dst := "0.0.0.0/0"
	if strings.Contains(src, ":") {
		dst = "::/0"
	}
	return "### tuple ### allow tcp " + port + " " + dst + " any " + src + " in comment=" + hex.EncodeToString([]byte(comment)) + "\n"
}

func nginxOK() []sysexec.Script {
	return []sysexec.Script{
		{Path: nginxBin, Args: []string{"-t"}},
		{Path: systemctl, Args: []string{"reload-or-restart", "nginx"}},
	}
}

// lines builds a ranges body as Cloudflare serves it: no trailing newline.
func lines(n int, v6 bool) string {
	var out []string
	for i := range n {
		if v6 {
			out = append(out, netip.PrefixFrom(netip.AddrFrom16([16]byte{0x3f, 0xff, 0x00, byte(i)}), 32).String())
		} else {
			out = append(out, netip.PrefixFrom(netip.AddrFrom4([4]byte{198, 18, byte(i), 0}), 24).String())
		}
	}
	return strings.Join(out, "\n")
}

func cfWeb(v4, v6 string) fakeHTTP { return fakeHTTP{URLv4: v4, URLv6: v6} }

func (e *env) enable(t *testing.T) {
	t.Helper()
	if err := os.WriteFile(e.d.Paths.NginxRealIPConf(), []byte("old\n"), 0o644); err != nil {
		t.Fatal(err)
	}
}

func TestCompiledRangesAreValid(t *testing.T) {
	r := compiled()
	if len(r.V4) != 15 || len(r.V6) != 7 {
		t.Errorf("compiled: %d v4, %d v6", len(r.V4), len(r.V6))
	}
	for _, p := range append(slices.Clone(r.V4), r.V6...) {
		if p != p.Masked() {
			t.Errorf("%v isn't canonical", p)
		}
	}
}

func TestRefreshRefusesBadLine(t *testing.T) {
	for name, body := range map[string]string{
		"host bits":    lines(10, false) + "\n198.18.0.1/24",
		"no prefix":    lines(10, false) + "\n198.18.99.0",
		"other text":   lines(10, false) + "\n<html>",
		"wrong family": lines(10, false) + "\n2400:cb00::/32",
		"too few":      lines(4, false),
		"too many":     lines(101, false),
		"blank line":   lines(5, false) + "\n\n" + lines(5, false),
	} {
		e := newEnv(t, cfWeb(body, lines(7, true)))
		e.enable(t)
		changed, err := Refresh(context.Background(), e.d)
		if err != nil || changed {
			t.Errorf("%s: Refresh = %v, %v; want the compiled list kept and no error", name, changed, err)
		}
		s := readState(t, e.d.Paths)
		if s.Error == "" || !s.RefreshedAt.IsZero() || len(s.V4) != 0 {
			t.Errorf("%s: state = %+v, want the failure recorded", name, s)
		}
	}
}

func TestRefreshRefusesShrunkList(t *testing.T) {
	// The compiled list has 15 v4 ranges; 7 is less than half.
	e := newEnv(t, cfWeb(lines(7, false), lines(7, true)))
	e.enable(t)
	if changed, err := Refresh(context.Background(), e.d); err != nil || changed {
		t.Fatalf("Refresh = %v, %v", changed, err)
	}
	if s := readState(t, e.d.Paths); !strings.Contains(s.Error, "shrank") {
		t.Errorf("error = %q", s.Error)
	}
}

func TestRefreshKeepsCompiledListOnNetworkError(t *testing.T) {
	e := newEnv(t, fakeHTTP{})
	e.enable(t)
	if changed, err := Refresh(context.Background(), e.d); err != nil || changed {
		t.Fatalf("Refresh = %v, %v", changed, err)
	}
	r, at, err := Current(e.d.Paths)
	if err != nil || !slices.Equal(r.V4, compiled().V4) || !at.Equal(compiledAt) {
		t.Errorf("Current = %v, %v, %v; want the compiled list", r.V4, at, err)
	}
	if b, _ := os.ReadFile(e.d.Paths.NginxRealIPConf()); string(b) != "old\n" {
		t.Errorf("realip conf changed to %q", b)
	}
}

func TestRefreshOnlyInCloudflareModeAndWeekly(t *testing.T) {
	e := newEnv(t, cfWeb(lines(15, false), lines(7, true)))
	if changed, err := Refresh(context.Background(), e.d); err != nil || changed || len(e.run.Calls()) != 0 {
		t.Fatalf("mode off: Refresh = %v, %v", changed, err)
	}
	if _, err := os.Stat(e.d.Paths.CloudflareRanges()); err == nil {
		t.Error("mode off: Refresh wrote the ranges")
	}
	e.enable(t)
	e.run.Add(nginxOK()[0])
	e.run.Add(nginxOK()[1])
	if changed, err := Refresh(context.Background(), e.d); err != nil || !changed {
		t.Fatalf("Refresh = %v, %v", changed, err)
	}
	conf, _ := os.ReadFile(e.d.Paths.NginxRealIPConf())
	if !strings.Contains(string(conf), "set_real_ip_from 198.18.14.0/24;") || !strings.Contains(string(conf), "set_real_ip_from 3fff:6::/32;") {
		t.Errorf("realip conf:\n%s", conf)
	}
	calls := len(e.run.Calls())
	e.now = e.now.Add(6 * 24 * time.Hour)
	if changed, err := Refresh(context.Background(), e.d); err != nil || changed || len(e.run.Calls()) != calls {
		t.Errorf("six days later: Refresh = %v, %v, want nothing", changed, err)
	}
	r, at, _ := Current(e.d.Paths)
	if len(r.V4) != 15 || !at.Equal(time.Date(2026, 11, 24, 12, 0, 0, 0, time.UTC)) {
		t.Errorf("Current = %d v4, %v", len(r.V4), at)
	}
}

func TestRefreshReappliesRestriction(t *testing.T) {
	e := newEnv(t, cfWeb(lines(15, false), lines(7, true)), nginxOK()...)
	e.enable(t)
	var v4, v6 string
	for _, p := range compiled().V4 {
		v4 += tupleLine("80", p.String(), "zimam:http") + tupleLine("443", p.String(), "zimam:https")
	}
	for _, p := range compiled().V6 {
		v6 += tupleLine("80", p.String(), "zimam:http") + tupleLine("443", p.String(), "zimam:https")
	}
	e.writeRules(v4, v6)
	e.run.Add(sysexec.Script{Path: ufw, AnyArgs: true})
	if changed, err := Refresh(context.Background(), e.d); err != nil || !changed {
		t.Fatalf("Refresh = %v, %v", changed, err)
	}
	var adds, deletes int
	for _, c := range e.run.Calls() {
		switch {
		case c.Path == systemdRun:
			t.Error("a refresh started a guarded change")
		case c.Path == ufw && c.Args[0] == "allow":
			adds++
		case c.Path == ufw && c.Args[0] == "delete":
			deletes++
		}
	}
	// Every new range on both ports, every old one gone.
	if adds != 2*(15+7) || deletes != 2*(15+7) {
		t.Errorf("%d adds, %d deletes", adds, deletes)
	}
}

// Between refreshes too, every maintenance run puts Zimam's own web rules back
// in line, so IPv6 turned on again in UFW gets its ranges, and an old rule for
// everyone in user6.rules goes. A change that waits for Keep is left alone.
func TestMaintenanceKeepsTheRestrictionInLine(t *testing.T) {
	var v4 string
	for _, p := range compiledV4 {
		v4 += tupleLine("80", p, "zimam:http") + tupleLine("443", p, "zimam:https")
	}
	run := func(waiting bool, v4, v6 string) (adds, deletes int) {
		t.Helper()
		e := newEnv(t, nil, sysexec.Script{Path: ufw, AnyArgs: true}, sysexec.Script{Path: systemdRun, AnyArgs: true})
		e.enable(t)
		e.writeRules(v4, v6)
		if err := write(e.d.Paths, state{AttemptedAt: e.now}); err != nil {
			t.Fatal(err)
		}
		if waiting {
			if _, _, err := changes.Begin(context.Background(), e.d, changes.Firewall, nil, time.Minute); err != nil {
				t.Fatal(err)
			}
		}
		if changed, err := Refresh(context.Background(), e.d); err != nil || changed {
			t.Fatalf("Refresh = %v, %v", changed, err)
		}
		for _, c := range e.run.Calls() {
			switch {
			case c.Path == ufw && c.Args[0] == "allow":
				adds++
			case c.Path == ufw && c.Args[0] == "delete":
				deletes++
			}
		}
		return adds, deletes
	}
	old := tupleLine("80", "::/0", "zimam:http")
	if adds, deletes := run(false, v4, old); adds != 2*len(compiledV6) || deletes != 1 {
		t.Errorf("IPv6 on again: %d adds, %d deletes", adds, deletes)
	}
	if adds, deletes := run(true, v4, old); adds+deletes != 0 {
		t.Errorf("while a change waits: %d adds, %d deletes", adds, deletes)
	}
	if adds, deletes := run(false, tupleLine("80", "0.0.0.0/0", "zimam:http"), ""); adds+deletes != 0 {
		t.Errorf("without the restriction: %d adds, %d deletes", adds, deletes)
	}
}

func TestOffRemovesConf(t *testing.T) {
	e := newEnv(t, nil, nginxOK()...)
	e.enable(t)
	res, err := Mode(context.Background(), e.d, contract.CloudflareModeParams{})
	if err != nil || res.Enabled || res.Change != nil {
		t.Fatalf("Mode = %+v, %v", res, err)
	}
	if _, err := os.Stat(e.d.Paths.NginxRealIPConf()); err == nil {
		t.Error("the realip conf is still there")
	}
	// Off again changes nothing and reloads nothing.
	calls := len(e.run.Calls())
	if _, err := Mode(context.Background(), e.d, contract.CloudflareModeParams{}); err != nil || len(e.run.Calls()) != calls {
		t.Errorf("Mode off twice = %v, ran %v", err, e.run.Calls()[calls:])
	}
}

func TestOnWritesConfWithoutGuard(t *testing.T) {
	e := newEnv(t, nil, nginxOK()...)
	res, err := Mode(context.Background(), e.d, contract.CloudflareModeParams{Enabled: true})
	if err != nil || !res.Enabled || res.Change != nil || res.Deadline != nil {
		t.Fatalf("Mode = %+v, %v", res, err)
	}
	conf, _ := os.ReadFile(e.d.Paths.NginxRealIPConf())
	if !strings.Contains(string(conf), "set_real_ip_from 173.245.48.0/20;") || !strings.Contains(string(conf), "real_ip_header CF-Connecting-IP;") {
		t.Errorf("realip conf:\n%s", conf)
	}
}

const jailsBefore = "[DEFAULT]\nignoreip = 127.0.0.1/8 ::1 203.0.113.7/32\n" +
	"\n[sshd]\nenabled = true\nmaxretry = 5\nfindtime = 600\nbantime = 3600\n" +
	"\n[zimam-panel]\nenabled = true\nmaxretry = 5\nfindtime = 600\nbantime = 3600\n" +
	"\n[zimam-site-auth]\nenabled = true\nmaxretry = 10\nfindtime = 600\nbantime = 600\n"

// withJails puts fail2ban and Zimam's jails on the server; testExit is what
// the first config test of new files ends with.
func (e *env) withJails(t *testing.T, testExit int) {
	t.Helper()
	p := e.d.Paths
	for path, content := range map[string]string{p.Fail2banClient(): "", p.Fail2banJails(): jailsBefore, p.EtcPasswd(): "zimam:x:997:995::/home/zimam:/usr/sbin/nologin\n", p.Fail2banPanelFilter(): ""} {
		if err := os.MkdirAll(filepath.Dir(path), 0o755); err != nil {
			t.Fatal(err)
		}
		if err := os.WriteFile(path, []byte(content), 0o644); err != nil {
			t.Fatal(err)
		}
	}
	const f2b = "/usr/bin/fail2ban-client"
	matched, jails := sysexec.Result{Stdout: []byte("1 matched")}, sysexec.Result{Stdout: []byte("`- Jail list:\tsshd, zimam-panel, zimam-site-auth\n")}
	for range 2 {
		e.run.Add(sysexec.Script{Path: systemctl, Args: []string{"is-active", "--quiet", "fail2ban.service"}})
		e.run.Add(sysexec.Script{Path: "/usr/bin/fail2ban-regex", AnyArgs: true, Result: matched})
		e.run.Add(sysexec.Script{Path: "/usr/bin/fail2ban-regex", AnyArgs: true, Result: matched})
		e.run.Add(sysexec.Script{Path: f2b, Args: []string{"-t"}, Result: sysexec.Result{ExitCode: testExit}})
		testExit = 0
		e.run.Add(sysexec.Script{Path: f2b, Args: []string{"reload", "--restart"}})
		e.run.Add(sysexec.Script{Path: f2b, Args: []string{"status"}, Result: jails})
	}
}

// Behind Cloudflare a ban on one of its addresses blocks every visitor who
// comes through it, so no jail bans them while the mode is on. The owner's
// own entries stay in both directions.
func TestModeKeepsCloudflareOutOfTheJails(t *testing.T) {
	e := newEnv(t, nil, append(nginxOK(), nginxOK()...)...)
	e.withJails(t, 0)
	for _, on := range []bool{true, false} {
		if _, err := Mode(context.Background(), e.d, contract.CloudflareModeParams{Enabled: on}); err != nil {
			t.Fatal(err)
		}
		b, _ := os.ReadFile(e.d.Paths.Fail2banJails())
		for _, want := range []string{" 173.245.48.0/20 ", " 2c0f:f248::/32\n"} {
			if strings.Contains(string(b), want) != on {
				t.Errorf("mode %v: %q in zimam.local: %v\n%s", on, want, !on, b)
			}
		}
		if !strings.Contains(string(b), "ignoreip = 127.0.0.1/8 ::1 203.0.113.7/32\n") {
			t.Errorf("mode %v: the owner's entry changed:\n%s", on, b)
		}
	}
}

// The mode is on even when the jails can't follow: maintenance renews them.
func TestModeStaysOnWhenTheJailsCannotFollow(t *testing.T) {
	e := newEnv(t, nil, nginxOK()...)
	e.withJails(t, 255)
	if res, err := Mode(context.Background(), e.d, contract.CloudflareModeParams{Enabled: true}); err != nil || !res.Enabled {
		t.Fatalf("Mode = %+v, %v", res, err)
	}
	if b, _ := os.ReadFile(e.d.Paths.Fail2banJails()); string(b) != jailsBefore {
		t.Errorf("zimam.local =\n%s", b)
	}
	if on, err := Enabled(e.d.Paths); err != nil || !on {
		t.Errorf("Enabled = %v, %v", on, err)
	}
}

func TestBadConfRestoresPrevious(t *testing.T) {
	bad := sysexec.Script{Path: nginxBin, Args: []string{"-t"}, Result: sysexec.Result{ExitCode: 1}}
	e := newEnv(t, nil, bad)
	_, err := Mode(context.Background(), e.d, contract.CloudflareModeParams{Enabled: true})
	if err == nil {
		t.Fatal("Mode succeeded after nginx -t failed")
	}
	if _, err := os.Stat(e.d.Paths.NginxRealIPConf()); err == nil {
		t.Error("the refused conf stayed")
	}
}

func TestRestrictOriginIsGuarded(t *testing.T) {
	e := newEnv(t, nil, append(nginxOK(),
		sysexec.Script{Path: systemdRun, AnyArgs: true},
		sysexec.Script{Path: ufw, AnyArgs: true})...)
	res, err := Mode(context.Background(), e.d, contract.CloudflareModeParams{Enabled: true, RestrictOrigin: true})
	if err != nil || !res.RestrictOrigin || res.Change == nil || res.Deadline == nil {
		t.Fatalf("Mode = %+v, %v", res, err)
	}
	if _, err := os.Stat(e.d.Paths.ChangeRecord(*res.Change)); err != nil {
		t.Errorf("no change record: %v", err)
	}
	var sawTimer bool
	for _, c := range e.run.Calls() {
		if c.Path == systemdRun {
			sawTimer = true
		}
		if c.Path == ufw && c.Args[0] == "allow" && !sawTimer {
			t.Errorf("ufw %q ran before the revert timer", c.Args)
		}
	}
	if !sawTimer {
		t.Error("no revert timer")
	}
}

// UFW refuses an IPv6 source with IPV6=no, as "ERROR: IPv6 support not enabled".
func TestRestrictOriginWithIPv6Off(t *testing.T) {
	e := newEnv(t, nil, append(nginxOK(),
		sysexec.Script{Path: systemdRun, AnyArgs: true},
		sysexec.Script{Path: ufw, AnyArgs: true})...)
	if err := os.WriteFile(e.d.Paths.UFWDefaults(), []byte("IPV6=no\n"), 0o644); err != nil {
		t.Fatal(err)
	}
	if _, err := Mode(context.Background(), e.d, contract.CloudflareModeParams{Enabled: true, RestrictOrigin: true}); err != nil {
		t.Fatal(err)
	}
	var adds int
	for _, c := range e.run.Calls() {
		if c.Path != ufw {
			continue
		}
		if strings.Contains(strings.Join(c.Args, " "), "::") {
			t.Errorf("ran ufw %q", c.Args)
		}
		if c.Args[0] == "allow" {
			adds++
		}
	}
	if want := 2 * len(compiledV4); adds != want {
		t.Errorf("%d adds, want %d", adds, want)
	}
}

func TestSameRestrictionNeedsNoGuard(t *testing.T) {
	e := newEnv(t, nil, nginxOK()...)
	e.writeRules(tupleLine("443", "173.245.48.0/20", "zimam:https"), "")
	res, err := Mode(context.Background(), e.d, contract.CloudflareModeParams{Enabled: true, RestrictOrigin: true})
	if err != nil || res.Change != nil {
		t.Errorf("Mode = %+v, %v; want no change to confirm", res, err)
	}
}

func TestRestrictOriginRefusedWithAnOpenRule(t *testing.T) {
	e := newEnv(t, nil)
	e.writeRules(tupleLine("80", "0.0.0.0/0", "zimam:http")+tupleLine("80,443", "0.0.0.0/0", ""), tupleLine("80,443", "::/0", ""))
	before, _ := os.ReadFile(e.d.Paths.UFWUserRules())
	_, err := Mode(context.Background(), e.d, contract.CloudflareModeParams{Enabled: true, RestrictOrigin: true})
	var ae *contract.AgentError
	if !errors.As(err, &ae) || ae.Code != contract.ErrConflict || strings.Count(ae.Message, "80,443/tcp") != 1 {
		t.Fatalf("Mode = %v; want a conflict that names the rule once", err)
	}
	if on, err := Enabled(e.d.Paths); err != nil || on {
		t.Errorf("Enabled = %v, %v; want the Nginx file not written", on, err)
	}
	if after, _ := os.ReadFile(e.d.Paths.UFWUserRules()); string(after) != string(before) || len(e.run.Calls()) != 0 {
		t.Errorf("UFW's rules =\n%s\nran %v; want nothing changed", after, e.run.Calls())
	}
}

func TestOpenRuleDoesNotBlockTurningOff(t *testing.T) {
	e := newEnv(t, nil, append(nginxOK(),
		sysexec.Script{Path: systemdRun, AnyArgs: true},
		sysexec.Script{Path: ufw, AnyArgs: true})...)
	e.enable(t)
	e.writeRules(tupleLine("443", "173.245.48.0/20", "zimam:https")+tupleLine("80,443", "0.0.0.0/0", ""), "")
	res, err := Mode(context.Background(), e.d, contract.CloudflareModeParams{})
	if err != nil || res.Change == nil {
		t.Errorf("Mode = %+v, %v; want the restriction lifted as a guarded change", res, err)
	}
}

func readState(t *testing.T, p paths.Paths) state {
	t.Helper()
	s, err := read(p)
	if err != nil {
		t.Fatal(err)
	}
	return s
}
