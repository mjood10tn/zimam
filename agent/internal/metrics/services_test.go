package metrics

import (
	"context"
	"os"
	"path/filepath"
	"reflect"
	"slices"
	"strings"
	"testing"
	"time"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/paths"
	"github.com/mjood10tn/zimam/agent/internal/services"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
)

func testDeps(t *testing.T, run sysexec.Runner) sysexec.Deps {
	t.Helper()
	return sysexec.Deps{Paths: paths.Paths{Root: t.TempDir()}, Run: run, Logf: t.Logf, Now: time.Now}
}

func touch(t *testing.T, path string) {
	t.Helper()
	if err := os.MkdirAll(filepath.Dir(path), 0o755); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(path, nil, 0o644); err != nil {
		t.Fatal(err)
	}
}

// show is what systemctl show prints for units, one block each, in the
// order asked, with a blank line between blocks.
func show(blocks ...[3]string) []byte {
	var b strings.Builder
	for i, u := range blocks {
		if i > 0 {
			b.WriteString("\n")
		}
		b.WriteString("Id=" + u[0] + "\nActiveState=" + u[1] + "\nUnitFileState=" + u[2] + "\n")
	}
	return []byte(b.String())
}

func showArgs(units ...string) []string {
	return append([]string{"show", "-p", "Id,ActiveState,UnitFileState", "--"}, units...)
}

// alwaysUnits are the units monitored on every server, after nginx and the
// FPM services, then both SSH units, of which one is kept.
var alwaysUnits = []string{"zimam-agent.socket", "zimam-panel-queue.service", "zimam-panel-scheduler.timer", "zimam-maintenance.timer", "certbot.timer", "ssh.socket", "ssh.service"}

// fixedBlocks answer alwaysUnits with ssh.socket enabled.
func fixedBlocks() [][3]string {
	return [][3]string{
		{"zimam-agent.socket", "active", "enabled"},
		{"zimam-panel-queue.service", "active", "enabled"},
		{"zimam-panel-scheduler.timer", "active", "enabled"},
		{"zimam-maintenance.timer", "active", "enabled"},
		{"certbot.timer", "active", "enabled"},
		{"ssh.socket", "active", "enabled"},
		{"ssh.service", "active", "disabled"},
	}
}

// php<v>-fpm is monitored for each version with pools: 8.3 has a site's
// pool and 8.5 the panel's, while 8.4 is installed with no pool, so its FPM
// is stopped on purpose and must not show as a failing service.
func TestServicesIncludePoolVersionsOnly(t *testing.T) {
	units := append([]string{"nginx.service", "php8.3-fpm.service", "php8.5-fpm.service"}, alwaysUnits...)
	blocks := append([][3]string{{"nginx.service", "active", "enabled"}, {"php8.3-fpm.service", "active", "enabled"}, {"php8.5-fpm.service", "failed", "enabled"}}, fixedBlocks()...)
	run := sysexec.NewFakeRunner(sysexec.Script{Path: "/usr/bin/systemctl", Args: showArgs(units...), Result: sysexec.Result{Stdout: show(blocks...)}})
	d := testDeps(t, run)
	touch(t, d.Paths.PHPPool("8.3", "shop"))
	touch(t, d.Paths.PHPGlobalConf("8.4"))
	touch(t, d.Paths.PHPFPMBinary("8.4"))
	touch(t, d.Paths.PanelPool("8.5"))

	got, err := Services(context.Background(), d)
	if err != nil {
		t.Fatal(err)
	}
	want := []contract.ServiceState{
		{Unit: "nginx.service", ActiveState: "active", UnitFileState: "enabled"},
		{Unit: "php8.3-fpm.service", ActiveState: "active", UnitFileState: "enabled"},
		{Unit: "php8.5-fpm.service", ActiveState: "failed", UnitFileState: "enabled"},
		{Unit: "zimam-agent.socket", ActiveState: "active", UnitFileState: "enabled"},
		{Unit: "zimam-panel-queue.service", ActiveState: "active", UnitFileState: "enabled"},
		{Unit: "zimam-panel-scheduler.timer", ActiveState: "active", UnitFileState: "enabled"},
		{Unit: "zimam-maintenance.timer", ActiveState: "active", UnitFileState: "enabled"},
		{Unit: "certbot.timer", ActiveState: "active", UnitFileState: "enabled"},
		{Unit: "ssh.socket", ActiveState: "active", UnitFileState: "enabled"},
	}
	if !reflect.DeepEqual(got, want) {
		t.Errorf("Services =\n%+v\nwant\n%+v", got, want)
	}
	if calls := run.Calls(); len(calls) != 1 {
		t.Errorf("ran %d commands, want one systemctl show", len(calls))
	}
}

// Ubuntu 26.04 starts sshd from ssh.socket; a server where the admin went
// back to ssh.service has that one enabled instead. Whichever is enabled is
// monitored; with neither, no SSH unit is.
func TestSSHSocketOrService(t *testing.T) {
	for _, tc := range []struct {
		name            string
		socket, service string // UnitFileState
		want            string // "" for none
	}{
		{"socket", "enabled", "disabled", "ssh.socket"},
		{"service", "disabled", "enabled", "ssh.service"},
		{"both enabled", "enabled", "enabled", "ssh.socket"},
		{"service enabled at runtime", "disabled", "enabled-runtime", "ssh.service"},
		{"neither", "disabled", "disabled", ""},
		{"not installed", "", "", ""},
	} {
		t.Run(tc.name, func(t *testing.T) {
			blocks := append([][3]string{{"nginx.service", "active", "enabled"}}, fixedBlocks()...)
			blocks[len(blocks)-2][2] = tc.socket
			blocks[len(blocks)-1][2] = tc.service
			units := append([]string{"nginx.service"}, alwaysUnits...)
			run := sysexec.NewFakeRunner(sysexec.Script{Path: "/usr/bin/systemctl", Args: showArgs(units...), Result: sysexec.Result{Stdout: show(blocks...)}})
			got, err := Services(context.Background(), testDeps(t, run))
			if err != nil {
				t.Fatal(err)
			}
			var ssh []string
			for _, s := range got {
				if strings.HasPrefix(s.Unit, "ssh.") {
					ssh = append(ssh, s.Unit)
				}
			}
			want := []string{tc.want}
			if tc.want == "" {
				want = nil
			}
			if !slices.Equal(ssh, want) {
				t.Errorf("SSH units = %v, want %v", ssh, want)
			}
		})
	}
}

// systemctl show answers with properties in its own order, and a unit that
// isn't installed with an empty UnitFileState; either is read as given. An
// answer that doesn't match the units asked for fails, rather than pinning
// one unit's state on another.
func TestServicesParsing(t *testing.T) {
	units := append([]string{"nginx.service"}, alwaysUnits...)
	var b strings.Builder
	b.WriteString("ActiveState=inactive\nUnitFileState=\nId=nginx.service\n")
	for _, u := range fixedBlocks() {
		b.WriteString("\nId=" + u[0] + "\nActiveState=" + u[1] + "\nUnitFileState=" + u[2] + "\n")
	}
	run := sysexec.NewFakeRunner(sysexec.Script{Path: "/usr/bin/systemctl", Args: showArgs(units...), Result: sysexec.Result{Stdout: []byte(b.String())}})
	got, err := Services(context.Background(), testDeps(t, run))
	if err != nil {
		t.Fatal(err)
	}
	if got[0] != (contract.ServiceState{Unit: "nginx.service", ActiveState: "inactive", UnitFileState: ""}) {
		t.Errorf("nginx = %+v", got[0])
	}

	for name, out := range map[string][]byte{
		"a block missing": show(fixedBlocks()...),
		"wrong unit":      show(append([][3]string{{"apache2.service", "active", "enabled"}}, fixedBlocks()...)...),
		"no ActiveState":  []byte("Id=nginx.service\nUnitFileState=enabled\n"),
	} {
		run := sysexec.NewFakeRunner(sysexec.Script{Path: "/usr/bin/systemctl", Args: showArgs(units...), Result: sysexec.Result{Stdout: out}})
		if _, err := Services(context.Background(), testDeps(t, run)); err == nil {
			t.Errorf("%s: Services accepted it", name)
		}
	}
	failing := sysexec.NewFakeRunner(sysexec.Script{Path: "/usr/bin/systemctl", Args: showArgs(units...), Result: sysexec.Result{ExitCode: 1}})
	if _, err := Services(context.Background(), testDeps(t, failing)); err == nil {
		t.Error("Services ignored a failed systemctl")
	}
}

// MySQL is monitored once mysql.install has recorded it, and not before: a
// server that never installed it has no mysql unit to report.
func TestServicesIncludeMySQLOnceInstalled(t *testing.T) {
	for name, installed := range map[string]bool{"installed": true, "not installed": false} {
		t.Run(name, func(t *testing.T) {
			units := []string{"nginx.service"}
			blocks := [][3]string{{"nginx.service", "active", "enabled"}}
			if installed {
				units = append(units, "mysql.service")
				blocks = append(blocks, [3]string{"mysql.service", "failed", "enabled"})
			}
			units = append(units, alwaysUnits...)
			blocks = append(blocks, fixedBlocks()...)
			run := sysexec.NewFakeRunner(sysexec.Script{Path: "/usr/bin/systemctl", Args: showArgs(units...), Result: sysexec.Result{Stdout: show(blocks...)}})
			d := testDeps(t, run)
			if installed {
				if err := services.Update(d.Paths, func(s *services.State) { s.MySQL = services.Entry{Installed: true, Version: "8.4.13"} }); err != nil {
					t.Fatal(err)
				}
			}
			got, err := Services(context.Background(), d)
			if err != nil {
				t.Fatal(err)
			}
			var mysql []contract.ServiceState
			for _, s := range got {
				if s.Unit == "mysql.service" {
					mysql = append(mysql, s)
				}
			}
			var want []contract.ServiceState
			if installed {
				want = []contract.ServiceState{{Unit: "mysql.service", ActiveState: "failed", UnitFileState: "enabled"}}
			}
			if !reflect.DeepEqual(mysql, want) {
				t.Errorf("mysql units = %+v, want %+v", mysql, want)
			}
			if got[0].Unit != "nginx.service" || len(got) != len(units)-1 {
				t.Errorf("Services = %+v", got)
			}
		})
	}
}

// A services.json that can't be read is an error, not a silent gap in the
// monitored units.
func TestServicesRefusesACorruptServicesFile(t *testing.T) {
	d := testDeps(t, sysexec.NewFakeRunner())
	if err := os.MkdirAll(d.Paths.StateDir(), 0o755); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(d.Paths.ServicesState(), []byte(`{"mysql":`), 0o600); err != nil {
		t.Fatal(err)
	}
	if _, err := Services(context.Background(), d); err == nil {
		t.Error("Services ignored a corrupt services.json")
	}
}

// Valkey is monitored once valkey.install has recorded it, after MySQL and
// not before: a server without it has no valkey-server unit to report.
func TestServicesIncludeValkeyOnceInstalled(t *testing.T) {
	for name, installed := range map[string]bool{"installed": true, "not installed": false} {
		t.Run(name, func(t *testing.T) {
			units := []string{"nginx.service"}
			blocks := [][3]string{{"nginx.service", "active", "enabled"}}
			if installed {
				units = append(units, "mysql.service", "valkey-server.service")
				blocks = append(blocks, [3]string{"mysql.service", "active", "enabled"}, [3]string{"valkey-server.service", "failed", "enabled"})
			}
			units = append(units, alwaysUnits...)
			blocks = append(blocks, fixedBlocks()...)
			run := sysexec.NewFakeRunner(sysexec.Script{Path: "/usr/bin/systemctl", Args: showArgs(units...), Result: sysexec.Result{Stdout: show(blocks...)}})
			d := testDeps(t, run)
			if installed {
				if err := services.Update(d.Paths, func(s *services.State) {
					s.MySQL = services.Entry{Installed: true, Version: "8.4.13"}
					s.Valkey = services.Entry{Installed: true, Version: "9.0.4"}
				}); err != nil {
					t.Fatal(err)
				}
			}
			got, err := Services(context.Background(), d)
			if err != nil {
				t.Fatal(err)
			}
			var valkey []contract.ServiceState
			for _, s := range got {
				if s.Unit == "valkey-server.service" {
					valkey = append(valkey, s)
				}
			}
			var want []contract.ServiceState
			if installed {
				want = []contract.ServiceState{{Unit: "valkey-server.service", ActiveState: "failed", UnitFileState: "enabled"}}
			}
			if !reflect.DeepEqual(valkey, want) {
				t.Errorf("valkey units = %+v, want %+v", valkey, want)
			}
		})
	}
}

func TestMemTotal(t *testing.T) {
	d := testDeps(t, sysexec.NewFakeRunner())
	if _, err := MemTotal(d.Paths); err == nil {
		t.Error("MemTotal read a /proc/meminfo that doesn't exist")
	}
	touch(t, d.Paths.ProcMeminfo())
	if err := os.WriteFile(d.Paths.ProcMeminfo(), []byte("MemTotal: 1024 kB\nMemAvailable: 1 kB\nSwapTotal: 0 kB\nSwapFree: 0 kB\n"), 0o644); err != nil {
		t.Fatal(err)
	}
	if got, err := MemTotal(d.Paths); err != nil || got != 1<<20 {
		t.Errorf("MemTotal = %d, %v; want 1048576", got, err)
	}
	if err := os.WriteFile(d.Paths.ProcMeminfo(), []byte("MemTotal: lots\n"), 0o644); err != nil {
		t.Fatal(err)
	}
	if _, err := MemTotal(d.Paths); err == nil {
		t.Error("MemTotal accepted a size it can't read")
	}
}

func TestServicesIncludeFail2banOnceInstalled(t *testing.T) {
	units := append([]string{"nginx.service", "fail2ban.service"}, alwaysUnits...)
	blocks := append([][3]string{{"nginx.service", "active", "enabled"}, {"fail2ban.service", "active", "enabled"}}, fixedBlocks()...)
	run := sysexec.NewFakeRunner(sysexec.Script{Path: "/usr/bin/systemctl", Args: showArgs(units...), Result: sysexec.Result{Stdout: show(blocks...)}})
	d := testDeps(t, run)
	if err := os.MkdirAll(filepath.Dir(d.Paths.Fail2banClient()), 0o755); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(d.Paths.Fail2banClient(), nil, 0o755); err != nil {
		t.Fatal(err)
	}
	got, err := Services(context.Background(), d)
	if err != nil {
		t.Fatal(err)
	}
	if got[1].Unit != "fail2ban.service" || got[1].ActiveState != "active" {
		t.Errorf("Services = %+v", got)
	}
}
