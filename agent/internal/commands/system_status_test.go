package commands_test

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net"
	"os"
	"path/filepath"
	"reflect"
	"strconv"
	"strings"
	"testing"
	"time"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/audit"
	"github.com/mjood10tn/zimam/agent/internal/commands"
	"github.com/mjood10tn/zimam/agent/internal/config"
	"github.com/mjood10tn/zimam/agent/internal/paths"
	"github.com/mjood10tn/zimam/agent/internal/release"
	"github.com/mjood10tn/zimam/agent/internal/server"
	"github.com/mjood10tn/zimam/agent/internal/services"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
)

var statusNow = time.Date(2026, 11, 1, 10, 0, 0, 0, time.UTC)

// statusDeps is a server's files under a temporary root: agent.json says the
// default PHP is 8.4 and the panel runs on 8.5. Nothing else exists yet.
func statusDeps(t *testing.T, run sysexec.Runner) sysexec.Deps {
	t.Helper()
	p := paths.Paths{Root: t.TempDir()}
	if err := config.Save(p, config.New("panel.example.com", "8.4", "8.5")); err != nil {
		t.Fatal(err)
	}
	return sysexec.Deps{Paths: p, Run: run, Logf: t.Logf, Now: func() time.Time { return statusNow }}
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

func copyFixture(t *testing.T, name, to string) {
	t.Helper()
	b, err := os.ReadFile(filepath.Join("testdata", name))
	if err != nil {
		t.Fatal(err)
	}
	if err := os.MkdirAll(filepath.Dir(to), 0o755); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(to, b, 0o600); err != nil {
		t.Fatal(err)
	}
}

// nginxV answers nginx -v as Ubuntu 26.04's Nginx does: on stderr.
func nginxV(t *testing.T) sysexec.Script {
	t.Helper()
	b, err := os.ReadFile("testdata/nginx-v.txt")
	if err != nil {
		t.Fatal(err)
	}
	return sysexec.Script{Path: "/usr/sbin/nginx", Args: []string{"-v"}, Result: sysexec.Result{Stderr: b}}
}

// fpmActive answers systemctl is-active for a version's FPM service: exit
// 0 when it runs, 3 when it doesn't.
func fpmActive(v string, active bool) sysexec.Script {
	s := sysexec.Script{Path: "/usr/bin/systemctl", Args: []string{"is-active", "--quiet", "php" + v + "-fpm"}}
	if !active {
		s.Result.ExitCode = 3
	}
	return s
}

func getStatus(t *testing.T, d sysexec.Deps) contract.SystemStatusResult {
	t.Helper()
	return callStatus(t, statusHandler(t, d))
}

func statusHandler(t *testing.T, d sysexec.Deps) commands.Handler {
	t.Helper()
	h := commands.New(d, nil)["system.status"]
	if h == nil {
		t.Fatal("New has no system.status handler")
	}
	return h
}

func callStatus(t *testing.T, h commands.Handler) contract.SystemStatusResult {
	t.Helper()
	res, err := h(context.Background(), &contract.SystemStatusParams{})
	if err != nil {
		t.Fatalf("system.status: %v", err)
	}
	st, ok := res.(contract.SystemStatusResult)
	if !ok {
		t.Fatalf("system.status answered %T, want contract.SystemStatusResult", res)
	}
	return st
}

// available is the allowlist as system.status reports it on statusNow,
// when every version is still supported.
var available = []contract.AvailablePHP{
	{Version: "8.2", SecurityEnd: "2026-12-31", Supported: true},
	{Version: "8.3", SecurityEnd: "2027-12-31", Supported: true},
	{Version: "8.4", SecurityEnd: "2028-12-31", Supported: true},
	{Version: "8.5", SecurityEnd: "2029-12-31", Supported: true},
}

func TestStatusAllFields(t *testing.T) {
	run := sysexec.NewFakeRunner(nginxV(t), fpmActive("8.4", true), fpmActive("8.5", false))
	d := statusDeps(t, run)
	touch(t, d.Paths.PHPFPMBinary("8.4"))
	touch(t, d.Paths.PHPFPMBinary("8.5"))
	touch(t, d.Paths.RebootRequired())
	copyFixture(t, "updates.json", d.Paths.UpdatesCache())
	checked := time.Date(2026, 11, 1, 9, 0, 0, 0, time.UTC)
	want := contract.SystemStatusResult{
		AgentVersion: release.Version,
		Protocols:    []int{1},
		NginxVersion: "1.28.3",
		PHP: contract.PHPStatus{
			Installed: []contract.InstalledPHP{{Version: "8.4", FPMActive: true}, {Version: "8.5", FPMActive: false}},
			Default:   "8.4",
			Panel:     "8.5",
			Available: available,
		},
		RebootRequired: true,
		Updates:        contract.UpdateCounts{Total: new(5), Security: new(2), CheckedAt: &checked},
		PanelDomain:    "panel.example.com",
		ACMEDirectory:  config.DefaultACMEDirectory,
		Services:       contract.ServicesStatus{MySQL: &contract.ServiceStatus{}, Valkey: &contract.ServiceStatus{}},
		Timezone:       "UTC",
	}
	if got := getStatus(t, d); !reflect.DeepEqual(got, want) {
		t.Errorf("system.status =\n%+v\nwant\n%+v", got, want)
	}
}

// A version is in use while it has a Zimam pool, a site's or the panel's:
// what php.uninstall refuses on.
func TestStatusPHPInUse(t *testing.T) {
	run := sysexec.NewFakeRunner(nginxV(t), fpmActive("8.3", false), fpmActive("8.4", true), fpmActive("8.5", true))
	d := statusDeps(t, run)
	for _, v := range []contract.PHPVersion{"8.3", "8.4", "8.5"} {
		touch(t, d.Paths.PHPFPMBinary(v))
	}
	touch(t, d.Paths.PHPGlobalConf("8.3")) // not a pool
	touch(t, d.Paths.PHPPool("8.4", "shop"))
	touch(t, d.Paths.PanelPool("8.5"))
	want := []contract.InstalledPHP{
		{Version: "8.3", FPMActive: false, InUse: false},
		{Version: "8.4", FPMActive: true, InUse: true},
		{Version: "8.5", FPMActive: true, InUse: true},
	}
	if got := getStatus(t, d).PHP.Installed; !reflect.DeepEqual(got, want) {
		t.Errorf("installed = %+v, want %+v", got, want)
	}
}

// Before maintenance first counts the updates there is no updates.json, and
// the counts are null. Slices are empty, never null: the schema says array.
func TestStatusBeforeFirstUpdateCheck(t *testing.T) {
	for name, setup := range map[string]func(d sysexec.Deps){
		"no updates.json": func(sysexec.Deps) {},
		"corrupt updates.json": func(d sysexec.Deps) {
			if err := os.MkdirAll(d.Paths.StateDir(), 0o755); err != nil {
				t.Fatal(err)
			}
			if err := os.WriteFile(d.Paths.UpdatesCache(), []byte(`{"total":`), 0o600); err != nil {
				t.Fatal(err)
			}
		},
	} {
		d := statusDeps(t, sysexec.NewFakeRunner(nginxV(t)))
		setup(d)
		st := getStatus(t, d)
		if st.Updates.Total != nil || st.Updates.Security != nil || st.Updates.CheckedAt != nil {
			t.Errorf("%s: updates = %+v, want all null", name, st.Updates)
		}
		b, err := json.Marshal(st)
		if err != nil {
			t.Fatal(err)
		}
		for _, want := range []string{
			`"updates":{"total":null,"security":null,"checked_at":null}`,
			`"installed":[]`,
			`"protocols":[1]`,
		} {
			if !strings.Contains(string(b), want) {
				t.Errorf("%s: the result lacks %s:\n%s", name, want, b)
			}
		}
	}
}

func TestStatusRebootRequired(t *testing.T) {
	d := statusDeps(t, sysexec.NewFakeRunner(nginxV(t)))
	if getStatus(t, d).RebootRequired {
		t.Error("reboot_required is true without /run/reboot-required")
	}
	touch(t, d.Paths.RebootRequired())
	if !getStatus(t, d).RebootRequired {
		t.Error("reboot_required is false with /run/reboot-required")
	}
}

// A version is supported through its last day of security support (§8.1).
func TestStatusPHPSupportedFlag(t *testing.T) {
	for _, tc := range []struct {
		now     time.Time
		support bool // 8.2's, which ends on 2026-12-31
	}{
		{time.Date(2026, 12, 31, 23, 59, 59, 0, time.UTC), true},
		{time.Date(2027, 1, 1, 0, 0, 0, 0, time.UTC), false},
	} {
		d := statusDeps(t, sysexec.NewFakeRunner(nginxV(t)))
		d.Now = func() time.Time { return tc.now }
		got := getStatus(t, d).PHP.Available
		want := append([]contract.AvailablePHP(nil), available...)
		want[0].Supported = tc.support
		if !reflect.DeepEqual(got, want) {
			t.Errorf("on %v: available = %+v, want %+v", tc.now, got, want)
		}
	}
}

// serve runs for weeks, while php.default and logs.policy jobs change
// agent.json, so system.status reads it on every call.
func TestStatusReadsConfigEachCall(t *testing.T) {
	d := statusDeps(t, sysexec.NewFakeRunner(nginxV(t)))
	h := statusHandler(t, d) // one handler, as serve installs it once
	if got := callStatus(t, h).PHP.Default; got != "8.4" {
		t.Fatalf("default PHP = %s, want 8.4", got)
	}
	cfg, err := config.Load(d.Paths)
	if err != nil {
		t.Fatal(err)
	}
	cfg.DefaultPHP = "8.3"
	if err := config.Save(d.Paths, cfg); err != nil {
		t.Fatal(err)
	}
	if got := callStatus(t, h).PHP.Default; got != "8.3" {
		t.Errorf("after agent.json changed, default PHP = %s, want 8.3", got)
	}
}

// systemctl answering "inactive" is a normal answer; systemctl failing to
// run at all, or the request's deadline passing, fails the call.
func TestStatusFPMCheckFails(t *testing.T) {
	broken := fpmActive("8.4", true)
	broken.Err = errors.New("fork/exec /usr/bin/systemctl: no such file or directory")
	d := statusDeps(t, sysexec.NewFakeRunner(nginxV(t), broken))
	touch(t, d.Paths.PHPFPMBinary("8.4"))
	if _, err := statusHandler(t, d)(context.Background(), &contract.SystemStatusParams{}); err == nil || !strings.Contains(err.Error(), "no such file") {
		t.Errorf("system.status = %v, want systemctl's error", err)
	}
}

// One tool that fails doesn't blank the dashboard: the Nginx version is
// reported as unknown and the rest still answers.
func TestStatusNginxVersionUnknown(t *testing.T) {
	failing := sysexec.Script{Path: "/usr/sbin/nginx", Args: []string{"-v"}, Result: sysexec.Result{ExitCode: 1}}
	d := statusDeps(t, sysexec.NewFakeRunner(failing))
	st := getStatus(t, d)
	if st.NginxVersion != "" {
		t.Errorf("nginx_version = %q, want empty when nginx -v fails", st.NginxVersion)
	}
	if st.PanelDomain != "panel.example.com" {
		t.Errorf("panel_domain = %q, want the rest of the status", st.PanelDomain)
	}
}

// system.status is a routine read: answering it writes nothing to the audit
// log (§5.8). A rejected system.status, as the control, is audited.
func TestStatusNotAudited(t *testing.T) {
	d := statusDeps(t, sysexec.NewFakeRunner(nginxV(t)))
	for _, dir := range []string{d.Paths.LogDir(), d.Paths.LocksDir()} {
		if err := os.MkdirAll(dir, 0o700); err != nil {
			t.Fatal(err)
		}
	}
	sock := filepath.Join(t.TempDir(), "agent.sock")
	ln, err := net.Listen("unix", sock)
	if err != nil {
		t.Fatal(err)
	}
	s := &server.Server{
		Listener:       ln,
		Allowed:        func(uint32) bool { return true },
		Audit:          audit.Writer{Paths: d.Paths},
		Handlers:       commands.New(d, nil),
		RequestTimeout: 5 * time.Second,
		DirectTimeout:  5 * time.Second,
	}
	ctx, cancel := context.WithCancel(context.Background())
	done := make(chan error, 1)
	go func() { done <- s.Serve(ctx) }()
	defer func() {
		cancel()
		if err := <-done; err != nil {
			t.Errorf("Serve: %v", err)
		}
	}()
	request := func(params string) string {
		return `{"v":1,"id":"01JBX7Q2M5YQ8T3N6V0R4K9W1E","command":"system.status","actor":"user:1","params":` + params + "}\n"
	}

	reply := exchange(t, sock, request("{}"))
	if !strings.HasPrefix(reply, `{"type":"result","ok":true,`) {
		t.Fatalf("system.status answered %s", reply)
	}
	if b, err := os.ReadFile(d.Paths.AuditLog()); err == nil && len(b) > 0 {
		t.Errorf("answering system.status wrote to the audit log:\n%s", b)
	}

	reply = exchange(t, sock, request(`{"extra":1}`))
	if !strings.Contains(reply, `"code":"validation_failed"`) {
		t.Fatalf("system.status with an unknown field answered %s", reply)
	}
	b, err := os.ReadFile(d.Paths.AuditLog())
	if err != nil {
		t.Fatalf("the rejected request wasn't audited: %v", err)
	}
	if lines := strings.Split(strings.TrimSpace(string(b)), "\n"); len(lines) != 1 || !strings.Contains(lines[0], `"outcome":"error:validation_failed"`) {
		t.Errorf("audit log =\n%s\nwant one error:validation_failed entry", b)
	}
}

// exchange sends one request line and returns the whole reply.
func exchange(t *testing.T, sock, line string) string {
	t.Helper()
	c, err := net.Dial("unix", sock)
	if err != nil {
		t.Fatal(err)
	}
	defer c.Close()
	if _, err := io.WriteString(c, line); err != nil {
		t.Fatal(err)
	}
	c.(*net.UnixConn).CloseWrite()
	var out bytes.Buffer
	if _, err := io.Copy(&out, c); err != nil {
		t.Fatal(err)
	}
	return out.String()
}

func mysqlActive(active bool) sysexec.Script {
	s := sysexec.Script{Path: "/usr/bin/systemctl", Args: []string{"is-active", "--quiet", "mysql"}}
	if !active {
		s.Result.ExitCode = 3
	}
	return s
}

// A server that never ran mysql.install reports no service installed, and
// asks systemd about none.
func TestStatusWithoutServices(t *testing.T) {
	run := sysexec.NewFakeRunner(nginxV(t), sysexec.Script{Path: "/usr/bin/dpkg-query", Args: []string{"-W", "-f=${db:Status-Status} ${Version}", "nodejs"}, Result: sysexec.Result{ExitCode: 1}})
	st := getStatus(t, statusDeps(t, run))
	if want := (contract.ServicesStatus{MySQL: &contract.ServiceStatus{}, Valkey: &contract.ServiceStatus{}}); !reflect.DeepEqual(st.Services, want) {
		t.Errorf("services = %+v, want none installed", st.Services)
	}
	if n := len(run.Calls()); n != 3 {
		t.Errorf("ran %d commands, want only nginx -v, the nodejs query and apt-config dump", n)
	}
}

func TestStatusReportsMySQL(t *testing.T) {
	for _, active := range []bool{true, false} {
		run := sysexec.NewFakeRunner(nginxV(t), mysqlActive(active))
		d := statusDeps(t, run)
		if err := services.Update(d.Paths, func(s *services.State) { s.MySQL = services.Entry{Installed: true, Version: "8.4.13"} }); err != nil {
			t.Fatal(err)
		}
		want := contract.ServicesStatus{MySQL: &contract.ServiceStatus{Installed: true, Version: "8.4.13", Active: active}, Valkey: &contract.ServiceStatus{}}
		if got := getStatus(t, d).Services; !reflect.DeepEqual(got, want) {
			t.Errorf("active = %v: services = %+v, want %+v", active, got, want)
		}
	}
}

// A services.json that can't be read leaves the services unknown and costs
// the rest of the status nothing.
func TestStatusServicesUnknownWhenTheFileIsCorrupt(t *testing.T) {
	var logs []string
	d := statusDeps(t, sysexec.NewFakeRunner(nginxV(t)))
	d.Logf = func(f string, a ...any) { logs = append(logs, fmt.Sprintf(f, a...)) }
	if err := os.MkdirAll(d.Paths.StateDir(), 0o755); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(d.Paths.ServicesState(), []byte(`{"mysql":`), 0o600); err != nil {
		t.Fatal(err)
	}
	st := getStatus(t, d)
	if st.Services.MySQL != nil || st.Services.Valkey != nil {
		t.Errorf("services = %+v, want both unknown", st.Services)
	}
	if st.AgentVersion == "" || st.NginxVersion == "" {
		t.Errorf("the rest of the status was lost: %+v", st)
	}
	if !strings.Contains(strings.Join(logs, "\n"), "services") {
		t.Errorf("nothing logged about the services file: %q", logs)
	}
	b, err := json.Marshal(st.Services)
	if err != nil || string(b) != `{}` {
		t.Errorf("unknown services encode as %s (%v), want {}", b, err)
	}
}

// A unit that systemctl can't be asked about is unknown; the other service
// is still reported.
func TestStatusServiceUnknownWhenSystemctlFails(t *testing.T) {
	boom := sysexec.Script{Path: "/usr/bin/systemctl", Args: []string{"is-active", "--quiet", "mysql"}}
	boom.Err = errors.New("systemctl: no such file")
	valkey := sysexec.Script{Path: "/usr/bin/systemctl", Args: []string{"is-active", "--quiet", "valkey-server"}}
	d := statusDeps(t, sysexec.NewFakeRunner(nginxV(t), boom, valkey))
	if err := services.Update(d.Paths, func(s *services.State) {
		s.MySQL = services.Entry{Installed: true, Version: "8.4.13"}
		s.Valkey = services.Entry{Installed: true, Version: "9.0.4"}
	}); err != nil {
		t.Fatal(err)
	}
	st := getStatus(t, d)
	if st.Services.MySQL != nil {
		t.Errorf("mysql = %+v, want unknown", st.Services.MySQL)
	}
	if v := st.Services.Valkey; v == nil || !v.Installed || !v.Active || v.Version != "9.0.4" {
		t.Errorf("valkey = %+v, want installed and active", v)
	}
}

func TestStatusReportsValkey(t *testing.T) {
	for _, active := range []bool{true, false} {
		s := sysexec.Script{Path: "/usr/bin/systemctl", Args: []string{"is-active", "--quiet", "valkey-server"}}
		if !active {
			s.Result.ExitCode = 3
		}
		run := sysexec.NewFakeRunner(nginxV(t), s)
		d := statusDeps(t, run)
		if err := services.Update(d.Paths, func(s *services.State) { s.Valkey = services.Entry{Installed: true, Version: "9.0.4"} }); err != nil {
			t.Fatal(err)
		}
		want := contract.ServicesStatus{MySQL: &contract.ServiceStatus{}, Valkey: &contract.ServiceStatus{Installed: true, Version: "9.0.4", Active: active}}
		if got := getStatus(t, d).Services; !reflect.DeepEqual(got, want) {
			t.Errorf("active = %v: services = %+v, want %+v", active, got, want)
		}
	}
}

// Cron runs a site's jobs in the server's zone (ruling R7), read from where
// /etc/localtime points: absolute as Debian makes it, relative as
// timedatectl does. Anything else reads as UTC.
func TestStatusTimezone(t *testing.T) {
	for name, tc := range map[string]struct{ target, want string }{
		"absolute":      {"/usr/share/zoneinfo/Europe/Berlin", "Europe/Berlin"},
		"relative":      {"../usr/share/zoneinfo/Asia/Riyadh", "Asia/Riyadh"},
		"one segment":   {"/usr/share/zoneinfo/UTC", "UTC"},
		"posix prefix":  {"/usr/share/zoneinfo/posix/Europe/Berlin", "Europe/Berlin"},
		"right prefix":  {"/usr/share/zoneinfo/right/Asia/Riyadh", "Asia/Riyadh"},
		"legacy alias":  {"/usr/share/zoneinfo/US/Pacific", "US/Pacific"},
		"not a zone":    {"/etc/timezone-copy", "UTC"},
		"bad character": {"/usr/share/zoneinfo/Europe/Be rlin", "UTC"},
		"traversal":     {"/usr/share/zoneinfo/../../etc/passwd", "UTC"},
	} {
		d := statusDeps(t, sysexec.NewFakeRunner(nginxV(t)))
		if err := os.MkdirAll(filepath.Dir(d.Paths.Localtime()), 0o755); err != nil {
			t.Fatal(err)
		}
		if err := os.Symlink(tc.target, d.Paths.Localtime()); err != nil {
			t.Fatal(err)
		}
		if got := getStatus(t, d).Timezone; got != tc.want {
			t.Errorf("%s: timezone = %q, want %q", name, got, tc.want)
		}
	}
	// A regular file, or none, is UTC.
	d := statusDeps(t, sysexec.NewFakeRunner(nginxV(t)))
	if got := getStatus(t, d).Timezone; got != "UTC" {
		t.Errorf("no /etc/localtime: timezone = %q, want UTC", got)
	}
	d = statusDeps(t, sysexec.NewFakeRunner(nginxV(t)))
	touch(t, d.Paths.Localtime())
	if got := getStatus(t, d).Timezone; got != "UTC" {
		t.Errorf("regular /etc/localtime: timezone = %q, want UTC", got)
	}
}

func TestStatusReportsAutoUpdatesAndScheduledReboot(t *testing.T) {
	dump := sysexec.Script{Path: "/usr/bin/apt-config", Args: []string{"dump"}, Result: sysexec.Result{Stdout: []byte(
		"APT::Periodic::Update-Package-Lists \"1\";\nAPT::Periodic::Unattended-Upgrade \"1\";\nUnattended-Upgrade::Automatic-Reboot \"true\";\nUnattended-Upgrade::Automatic-Reboot-Time \"04:15\";\n")}}
	run := sysexec.NewFakeRunner(nginxV(t), dump)
	d := statusDeps(t, run)
	at := time.Date(2026, 11, 25, 4, 15, 0, 0, time.UTC)
	touch(t, d.Paths.ShutdownScheduled())
	if err := os.WriteFile(d.Paths.ShutdownScheduled(), []byte("USEC="+strconv.FormatInt(at.UnixMicro(), 10)+"\nMODE=reboot\n"), 0o644); err != nil {
		t.Fatal(err)
	}
	got := getStatus(t, d)
	if got.AutoUpdates == nil || *got.AutoUpdates != (contract.AutoUpdates{Enabled: true, AutoReboot: true, RebootTime: "04:15"}) {
		t.Errorf("auto_updates = %+v", got.AutoUpdates)
	}
	if got.RebootScheduled == nil || !got.RebootScheduled.Equal(at) {
		t.Errorf("reboot_scheduled = %v", got.RebootScheduled)
	}
}

// R07-D6: a newer release in the cached channel is reported, with the
// newest patch of the installed minor; without a cache, nothing is.
func TestStatusUpdateAvailable(t *testing.T) {
	d := statusDeps(t, sysexec.NewFakeRunner(nginxV(t)))
	if st := getStatus(t, d); st.UpdateAvailable != nil {
		t.Errorf("before any check: %+v", st.UpdateAvailable)
	}
	if err := os.MkdirAll(d.Paths.StateDir(), 0o755); err != nil {
		t.Fatal(err)
	}
	if err := (release.State{Installed: release.Installed{Version: "0.7.0"}, Floor: "0.7.0"}).Save(d.Paths); err != nil {
		t.Fatal(err)
	}
	cache := `{"attempted_at":"2026-11-01T09:00:00Z","checked_at":"2026-11-01T09:00:00Z","channel":{"channel_version":1,"key_id":"dev","generated":"2026-11-01T00:00:00Z",` +
		`"releases":[{"version":"0.7.0","artifacts":"sha256:00"},{"version":"0.7.2","artifacts":"sha256:01"},{"version":"0.8.0","artifacts":"sha256:02"}],` +
		`"latest":{"0.7":"0.7.2","0.8":"0.8.0"}}}`
	if err := os.WriteFile(d.Paths.ChannelCache(), []byte(cache), 0o600); err != nil {
		t.Fatal(err)
	}
	u := getStatus(t, d).UpdateAvailable
	if u == nil || u.Newest == nil || *u.Newest != "0.8.0" || u.NewestPatch == nil || *u.NewestPatch != "0.7.2" {
		t.Errorf("update_available = %+v", u)
	}
}
