package logpolicy

import (
	"context"
	"errors"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"testing"
	"time"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/configtx"
	"github.com/mjood10tn/zimam/agent/internal/paths"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
)

func commands(run *sysexec.FakeRunner) []string {
	var lines []string
	for _, c := range run.Calls() {
		lines = append(lines, strings.Join(append([]string{c.Path}, c.Args...), " "))
	}
	return lines
}

func newDeps(t *testing.T) (sysexec.Deps, *sysexec.FakeRunner) {
	t.Helper()
	p := paths.Paths{Root: t.TempDir()}
	if err := os.MkdirAll(p.ConfigDir(), 0o755); err != nil {
		t.Fatal(err)
	}
	run := sysexec.NewFakeRunner()
	return sysexec.Deps{Paths: p, Run: run, Logf: t.Logf}, run
}

// logrotateTest is logrotate -d over one rules file.
func logrotateTest(p paths.Paths, file string) sysexec.Script {
	return sysexec.Script{Path: "/usr/sbin/logrotate", Args: []string{"-d", "--state", p.LogrotateState(), file}}
}

// siteTest is the test of a site's rules, over their copy without the home.
func siteTest(p paths.Paths, name contract.SiteName) sysexec.Script {
	return logrotateTest(p, p.SiteLogrotateConf(name)+".zimam-tmp")
}

var restartJournald = sysexec.Script{Path: "/usr/bin/systemctl", Args: []string{"restart", "systemd-journald"}}

func line(s sysexec.Script) string { return strings.Join(append([]string{s.Path}, s.Args...), " ") }

var policy = Policy{RetentionDays: 30, AuditRetentionDays: 365, SiteCapBytes: contract.SiteCapBytes(5 * contract.GiB)}

func files(p paths.Paths, sites ...contract.SiteName) []string {
	all := []string{p.LogrotateConf(), p.OwnLogrotateConf(), p.JournaldDropIn()}
	for _, s := range sites {
		all = append(all, p.SiteLogrotateConf(s))
	}
	return all
}

func TestPolicyRestartsJournald(t *testing.T) {
	d, run := newDeps(t)
	run.Add(logrotateTest(d.Paths, d.Paths.OwnLogrotateConf()))
	run.Add(siteTest(d.Paths, "shop"))
	run.Add(siteTest(d.Paths, "blog"))
	run.Add(restartJournald)
	if err := Apply(context.Background(), d, policy, []Site{{Name: "shop", Type: contract.SiteStatic}, {Name: "blog", Type: contract.SiteLaravel}}); err != nil {
		t.Fatalf("Apply: %v", err)
	}
	for _, path := range files(d.Paths, "shop", "blog") {
		if fi, err := os.Stat(path); err != nil {
			t.Error(err)
		} else if fi.Mode().Perm() != 0o644 {
			t.Errorf("%s: mode %v, want 0644", path, fi.Mode().Perm())
		}
	}
	if b, _ := os.ReadFile(d.Paths.SiteLogrotateConf("blog")); !strings.Contains(string(b), "/home/s_blog/site/shared/storage/logs/*.log {") {
		t.Errorf("the laravel site's rules don't rotate its storage's logs:\n%s", b)
	}
	if b, _ := os.ReadFile(d.Paths.SiteLogrotateConf("shop")); strings.Contains(string(b), "shared/storage") {
		t.Errorf("the static site's rules rotate a Laravel log:\n%s", b)
	}
	for path, want := range map[string]string{
		d.Paths.SiteLogrotateConf("shop"): "/var/log/zimam/sites/shop/*.log {",
		d.Paths.SiteLogrotateConf("blog"): "    su s_blog s_blog\n",
		d.Paths.OwnLogrotateConf():        "    su zimam zimam\n",
		d.Paths.JournaldDropIn():          "MaxRetentionSec=30day\n",
		d.Paths.LogrotateConf():           "include /etc/zimam/logrotate.d\n",
	} {
		if b, _ := os.ReadFile(path); !strings.Contains(string(b), want) || (strings.Contains(path, "logrotate.d") && !strings.Contains(string(b), "maxage 30\n")) {
			t.Errorf("%s lacks %q or maxage 30:\n%s", filepath.Base(path), want, b)
		}
	}
	want := []string{
		line(logrotateTest(d.Paths, d.Paths.OwnLogrotateConf())),
		line(siteTest(d.Paths, "shop")),
		line(siteTest(d.Paths, "blog")),
		line(restartJournald),
	}
	if got := commands(run); !slices.Equal(got, want) {
		t.Errorf("ran %q, want %q", got, want)
	}
	if left, _ := filepath.Glob(filepath.Join(d.Paths.LogrotateDir(), "*.zimam-tmp")); len(left) != 0 {
		t.Errorf("the tested copies were left: %q", left)
	}
}

func TestPolicyRollbackOnLogrotateFailure(t *testing.T) {
	d, run := newDeps(t)
	for _, path := range files(d.Paths, "shop") {
		if err := os.MkdirAll(filepath.Dir(path), 0o755); err != nil {
			t.Fatal(err)
		}
		if err := os.WriteFile(path, []byte("previous\n"), 0o644); err != nil {
			t.Fatal(err)
		}
	}
	run.Add(logrotateTest(d.Paths, d.Paths.OwnLogrotateConf()))
	bad := siteTest(d.Paths, "shop")
	bad.Result = sysexec.Result{ExitCode: 1, Stderr: []byte("error: site-shop.conf:3 unknown user 's_shop'\n")}
	run.Add(bad)
	run.Add(siteTest(d.Paths, "shop")) // the retest
	err := Apply(context.Background(), d, policy, []Site{{Name: "shop", Type: contract.SitePHP}})
	var failed *configtx.TestFailed
	if !errors.As(err, &failed) || !strings.Contains(err.Error(), "unknown user 's_shop'") {
		t.Fatalf("Apply = %v, want a test failure with logrotate's output", err)
	}
	for _, path := range files(d.Paths, "shop") {
		if b, _ := os.ReadFile(path); string(b) != "previous\n" {
			t.Errorf("%s = %q, want the previous file back", filepath.Base(path), b)
		}
	}
	if slices.Contains(commands(run), line(restartJournald)) {
		t.Error("journald was restarted after a failed test")
	}
}

func TestPolicyRefusesInvalidValues(t *testing.T) {
	for name, c := range map[string]struct {
		p     Policy
		sites []Site
	}{
		"no retention":       {Policy{RetentionDays: 0, AuditRetentionDays: 365, SiteCapBytes: policy.SiteCapBytes}, nil},
		"no audit retention": {Policy{RetentionDays: 14, SiteCapBytes: policy.SiteCapBytes}, nil},
		"no cap":             {Policy{RetentionDays: 14, AuditRetentionDays: 365}, nil},
		"bad site":           {policy, []Site{{Name: "../shop", Type: contract.SiteStatic}}},
		"bad site type":      {policy, []Site{{Name: "shop", Type: "wordpress"}}},
	} {
		d, run := newDeps(t)
		if err := Apply(context.Background(), d, c.p, c.sites); err == nil {
			t.Errorf("%s: Apply succeeded", name)
		}
		if got := commands(run); len(got) != 0 {
			t.Errorf("%s: ran %q", name, got)
		}
		if _, err := os.Stat(d.Paths.LogrotateConf()); err == nil {
			t.Errorf("%s: wrote logrotate.conf", name)
		}
	}
}

// A new site gets its own rules, tested with logrotate -d, without the
// journald restart a policy change needs; rules already as rendered are
// left alone.
func TestApplySite(t *testing.T) {
	d, run := newDeps(t)
	run.Add(siteTest(d.Paths, "shop"))
	if err := ApplySite(context.Background(), d, "shop", contract.SiteStatic, 30); err != nil {
		t.Fatalf("ApplySite: %v", err)
	}
	if got := commands(run); !slices.Equal(got, []string{line(siteTest(d.Paths, "shop"))}) {
		t.Errorf("ran %q, want only logrotate -d", got)
	}
	b, err := os.ReadFile(d.Paths.SiteLogrotateConf("shop"))
	if err != nil || !strings.Contains(string(b), "/var/log/zimam/sites/shop/*.log {") || !strings.Contains(string(b), "maxage 30\n") {
		t.Fatalf("rules = %q, %v", b, err)
	}
	if err := ApplySite(context.Background(), d, "shop", contract.SiteStatic, 30); err != nil {
		t.Fatal(err)
	}
	if n := len(run.Calls()); n != 1 {
		t.Errorf("the second ApplySite ran %d commands in all, want none of its own", n)
	}
	if err := ApplySite(context.Background(), d, "shop", contract.SiteStatic, 0); err == nil {
		t.Error("ApplySite accepted 0 days")
	}
	if err := ApplySite(context.Background(), d, "shop", "wordpress", 30); err == nil {
		t.Error("ApplySite accepted an unknown site type")
	}

	// A laravel site's rules also rotate its storage's logs, and a retry
	// that finds them written changes nothing.
	run.Add(siteTest(d.Paths, "app"))
	if err := ApplySite(context.Background(), d, "app", contract.SiteLaravel, 30); err != nil {
		t.Fatal(err)
	}
	if b, _ := os.ReadFile(d.Paths.SiteLogrotateConf("app")); !strings.Contains(string(b), "/home/s_app/site/shared/storage/logs/*.log {") {
		t.Errorf("the laravel rules:\n%s", b)
	}
}

// brokenHome answers logrotate -d as the real one does while site alpha's
// logs/ has mode 000 or is a regular file: it exits 1 over any rules that
// name alpha's home, and an include brings every site's rules in. It rejects
// unknown users too, as a rule that is bad in itself.
type brokenHome struct {
	t *testing.T
	p paths.Paths
}

func (r brokenHome) Run(_ context.Context, c sysexec.Cmd) (sysexec.Result, error) {
	if c.Path != "/usr/sbin/logrotate" {
		return sysexec.Result{}, nil
	}
	file := c.Args[len(c.Args)-1]
	rules, err := os.ReadFile(file)
	if err != nil {
		r.t.Errorf("logrotate -d over %s: %v", file, err)
	}
	if file == r.p.LogrotateConf() {
		included, _ := filepath.Glob(filepath.Join(r.p.LogrotateDir(), "*.conf"))
		for _, f := range included {
			b, _ := os.ReadFile(f)
			rules = append(rules, b...)
		}
	}
	msg := ""
	switch {
	case strings.Contains(string(rules), "/home/s_alpha/"):
		msg = "error: stat of /home/s_alpha/logs/*.log failed: Permission denied"
	case strings.Contains(string(rules), "su s_ghost "):
		msg = "error: " + file + ":19 unknown user 's_ghost'"
	default:
		return sysexec.Result{}, nil
	}
	return sysexec.Result{ExitCode: 1, Stderr: []byte(msg)}, &sysexec.ExitError{Path: c.Path, Code: 1, Stderr: []byte(msg)}
}

// What a site's user did to its own log folders decides nothing: a new site
// gets its rules, the site itself too, and a policy change goes through. Rules
// that are bad in themselves are still refused.
func TestBrokenHomeDoesNotFailTheRulesTest(t *testing.T) {
	d, _ := newDeps(t)
	d.Run = brokenHome{t, d.Paths}
	for _, s := range []Site{{Name: "alpha", Type: contract.SiteLaravel}, {Name: "beta", Type: contract.SiteStatic}} {
		if err := ApplySite(context.Background(), d, s.Name, s.Type, 14); err != nil {
			t.Errorf("ApplySite(%s): %v", s.Name, err)
		}
	}
	all := []Site{{Name: "alpha", Type: contract.SiteLaravel}, {Name: "beta", Type: contract.SiteStatic}}
	if err := Apply(context.Background(), d, policy, all); err != nil {
		t.Errorf("Apply: %v", err)
	}
	for _, s := range all {
		if b, _ := os.ReadFile(d.Paths.SiteLogrotateConf(s.Name)); !strings.Contains(string(b), "maxage 30\n") || !strings.Contains(string(b), "/home/s_"+string(s.Name)+"/logs/*.log {") {
			t.Errorf("%s's rules = %q, want its own home's logs and 30 days", s.Name, b)
		}
	}

	var failed *configtx.TestFailed
	if err := ApplySite(context.Background(), d, "ghost", contract.SiteStatic, 14); !errors.As(err, &failed) || strings.Contains(err.Error(), "restored configuration") {
		t.Errorf("ApplySite with an unknown user = %v, want only the test's failure", err)
	}
	if _, err := os.Stat(d.Paths.SiteLogrotateConf("ghost")); !errors.Is(err, os.ErrNotExist) {
		t.Errorf("the refused rules stayed: %v", err)
	}
	if err := Apply(context.Background(), d, policy, append(all, Site{Name: "ghost", Type: contract.SiteStatic})); !errors.As(err, &failed) {
		t.Errorf("Apply with an unknown user = %v, want the test's failure", err)
	}
}

// WithLock holds the logrotate lock for its function, and two callers
// never overlap.
func TestWithLockSerialises(t *testing.T) {
	d, _ := newDeps(t)
	inside := make(chan struct{})
	release := make(chan struct{})
	done := make(chan error, 1)
	go func() {
		done <- WithLock(context.Background(), d.Paths, func() error {
			close(inside)
			<-release
			return nil
		})
	}()
	<-inside
	second := make(chan struct{})
	go func() {
		WithLock(context.Background(), d.Paths, func() error { close(second); return nil })
	}()
	select {
	case <-second:
		t.Fatal("a second caller ran while the lock was held")
	case <-time.After(200 * time.Millisecond):
	}
	close(release)
	if err := <-done; err != nil {
		t.Fatal(err)
	}
	select {
	case <-second:
	case <-time.After(5 * time.Second):
		t.Fatal("the second caller never got the lock")
	}
	if fi, err := os.Stat(d.Paths.LogrotateLock()); err != nil || fi.Mode().Perm() != 0o600 {
		t.Errorf("lock file: %v, %v; want 0600", fi, err)
	}
}

// A caller whose context ends stops waiting for the lock and never runs
// its function: a cancelled job doesn't sit behind another for minutes.
func TestWithLockStopsWaitingWhenTheContextEnds(t *testing.T) {
	d, _ := newDeps(t)
	inside := make(chan struct{})
	release := make(chan struct{})
	held := make(chan error, 1)
	go func() {
		held <- WithLock(context.Background(), d.Paths, func() error {
			close(inside)
			<-release
			return nil
		})
	}()
	<-inside
	defer func() {
		close(release)
		if err := <-held; err != nil {
			t.Error(err)
		}
	}()
	ctx, cancel := context.WithCancel(context.Background())
	time.AfterFunc(100*time.Millisecond, cancel)
	ran := false
	done := make(chan error, 1)
	go func() {
		done <- WithLock(ctx, d.Paths, func() error { ran = true; return nil })
	}()
	select {
	case err := <-done:
		if !errors.Is(err, context.Canceled) {
			t.Errorf("err = %v, want context.Canceled", err)
		}
	case <-time.After(5 * time.Second):
		t.Fatal("WithLock kept waiting after its context was cancelled")
	}
	if ran {
		t.Error("the function ran without the lock")
	}
}
