package osupdates

import (
	"context"
	"errors"
	"os"
	"path/filepath"
	"slices"
	"strconv"
	"strings"
	"testing"
	"time"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/paths"
	"github.com/mjood10tn/zimam/agent/internal/php"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
)

var testNow = time.Date(2026, 11, 24, 12, 0, 0, 0, time.UTC)

type env struct {
	d   sysexec.Deps
	run *sysexec.FakeRunner
}

func newEnv(t *testing.T, scripts ...sysexec.Script) env {
	t.Helper()
	p := paths.Paths{Root: t.TempDir()}
	for _, dir := range []string{filepath.Dir(p.AptAutoUpgrades()), p.LocksDir(), p.StateDir(), filepath.Dir(p.UnattendedUpgrade())} {
		if err := os.MkdirAll(dir, 0o755); err != nil {
			t.Fatal(err)
		}
	}
	run := sysexec.NewFakeRunner(scripts...)
	return env{d: sysexec.Deps{Paths: p, Run: run, Logf: t.Logf, Now: func() time.Time { return testNow }}, run: run}
}

func touch(t *testing.T, path string) {
	t.Helper()
	if err := os.MkdirAll(filepath.Dir(path), 0o755); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(path, nil, 0o755); err != nil {
		t.Fatal(err)
	}
}

func dump(out string) sysexec.Script {
	return sysexec.Script{Path: aptConfig, Args: []string{"dump"}, Result: sysexec.Result{Stdout: []byte(out)}}
}

const dumpOn = `APT::Periodic::Update-Package-Lists "1";
APT::Periodic::Unattended-Upgrade "1";
Unattended-Upgrade::Automatic-Reboot "true";
Unattended-Upgrade::Automatic-Reboot-Time "03:30";
`

const dumpOff = `APT::Periodic::Update-Package-Lists "0";
APT::Periodic::Unattended-Upgrade "0";
Unattended-Upgrade::Automatic-Reboot "false";
`

func timers() sysexec.Script {
	return sysexec.Script{Path: systemctl, Args: []string{"enable", "--now", "apt-daily.timer", "apt-daily-upgrade.timer"}}
}

func called(e env, path string, args ...string) bool {
	return slices.ContainsFunc(e.run.Calls(), func(c sysexec.Call) bool { return c.Path == path && slices.Equal(c.Args, args) })
}

func TestAutoWritesDropInsAndEnablesTimers(t *testing.T) {
	e := newEnv(t, dump(dumpOn), timers())
	touch(t, e.d.Paths.UnattendedUpgrade())
	got, err := Auto(context.Background(), e.d, contract.UpdatesAutoParams{Enabled: true, AutoReboot: true, RebootTime: "03:30"})
	if err != nil {
		t.Fatal(err)
	}
	if got != (contract.AutoUpdates{Enabled: true, AutoReboot: true, RebootTime: "03:30"}) {
		t.Errorf("Auto = %+v", got)
	}
	b, _ := os.ReadFile(e.d.Paths.AptAutoUpgrades())
	r, _ := os.ReadFile(e.d.Paths.AptUnattendedReboot())
	if !strings.Contains(string(b), `Unattended-Upgrade "1";`) || !strings.Contains(string(r), `Automatic-Reboot-Time "03:30";`) {
		t.Errorf("drop-ins:\n%s\n%s", b, r)
	}
	// TestAutoEnablesTimers.
	if !called(e, systemctl, "enable", "--now", "apt-daily.timer", "apt-daily-upgrade.timer") {
		t.Error("the apt timers weren't enabled")
	}
}

func TestAutoInstallsPackageWhenMissing(t *testing.T) {
	e := newEnv(t, dump(dumpOff),
		sysexec.Script{Path: aptGet, AnyArgs: true})
	if _, err := Auto(context.Background(), e.d, contract.UpdatesAutoParams{}); err != nil {
		t.Fatal(err)
	}
	if !slices.ContainsFunc(e.run.Calls(), func(c sysexec.Call) bool { return c.Path == aptGet && slices.Contains(c.Args, "unattended-upgrades") }) {
		t.Errorf("unattended-upgrades wasn't installed: %v", e.run.Calls())
	}
	if called(e, systemctl, "enable", "--now", "apt-daily.timer", "apt-daily-upgrade.timer") {
		t.Error("timers enabled while updates are off")
	}
}

func TestAutoBadConfigRestoresPrevious(t *testing.T) {
	// apt-config still reads the old values: something overrides Zimam's file.
	e := newEnv(t, dump(dumpOff), dump(dumpOff))
	touch(t, e.d.Paths.UnattendedUpgrade())
	if err := os.WriteFile(e.d.Paths.AptAutoUpgrades(), []byte("old\n"), 0o644); err != nil {
		t.Fatal(err)
	}
	if _, err := Auto(context.Background(), e.d, contract.UpdatesAutoParams{Enabled: true}); err == nil {
		t.Fatal("Auto succeeded though apt-config didn't read the new values")
	}
	if b, _ := os.ReadFile(e.d.Paths.AptAutoUpgrades()); string(b) != "old\n" {
		t.Errorf("drop-in is %q, want the old one back", b)
	}
	if _, err := os.Stat(e.d.Paths.AptUnattendedReboot()); err == nil {
		t.Error("the new reboot drop-in stayed")
	}
}

func TestReadAuto(t *testing.T) {
	e := newEnv(t, dump(dumpOn))
	got, err := ReadAuto(context.Background(), e.d)
	if err != nil || got != (contract.AutoUpdates{Enabled: true, AutoReboot: true, RebootTime: "03:30"}) {
		t.Errorf("ReadAuto = %+v, %v", got, err)
	}
	// A reboot time without the reboot is not reported.
	e = newEnv(t, dump("APT::Periodic::Unattended-Upgrade \"1\";\nAPT::Periodic::Update-Package-Lists \"1\";\nUnattended-Upgrade::Automatic-Reboot-Time \"02:00\";\n"))
	got, _ = ReadAuto(context.Background(), e.d)
	if got != (contract.AutoUpdates{Enabled: true}) {
		t.Errorf("ReadAuto = %+v", got)
	}
}

func dpkgQuery(out string) sysexec.Script {
	return sysexec.Script{Path: dpkgQueryBin, Args: dpkgQueryArgs, Result: sysexec.Result{Stdout: []byte(out)}}
}

func installScripts(scope contract.UpdatesScope, upgradeOut string) []sysexec.Script {
	upgrade := sysexec.Script{Path: unattendedUpgrade, Args: []string{"--verbose"}, Result: sysexec.Result{Stdout: []byte(upgradeOut)}}
	if scope == "all" {
		upgrade = sysexec.Script{Path: aptGet, Args: allUpgradeArgs(), Result: sysexec.Result{Stdout: []byte(upgradeOut)}}
	}
	return []sysexec.Script{
		dpkgQuery("gzip\t1.14-1\tii \nopenssl\t3.5.0-1\tii \nold-gone\t1.0\trc \n"),
		{Path: aptGet, Args: []string{"-o", "DPkg::Lock::Timeout=300", "update"}},
		upgrade,
		dpkgQuery("gzip\t1.14-1.1\tii \nopenssl\t3.5.0-1\tii \nlinux-image-7.0.0-9\t7.0.0-9.9\tii \nold-gone\t1.0\trc \n"),
		{Path: aptCheckBin, Result: sysexec.Result{Stderr: []byte("3;0")}},
	}
}

const restartOut = "Unpacking gzip ...\nRestarting services...\n systemctl restart nginx.service php8.4-fpm.service\nNo containers need to be restarted.\n"

func TestInstallSecurityRunsUnattendedUpgrade(t *testing.T) {
	e := newEnv(t, installScripts("security", restartOut)...)
	touch(t, e.d.Paths.AptCheck())
	touch(t, e.d.Paths.RebootRequired())
	res, err := Install(context.Background(), e.d, "security")
	if err != nil {
		t.Fatal(err)
	}
	// TestInstallReportsUpgradedFromDpkgDiff.
	want := []contract.UpgradedPackage{{Package: "gzip", From: "1.14-1", To: "1.14-1.1"}, {Package: "linux-image-7.0.0-9", From: "", To: "7.0.0-9.9"}}
	if !slices.Equal(res.Upgraded, want) {
		t.Errorf("upgraded = %+v", res.Upgraded)
	}
	if !slices.Equal(res.Restarted, []string{"nginx.service", "php8.4-fpm.service"}) {
		t.Errorf("restarted = %v", res.Restarted)
	}
	// TestInstallReportsRebootRequired, TestInstallRefreshesCounts.
	if !res.RebootRequired || res.SecurityPendingAfter == nil || *res.SecurityPendingAfter != 0 {
		t.Errorf("result = %+v", res)
	}
	b, err := os.ReadFile(e.d.Paths.NeedrestartConf())
	if err != nil || !strings.Contains(string(b), "qr(^zimam-)") {
		t.Errorf("needrestart conf %q, %v", b, err)
	}
	// TestInstallEnvironmentNoninteractive.
	for _, c := range e.run.Calls() {
		if (c.Path == aptGet || c.Path == unattendedUpgrade) && !slices.Contains(c.Env, "DEBIAN_FRONTEND=noninteractive") {
			t.Errorf("%s %v ran without DEBIAN_FRONTEND=noninteractive", c.Path, c.Args)
		}
	}
}

// setLockWait shortens the wait for a package lock for one test.
func setLockWait(t *testing.T, wait, retry time.Duration) {
	t.Helper()
	oldWait, oldRetry := lockWait, lockRetry
	lockWait, lockRetry = wait, retry
	t.Cleanup(func() { lockWait, lockRetry = oldWait, oldRetry })
}

// failedUpgrade is an unattended-upgrade run that prints out and exits 1.
func failedUpgrade(out string) sysexec.Script {
	return sysexec.Script{Path: unattendedUpgrade, Args: []string{"--verbose"}, Result: sysexec.Result{ExitCode: 1, Stdout: []byte(out)}}
}

const lockedOut = "Lock file is already taken, exiting\n"

func countUpgrades(e env) (n int) {
	for _, c := range e.run.Calls() {
		if c.Path == unattendedUpgrade {
			n++
		}
	}
	return n
}

func TestInstallSecurityWaitsForTakenLock(t *testing.T) {
	setLockWait(t, 50*time.Millisecond, 10*time.Millisecond)
	// Scripts for one command answer in order: two locked runs, then the real one.
	e := newEnv(t, slices.Insert(installScripts("security", ""), 2, failedUpgrade(lockedOut), failedUpgrade(lockedOut))...)
	touch(t, e.d.Paths.AptCheck())
	if _, err := Install(context.Background(), e.d, "security"); err != nil {
		t.Fatal(err)
	}
	if n := countUpgrades(e); n != 3 {
		t.Errorf("unattended-upgrade ran %d times, want 3", n)
	}
}

func TestInstallSecurityGivesUpWhenLockStaysTaken(t *testing.T) {
	setLockWait(t, 50*time.Millisecond, 10*time.Millisecond)
	e := newEnv(t, append(installScripts("security", "")[:2], failedUpgrade(lockedOut))...)
	_, err := Install(context.Background(), e.d, "security")
	if err == nil || !strings.Contains(err.Error(), "another security update is still running") {
		t.Fatalf("err = %v", err)
	}
	if n := countUpgrades(e); n != 6 {
		t.Errorf("unattended-upgrade ran %d times, want 6", n)
	}
}

func TestInstallSecurityDoesNotRetryOtherFailures(t *testing.T) {
	setLockWait(t, 50*time.Millisecond, 10*time.Millisecond)
	e := newEnv(t, append(installScripts("security", "")[:2], failedUpgrade("Lock could not be acquired (another package manager running?)\n"))...)
	if _, err := Install(context.Background(), e.d, "security"); err == nil {
		t.Fatal("want an error")
	}
	if n := countUpgrades(e); n != 1 {
		t.Errorf("unattended-upgrade ran %d times, want 1", n)
	}
}

func TestInstallSecurityLockWaitStopsOnCancel(t *testing.T) {
	setLockWait(t, time.Hour, time.Hour)
	e := newEnv(t, append(installScripts("security", "")[:2], failedUpgrade(lockedOut))...)
	ctx, cancel := context.WithCancel(context.Background())
	defer cancel()
	e.d.Logf = func(f string, _ ...any) {
		if strings.HasPrefix(f, "Another security update") {
			cancel()
		}
	}
	if _, err := Install(ctx, e.d, "security"); !errors.Is(err, context.Canceled) {
		t.Fatalf("err = %v, want context.Canceled", err)
	}
	if n := countUpgrades(e); n != 1 {
		t.Errorf("unattended-upgrade ran %d times, want 1", n)
	}
}

// apt's lists lock (apt-daily, or maintenance's repository refresh) makes
// apt-get update fail at once; Install waits for it.
func TestInstallWaitsForTakenListsLock(t *testing.T) {
	wait, retry := php.ListsLockWait, php.ListsLockRetry
	php.ListsLockWait, php.ListsLockRetry = 50*time.Millisecond, 10*time.Millisecond
	t.Cleanup(func() { php.ListsLockWait, php.ListsLockRetry = wait, retry })
	locked := installScripts("security", "")[1] // apt-get update
	locked.Result = sysexec.Result{ExitCode: 100, Stderr: []byte(
		"E: Could not get lock /var/lib/apt/lists/lock. It is held by process 1358 (apt-get)\nE: Unable to lock directory /var/lib/apt/lists/\n")}
	e := newEnv(t, append([]sysexec.Script{locked}, installScripts("security", "")...)...)
	touch(t, e.d.Paths.AptCheck())
	if _, err := Install(context.Background(), e.d, "security"); err != nil {
		t.Fatal(err)
	}
}

func TestInstallAllUsesConfoldAndNeverDistUpgrade(t *testing.T) {
	e := newEnv(t, installScripts("all", "")...)
	touch(t, e.d.Paths.AptCheck())
	res, err := Install(context.Background(), e.d, "all")
	if err != nil {
		t.Fatal(err)
	}
	if res.RebootRequired || len(res.Restarted) != 0 {
		t.Errorf("result = %+v", res)
	}
	for _, c := range e.run.Calls() {
		if c.Path == unattendedUpgrade || slices.Contains(c.Args, "dist-upgrade") || slices.Contains(c.Args, "full-upgrade") {
			t.Errorf("ran %s %v", c.Path, c.Args)
		}
	}
	if !called(e, aptGet, allUpgradeArgs()...) {
		t.Error("apt-get upgrade with --force-confold didn't run")
	}
}

func TestRebootAtRendersShutdownArgv(t *testing.T) {
	e := newEnv(t, sysexec.Script{Path: shutdown, Args: []string{"-r", "03:30"}})
	res, err := Reboot(context.Background(), e.d, "03:30")
	if err != nil {
		t.Fatal(err)
	}
	// The next 03:30 in the server's zone, within 24 hours.
	at := res.ScheduledAt.In(time.Local)
	if at.Hour() != 3 || at.Minute() != 30 || !at.After(testNow) || at.Sub(testNow) > 24*time.Hour {
		t.Errorf("scheduled at %v", res.ScheduledAt)
	}
}

func TestRebootNowAfterResultWritten(t *testing.T) {
	e := newEnv(t, sysexec.Script{Path: systemdRun, AnyArgs: true})
	res, err := Reboot(context.Background(), e.d, "now")
	if err != nil {
		t.Fatal(err)
	}
	// The reboot is a timer a few seconds on, so the job's result and audit
	// entry are written first.
	c := e.run.Calls()[0]
	if !slices.Contains(c.Args, "--on-active=15s") {
		t.Errorf("systemd-run %v", c.Args)
	}
	if !slices.Equal(c.Args[len(c.Args)-2:], []string{systemctl, "reboot"}) || !res.ScheduledAt.Equal(testNow.Add(rebootDelay)) {
		t.Errorf("reboot %v at %v", c.Args, res.ScheduledAt)
	}
}

func TestRebootCancel(t *testing.T) {
	e := newEnv(t, sysexec.Script{Path: shutdown, Args: []string{"-c"}}, sysexec.Script{Path: systemctl, Args: []string{"stop", "zimam-reboot.timer"}})
	writeScheduled(t, e.d.Paths)
	res, err := Cancel(context.Background(), e.d)
	if err != nil || !res.Cancelled {
		t.Errorf("Cancel = %+v, %v", res, err)
	}
	if !called(e, shutdown, "-c") {
		t.Error("shutdown -c didn't run")
	}
}

func writeScheduled(t *testing.T, p paths.Paths) {
	t.Helper()
	if err := os.MkdirAll(filepath.Dir(p.ShutdownScheduled()), 0o755); err != nil {
		t.Fatal(err)
	}
	usec := time.Date(2026, 11, 25, 3, 30, 0, 0, time.UTC).UnixMicro()
	if err := os.WriteFile(p.ShutdownScheduled(), []byte("USEC="+strconv.FormatInt(usec, 10)+"\nWARN_WALL=1\nMODE=reboot\n"), 0o644); err != nil {
		t.Fatal(err)
	}
}

func TestStatusReportsScheduledReboot(t *testing.T) {
	e := newEnv(t)
	if at := ScheduledReboot(e.d.Paths); at != nil {
		t.Errorf("no file: %v", at)
	}
	writeScheduled(t, e.d.Paths)
	if at := ScheduledReboot(e.d.Paths); at == nil || !at.Equal(time.Date(2026, 11, 25, 3, 30, 0, 0, time.UTC)) {
		t.Errorf("ScheduledReboot = %v", at)
	}
	if err := os.WriteFile(e.d.Paths.ShutdownScheduled(), []byte("USEC=1\nMODE=poweroff\n"), 0o644); err != nil {
		t.Fatal(err)
	}
	if at := ScheduledReboot(e.d.Paths); at != nil {
		t.Errorf("a poweroff counted as a reboot: %v", at)
	}
}

// needrestart lists the restarts it defers (dbus, logind, itself) after the
// ones it ran; those didn't restart (seen on 26.04).
func TestRestartedLeavesOutDeferredRestarts(t *testing.T) {
	out := "Restarting services...\n systemctl restart cron.service nginx.service\n\nService restarts being deferred:\n /etc/needrestart/restart.d/dbus.service\n systemctl restart systemd-logind.service\n\nNo containers need to be restarted.\nRestarting services...\n systemctl restart ssh.service\n"
	if got := restarted([]byte(out)); !slices.Equal(got, []string{"cron.service", "nginx.service", "ssh.service"}) {
		t.Errorf("restarted = %v", got)
	}
}
