package systemd

import (
	"context"
	"errors"
	"io/fs"
	"os"
	"slices"
	"strings"
	"testing"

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

func newDeps(t *testing.T, scripts ...sysexec.Script) (sysexec.Deps, *sysexec.FakeRunner) {
	t.Helper()
	p := paths.Paths{Root: t.TempDir()}
	if err := os.MkdirAll(p.Root+"/etc/systemd/system", 0o755); err != nil {
		t.Fatal(err)
	}
	run := sysexec.NewFakeRunner(scripts...)
	return sysexec.Deps{Paths: p, Run: run, Logf: t.Logf}, run
}

func verify(p paths.Paths, names ...string) sysexec.Script {
	args := []string{"verify"}
	for _, n := range names {
		args = append(args, p.SystemdUnit(n))
	}
	return sysexec.Script{Path: "/usr/bin/systemd-analyze", Args: args}
}

func systemctlCmd(args ...string) sysexec.Script {
	return sysexec.Script{Path: "/usr/bin/systemctl", Args: args}
}

func line(s sysexec.Script) string { return strings.Join(append([]string{s.Path}, s.Args...), " ") }

var maintenance = []Unit{
	{Name: "zimam-maintenance.service", Content: []byte("[Service]\nType=oneshot\n")},
	{Name: "zimam-maintenance.timer", Content: []byte("[Timer]\nOnCalendar=*:0/15\n"), Enable: true},
}

func TestInstallUnitsReloadsAndEnables(t *testing.T) {
	d, run := newDeps(t)
	v := verify(d.Paths, "zimam-maintenance.service", "zimam-maintenance.timer")
	run.Add(v)
	run.Add(systemctlCmd("daemon-reload"))
	run.Add(systemctlCmd("enable", "--now", "zimam-maintenance.timer"))
	if err := InstallUnits(context.Background(), d, maintenance); err != nil {
		t.Fatalf("InstallUnits: %v", err)
	}
	for _, u := range maintenance {
		b, err := os.ReadFile(d.Paths.SystemdUnit(u.Name))
		if err != nil || string(b) != string(u.Content) {
			t.Errorf("%s = %q, %v", u.Name, b, err)
		}
		if fi, err := os.Stat(d.Paths.SystemdUnit(u.Name)); err != nil {
			t.Error(err)
		} else if fi.Mode().Perm() != 0o644 {
			t.Errorf("%s: mode %v, want 0644", u.Name, fi.Mode().Perm())
		}
	}
	// A timer-run service is started by its timer, so only the timer is
	// enabled.
	want := []string{line(v), "/usr/bin/systemctl daemon-reload", "/usr/bin/systemctl enable --now zimam-maintenance.timer"}
	if got := commands(run); !slices.Equal(got, want) {
		t.Errorf("ran %q, want %q", got, want)
	}
}

// The drop-ins that keep a site's programs off MySQL's and
// Valkey's ports are written with the units and take effect with the same
// daemon-reload. systemd-analyze verify takes units, not drop-ins: it reads
// zimam-.service.d with Zimam's own.
func TestInstallUnitsWritesDropIns(t *testing.T) {
	d, run := newDeps(t)
	run.Add(verify(d.Paths, "zimam-maintenance.service"))
	run.Add(systemctlCmd("daemon-reload"))
	dropIn := Unit{Name: "cron.service.d/50-zimam.conf", Content: []byte("[Service]\nSocketBindDeny=6379\n")}
	if err := InstallUnits(context.Background(), d, []Unit{maintenance[0], dropIn}); err != nil {
		t.Fatalf("InstallUnits: %v", err)
	}
	if b, err := os.ReadFile(d.Paths.SystemdUnit(dropIn.Name)); err != nil || string(b) != string(dropIn.Content) {
		t.Errorf("%s = %q, %v", dropIn.Name, b, err)
	}
	if fi, err := os.Stat(d.Paths.SystemdUnit("cron.service.d")); err != nil || fi.Mode().Perm() != 0o755 {
		t.Errorf("the drop-in's directory: %v, %v; want mode 0755", fi, err)
	}
	if got := commands(run); len(got) != 2 {
		t.Errorf("ran %q, want the verify and the reload", got)
	}
}

// A site's program that takes MySQL's or Valkey's port while the
// server is down gets the passwords sent to it. Every service a site's code
// can run in denies both ports, whatever the protocol.
func TestSitePortsAreDenied(t *testing.T) {
	units, err := ZimamUnits("8.4")
	if err != nil {
		t.Fatal(err)
	}
	guarded := map[string]bool{}
	for _, u := range units {
		dir, isDropIn := strings.CutSuffix(u.Name, ".service.d/50-zimam.conf")
		if !isDropIn {
			continue
		}
		guarded[dir] = true
		for _, line := range []string{"[Service]", "SocketBindDeny=3306", "SocketBindDeny=6379"} {
			if !strings.Contains(string(u.Content), "\n"+line+"\n") {
				t.Errorf("%s lacks %s:\n%s", u.Name, line, u.Content)
			}
		}
	}
	want := []string{"zimam-", "cron", "user@"}
	for _, r := range contract.PHPAllowlist {
		want = append(want, "php"+string(r.Version)+"-fpm")
	}
	for _, name := range want {
		if !guarded[name] {
			t.Errorf("%s has no drop-in that denies the ports", name)
		}
	}
}

func TestInstallUnitsVerifyFailureRestores(t *testing.T) {
	d, run := newDeps(t)
	old := "[Service]\nType=oneshot\nExecStart=/usr/local/sbin/zimam-agent maintenance\n"
	if err := os.WriteFile(d.Paths.SystemdUnit("zimam-maintenance.service"), []byte(old), 0o644); err != nil {
		t.Fatal(err)
	}
	bad := verify(d.Paths, "zimam-maintenance.service", "zimam-maintenance.timer")
	bad.Result = sysexec.Result{ExitCode: 1, Stderr: []byte("zimam-maintenance.timer: Timer unit lacks value setting. Refusing.\n")}
	run.Add(bad)
	run.Add(verify(d.Paths, "zimam-maintenance.service", "zimam-maintenance.timer")) // the retest
	err := InstallUnits(context.Background(), d, maintenance)
	var failed *configtx.TestFailed
	if !errors.As(err, &failed) || !strings.Contains(err.Error(), "Timer unit lacks value setting") {
		t.Fatalf("InstallUnits = %v, want a test failure with the verify output", err)
	}
	if b, _ := os.ReadFile(d.Paths.SystemdUnit("zimam-maintenance.service")); string(b) != old {
		t.Errorf("the service = %q, want the previous one back", b)
	}
	if _, err := os.Lstat(d.Paths.SystemdUnit("zimam-maintenance.timer")); !errors.Is(err, fs.ErrNotExist) {
		t.Errorf("the new timer is still there (Lstat: %v)", err)
	}
	for _, c := range commands(run) {
		if strings.HasPrefix(c, "/usr/bin/systemctl") {
			t.Errorf("ran %q after a failed verify", c)
		}
	}
}

func TestInstallUnitsRefusesBadNames(t *testing.T) {
	for _, name := range []string{"../zimam-x.service", "zimam-x.conf", "sshd.service", "zimam-x.service\n", "",
		"sshd.service.d/50-zimam.conf", "cron.service.d/../../x.conf", "php8.4-fpm.service.d/99-other.conf"} {
		d, run := newDeps(t)
		err := InstallUnits(context.Background(), d, []Unit{{Name: name, Content: []byte("[Service]\n")}})
		if err == nil {
			t.Errorf("InstallUnits accepted %q", name)
		}
		if got := commands(run); len(got) != 0 {
			t.Errorf("%q: ran %q", name, got)
		}
	}
}

func TestZimamUnits(t *testing.T) {
	units, err := ZimamUnits("8.4")
	if err != nil {
		t.Fatal(err)
	}
	var got []string
	for _, u := range units {
		got = append(got, u.Name)
		if u.Enable != (u.Name == "zimam-panel-queue.service" || strings.HasSuffix(u.Name, ".timer")) {
			t.Errorf("%s: Enable = %v", u.Name, u.Enable)
		}
		if len(u.Content) == 0 {
			t.Errorf("%s is empty", u.Name)
		}
	}
	want := []string{"zimam-panel-queue.service", "zimam-panel-scheduler.service", "zimam-panel-scheduler.timer", "zimam-maintenance.service", "zimam-maintenance.timer", "zimam-agent.service",
		"zimam-.service.d/50-zimam.conf", "cron.service.d/50-zimam.conf", "user@.service.d/50-zimam.conf", "php8.2-fpm.service.d/50-zimam.conf",
		"php8.3-fpm.service.d/50-zimam.conf", "php8.4-fpm.service.d/50-zimam.conf", "php8.5-fpm.service.d/50-zimam.conf"}
	if !slices.Equal(got, want) {
		t.Errorf("units %q, want %q", got, want)
	}
	if !strings.Contains(string(units[0].Content), "ExecStart=/usr/bin/php8.4 artisan queue:work") {
		t.Errorf("the queue runs another PHP:\n%s", units[0].Content)
	}
	if _, err := ZimamUnits("8.1"); err == nil {
		t.Error("ZimamUnits accepted PHP 8.1")
	}
}

// A oneshot that hangs stays "activating", and its timer skips every later
// run, so maintenance or the scheduler would stop without a sign (M1
// review, M9). RuntimeMaxSec= doesn't apply to oneshots; TimeoutStartSec=
// does.
func TestOneshotUnitsHaveATimeLimit(t *testing.T) {
	units, err := ZimamUnits("8.5")
	if err != nil {
		t.Fatal(err)
	}
	for _, u := range units {
		content := string(u.Content)
		if strings.Contains(content, "Type=oneshot") && !strings.Contains(content, "\nTimeoutStartSec=") {
			t.Errorf("%s is a oneshot without TimeoutStartSec=:\n%s", u.Name, content)
		}
	}
}

// The agent's own unit carries R07-D13's limits, and bootstrap writes it as
// install.sh does, byte for byte, so an upgrade's repair brings the limits
// to servers installed before them and neither undoes the other.
func TestAgentUnitHasLimits(t *testing.T) {
	units, err := ZimamUnits("8.4")
	if err != nil {
		t.Fatal(err)
	}
	i := slices.IndexFunc(units, func(u Unit) bool { return u.Name == "zimam-agent.service" })
	if i < 0 {
		t.Fatal("ZimamUnits has no zimam-agent.service")
	}
	if units[i].Enable {
		t.Error("zimam-agent.service is enabled; its socket starts it")
	}
	for _, line := range []string{"TasksMax=512", "LimitNOFILE=4096", "OOMScoreAdjust=-500", "MemoryMax=1G", "KillMode=process"} {
		if !strings.Contains(string(units[i].Content), "\n"+line+"\n") {
			t.Errorf("zimam-agent.service lacks %s", line)
		}
	}
	fixture, err := os.ReadFile("../../../installer/tests/fixtures/zimam-agent.service")
	if err != nil {
		t.Fatal(err)
	}
	if string(units[i].Content) != string(fixture) {
		t.Errorf("zimam-agent.service differs from install.sh's:\n%s\nwant\n%s", units[i].Content, fixture)
	}
}

// R07-D17: the panel's queue worker and scheduler run in R04-D2's sandbox
// with /home/zimam bound; maintenance, which runs the helper as other users
// and deletes root's logs, gets only the directives that don't get in its
// way. Job units keep full privileges (they run apt and useradd).
func TestPanelAndMaintenanceUnitsSandboxed(t *testing.T) {
	units, err := ZimamUnits("8.4")
	if err != nil {
		t.Fatal(err)
	}
	content := map[string]string{}
	for _, u := range units {
		content[u.Name] = string(u.Content)
	}
	panelSet := []string{"NoNewPrivileges=yes", "PrivateTmp=yes", "ProtectSystem=strict", "ProtectHome=tmpfs",
		"BindPaths=/home/zimam", "ReadWritePaths=/home/zimam", "RestrictSUIDSGID=yes", "ProtectKernelTunables=yes",
		"ProtectControlGroups=yes", "LockPersonality=yes", "UMask=0027"}
	for _, name := range []string{"zimam-panel-queue.service", "zimam-panel-scheduler.service"} {
		for _, line := range panelSet {
			if !strings.Contains(content[name], "\n"+line+"\n") {
				t.Errorf("%s lacks %s:\n%s", name, line, content[name])
			}
		}
	}
	m := content["zimam-maintenance.service"]
	for _, line := range []string{"PrivateTmp=yes", "ProtectKernelTunables=yes", "ProtectControlGroups=yes", "LockPersonality=yes", "OOMPolicy=continue", "KillMode=process"} {
		if !strings.Contains(m, "\n"+line+"\n") {
			t.Errorf("maintenance lacks %s:\n%s", line, m)
		}
	}
	for _, line := range []string{"ProtectSystem=", "ProtectHome=", "NoNewPrivileges="} {
		if strings.Contains(m, line) {
			t.Errorf("maintenance has %s, which would stop it:\n%s", line, m)
		}
	}
}
