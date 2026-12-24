package fail2ban

import (
	"context"
	"encoding/json"
	"fmt"
	"net/netip"
	"os"
	"path"
	"path/filepath"
	"reflect"
	"slices"
	"strings"
	"testing"
	"time"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/paths"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
)

const systemctl = "/usr/bin/systemctl"

func params(ignore ...string) contract.Fail2banConfigParams {
	return contract.Fail2banConfigParams{Ignore: contract.IPList(append([]string{}, ignore...)), Jails: []contract.Fail2banJail{
		{Name: "sshd", Enabled: true, MaxRetry: 5, FindTime: 600, BanTime: 3600},
		{Name: "zimam-panel", Enabled: true, MaxRetry: 5, FindTime: 600, BanTime: 3600},
		{Name: "zimam-site-auth", Enabled: false, MaxRetry: 10, FindTime: 600, BanTime: 600},
	}}
}

func call(path string, args ...string) sysexec.Script { return sysexec.Script{Path: path, Args: args} }

func out(s sysexec.Script, stdout string) sysexec.Script {
	s.Result.Stdout = []byte(stdout)
	return s
}

func status(jails string) sysexec.Script {
	return out(call(client, "status"), "Status\n|- Number of jail:\t2\n`- Jail list:\t"+jails+"\n")
}

// newEnv is a server with fail2ban installed.
func newEnv(t *testing.T, scripts ...sysexec.Script) (sysexec.Deps, *sysexec.FakeRunner) {
	t.Helper()
	p := paths.Paths{Root: t.TempDir()}
	for _, dir := range []string{p.LocksDir(), filepath.Dir(p.Fail2banJails()), filepath.Dir(p.Fail2banPanelFilter()), filepath.Dir(p.Fail2banClient())} {
		if err := os.MkdirAll(dir, 0o755); err != nil {
			t.Fatal(err)
		}
	}
	if err := os.WriteFile(p.Fail2banClient(), nil, 0o755); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(p.EtcPasswd(), []byte("root:x:0:0:root:/root:/bin/bash\nzimam:x:997:995::/home/zimam:/usr/sbin/nologin\n"), 0o644); err != nil {
		t.Fatal(err)
	}
	run := sysexec.NewFakeRunner(scripts...)
	return sysexec.Deps{Paths: p, Run: run, Logf: t.Logf, Now: time.Now}, run
}

// matched scripts the regex test of both filters: each finds n lines in its
// sample.
func matched(p paths.Paths, n string) []sysexec.Script {
	var out []sysexec.Script
	for _, smp := range samples {
		s := call(regex, smp.line, smp.filter(p))
		s.Result.Stdout = []byte("Lines: 1 lines, 0 ignored, " + n + " matched, 0 missed\n")
		out = append(out, s)
	}
	return out
}

func reload() sysexec.Script { return call(client, "reload", "--restart") }

func add(run *sysexec.FakeRunner, scripts ...any) {
	for _, s := range scripts {
		switch s := s.(type) {
		case sysexec.Script:
			run.Add(s)
		case []sysexec.Script:
			for _, one := range s {
				run.Add(one)
			}
		}
	}
}

func TestConfigureWritesTestsAndReloads(t *testing.T) {
	d, run := newEnv(t)
	add(run, call(systemctl, "enable", "--now", unit), matched(d.Paths, "1"), call(client, "-t"), reload(), status("sshd, zimam-panel"))
	res, err := Configure(context.Background(), d, params("203.0.113.0/24"), nil)
	if err != nil {
		t.Fatal(err)
	}
	if !res.Installed || !res.Running || len(res.Jails) != 2 || res.Jails[1].Name != "zimam-panel" || res.Jails[1].Banned == nil {
		t.Errorf("status = %+v", res)
	}
	b, _ := os.ReadFile(d.Paths.Fail2banJails())
	if !strings.Contains(string(b), "ignoreip = 127.0.0.1/8 ::1 203.0.113.0/24\n") || !strings.Contains(string(b), "[zimam-site-auth]\nenabled = false\n") {
		t.Errorf("zimam.local =\n%s", b)
	}
	// The panel's user, whose journal lines the jail reads, as this server has it.
	if b, _ := os.ReadFile(d.Paths.Fail2banPanelFilter()); !strings.Contains(string(b), " _UID=997\n") {
		t.Errorf("zimam-panel.conf =\n%s", b)
	}
	if _, err := os.Stat(d.Paths.Fail2banSiteFilter()); err != nil {
		t.Errorf("no site filter: %v", err)
	}
	// Nothing after the jail list: the settings are saved whatever the size of
	// a jail's ban list, which only fail2ban.status reads.
	for _, c := range run.Calls() {
		if c.Path == "/usr/bin/apt-get" || slices.Contains(c.Args, "banip") {
			t.Errorf("ran %s %q", c.Path, c.Args)
		}
	}
}

// The filter must match a real line: -t alone accepts a broken regex. The
// old files come back and are loaded, whatever filters they have.
func TestFilterThatMatchesNothingRestoresPrevious(t *testing.T) {
	d, run := newEnv(t)
	if err := os.WriteFile(d.Paths.Fail2banJails(), []byte("# before\n"), 0o644); err != nil {
		t.Fatal(err)
	}
	add(run, call(systemctl, "enable", "--now", unit), matched(d.Paths, "0")[0], call(client, "-t"), reload())
	if _, err := Configure(context.Background(), d, params(), nil); err == nil || !strings.Contains(err.Error(), "doesn't match") || strings.Contains(err.Error(), "restored") {
		t.Fatalf("Configure = %v, want the filter test to fail and the old files to load", err)
	}
	if b, _ := os.ReadFile(d.Paths.Fail2banJails()); string(b) != "# before\n" {
		t.Errorf("zimam.local = %q, want the earlier one", b)
	}
	if _, err := os.Stat(d.Paths.Fail2banPanelFilter()); !os.IsNotExist(err) {
		t.Errorf("the new filter is still there: %v", err)
	}
	if got := argv(run); !slices.Contains(got, client+" reload --restart") {
		t.Errorf("the old files weren't loaded:\n%s", strings.Join(got, "\n"))
	}
}

// A jail of the owner's own, which another file of fail2ban's turns on, says
// nothing about Zimam's: saving the settings and renewing them both work.
func TestAJailOfTheOwnersOwnDoesNotMatter(t *testing.T) {
	d, run := newEnv(t)
	add(run, call(systemctl, "enable", "--now", unit), matched(d.Paths, "1"), call(client, "-t"), reload(), status("recidive, sshd, zimam-panel"))
	if _, err := Configure(context.Background(), d, params(), nil); err != nil {
		t.Errorf("Configure = %v", err)
	}

	d, run = newEnv(t, isActive())
	writeJails(t, d, earlier)
	add(run, matched(d.Paths, "1"), call(client, "-t"), reload(), status("recidive, sshd, zimam-site-auth"))
	if err := Renew(context.Background(), d, nil); err != nil {
		t.Errorf("Renew = %v", err)
	}

	// One of Zimam's that is off but runs still counts.
	d, run = newEnv(t)
	add(run, call(systemctl, "enable", "--now", unit), matched(d.Paths, "1"), call(client, "-t"), reload(), status("sshd, zimam-panel, zimam-site-auth"))
	if _, err := Configure(context.Background(), d, params(), nil); err == nil {
		t.Error("Configure took a jail that runs though it is off")
	}
}

// fail2ban must run every enabled jail, or the old files come back.
func TestMissingJailRestoresPrevious(t *testing.T) {
	d, run := newEnv(t)
	add(run, call(systemctl, "enable", "--now", unit), matched(d.Paths, "1"), call(client, "-t"), reload(), status("sshd"))
	_, err := Configure(context.Background(), d, params(), nil)
	if err == nil || !strings.Contains(err.Error(), "runs the jails [sshd]") {
		t.Fatalf("Configure = %v", err)
	}
	if _, err := os.Stat(d.Paths.Fail2banJails()); !os.IsNotExist(err) {
		t.Errorf("zimam.local left in place: %v", err)
	}
	var reloads int
	for _, c := range argv(run) {
		if c == client+" reload --restart" {
			reloads++
		}
	}
	if reloads != 2 {
		t.Errorf("reloaded %d times, want the new files then the old", reloads)
	}
}

// earlier is the zimam.local a release before this one wrote.
const earlier = `# Managed by Zimam (fail2ban.config). Changes here are overwritten.
# It is read after jail.d/defaults-debian.conf, so its values win (R06-D5).
[DEFAULT]
ignoreip = 127.0.0.1/8 ::1 203.0.113.0/24 2001:db8::7/128

[sshd]
enabled = true
maxretry = 7
findtime = 900
bantime = 86400

[zimam-panel]
enabled = false
maxretry = 5
findtime = 600
bantime = 3600
backend = systemd
filter = zimam-panel

[zimam-site-auth]
enabled = true
maxretry = 12
findtime = 60
bantime = 600
# Nginx's own error log always exists, so the jail starts before any site.
backend = auto
filter = nginx-http-auth
port = http,https
logpath = /var/log/nginx/error.log
          /var/log/zimam/sites/*/error.log
`

var ownersSettings = contract.Fail2banConfigParams{Ignore: contract.IPList{"203.0.113.0/24", "2001:db8::7/128"}, Jails: []contract.Fail2banJail{
	{Name: "sshd", Enabled: true, MaxRetry: 7, FindTime: 900, BanTime: 86400},
	{Name: "zimam-panel", MaxRetry: 5, FindTime: 600, BanTime: 3600},
	{Name: "zimam-site-auth", Enabled: true, MaxRetry: 12, FindTime: 60, BanTime: 600},
}}

func writeJails(t *testing.T, d sysexec.Deps, content string) {
	t.Helper()
	if err := os.WriteFile(d.Paths.Fail2banJails(), []byte(content), 0o644); err != nil {
		t.Fatal(err)
	}
}

// Jails an earlier release wrote become this release's without the owner
// saving them again, and keep the owner's settings.
func TestRenewKeepsTheOwnersSettings(t *testing.T) {
	d, run := newEnv(t, isActive())
	writeJails(t, d, earlier)
	add(run, matched(d.Paths, "1"), call(client, "-t"), reload(), status("sshd, zimam-site-auth"))
	ranges := []netip.Prefix{netip.MustParsePrefix("173.245.48.0/20"), netip.MustParsePrefix("2400:cb00::/32")}
	if err := Renew(context.Background(), d, ranges); err != nil {
		t.Fatal(err)
	}
	b, _ := os.ReadFile(d.Paths.Fail2banJails())
	if strings.Contains(string(b), "error.log") || !strings.Contains(string(b), "/*/auth-failures.log\n") || !strings.Contains(string(b), "\n           173.245.48.0/20 2400:cb00::/32\n") {
		t.Errorf("zimam.local =\n%s", b)
	}
	p, ok, err := settings(d.Paths)
	if err != nil || !ok || !reflect.DeepEqual(p, ownersSettings) {
		t.Errorf("the settings became %+v (%v, %v), want %+v", p, ok, err, ownersSettings)
	}

	// Again: nothing to do, so nothing runs.
	calls := len(run.Calls())
	if err := Renew(context.Background(), d, ranges); err != nil || len(run.Calls()) != calls {
		t.Errorf("a second Renew = %v, ran %q", err, argv(run)[calls:])
	}
	// The mode went off: the ranges go, the owner's entries stay.
	add(run, isActive(), matched(d.Paths, "1"), call(client, "-t"), reload(), status("sshd, zimam-site-auth"))
	if err := Renew(context.Background(), d, nil); err != nil {
		t.Fatal(err)
	}
	b, _ = os.ReadFile(d.Paths.Fail2banJails())
	if strings.Contains(string(b), "173.245.48.0") || !strings.Contains(string(b), "ignoreip = 127.0.0.1/8 ::1 203.0.113.0/24 2001:db8::7/128\n") {
		t.Errorf("zimam.local with the mode off =\n%s", b)
	}
}

// Renewed files that fail their test leave the old jails in place and loaded.
func TestFailedRenewKeepsTheOldJailsRunning(t *testing.T) {
	refused := call(client, "-t")
	refused.Result.ExitCode = 255
	d, run := newEnv(t, isActive())
	writeJails(t, d, earlier)
	add(run, matched(d.Paths, "1"), refused, call(client, "-t"), reload())
	if err := Renew(context.Background(), d, nil); err == nil || strings.Contains(err.Error(), "restored") {
		t.Fatalf("Renew = %v, want the test's failure and the old files loaded", err)
	}
	if b, _ := os.ReadFile(d.Paths.Fail2banJails()); string(b) != earlier {
		t.Errorf("zimam.local =\n%s", b)
	}
	if got := argv(run); got[len(got)-1] != client+" reload --restart" {
		t.Errorf("the last call is %q, want the old files loaded", got[len(got)-1])
	}
}

// Without jails of Zimam's there is nothing to renew, a stopped fail2ban
// isn't started, and a file Zimam didn't write stays as it is.
func TestRenewLeavesOtherServersAlone(t *testing.T) {
	d, run := newEnv(t)
	if err := Renew(context.Background(), d, nil); err != nil {
		t.Errorf("Renew without zimam.local = %v", err)
	}
	ranges := "# The second line is Cloudflare's own ranges, while Cloudflare mode is on: a\nignoreip = 127.0.0.1/8 ::1\n           173.245.48.0/20\n"
	for name, edited := range map[string]string{
		"another jail":              earlier + "\n[recidive]\nenabled = true\n",
		"a value":                   strings.Replace(earlier, "maxretry = 7", "maxretry = many", 1),
		"enabled without spaces":    strings.Replace(earlier, "enabled = true", "enabled=true", 1),
		"enabled as yes":            strings.Replace(earlier, "enabled = true", "enabled = yes", 1),
		"enabled as 1":              strings.Replace(earlier, "enabled = true", "enabled = 1", 1),
		"no enabled":                strings.Replace(earlier, "enabled = true\n", "", 1),
		"enabled twice, then none":  strings.Replace(strings.Replace(earlier, "enabled = false\n", "", 1), "enabled = true\n", "enabled = true\nenabled = true\n", 1),
		"no maxretry":               strings.Replace(earlier, "maxretry = 7\n", "", 1),
		"no findtime":               strings.Replace(earlier, "findtime = 900\n", "", 1),
		"no bantime":                strings.Replace(earlier, "bantime = 86400\n", "", 1),
		"no ignoreip":               strings.Replace(earlier, "ignoreip = 127.0.0.1/8 ::1 203.0.113.0/24 2001:db8::7/128\n", "", 1),
		"ignoreip without spaces":   strings.Replace(earlier, "ignoreip = ", "ignoreip=", 1),
		"an entry on its own line":  strings.Replace(earlier, "2001:db8::7/128\n", "2001:db8::7/128\n    192.0.2.9\n", 1),
		"an entry below a comment":  strings.Replace(earlier, "2001:db8::7/128\n", "2001:db8::7/128\n# the office\n\t192.0.2.9\n", 1),
		"a line below Cloudflare's": strings.Replace(earlier, "ignoreip = 127.0.0.1/8 ::1 203.0.113.0/24 2001:db8::7/128\n", ranges+"           192.0.2.9\n", 1),
		"a jail's own ignoreip":     strings.Replace(earlier, "bantime = 86400\n", "bantime = 86400\nignoreip=192.0.2.9\n", 1),
	} {
		if edited == earlier {
			t.Fatalf("%s: nothing was edited", name)
		}
		writeJails(t, d, edited)
		if err := Renew(context.Background(), d, nil); err == nil || !strings.Contains(err.Error(), "so it is left as it is") {
			t.Errorf("%s: Renew = %v, want the file refused", name, err)
		}
		if b, _ := os.ReadFile(d.Paths.Fail2banJails()); string(b) != edited {
			t.Errorf("%s: Renew changed the file", name)
		}
	}
	wantCalls(t, run)

	stopped := isActive()
	stopped.Result.ExitCode = 3
	d, run = newEnv(t, stopped)
	writeJails(t, d, earlier)
	add(run, matched(d.Paths, "1"), call(client, "-t"))
	if err := Renew(context.Background(), d, nil); err != nil {
		t.Fatal(err)
	}
	wantCalls(t, run, activeCall, regex+" "+samples[0].line+" "+d.Paths.Fail2banPanelFilter(),
		regex+" "+samples[1].line+" "+d.Paths.Fail2banSiteFilter(), client+" -t")
}

func TestConfigureInstallsOnFirstUse(t *testing.T) {
	d, run := newEnv(t)
	if err := os.Remove(d.Paths.Fail2banClient()); err != nil {
		t.Fatal(err)
	}
	add(run, sysexec.Script{Path: "/usr/bin/apt-get", AnyArgs: true}, call(systemctl, "enable", "--now", unit),
		matched(d.Paths, "0")[0], call(client, "-t"), reload())
	_, _ = Configure(context.Background(), d, params(), nil)
	var installs []string
	for _, c := range run.Calls() {
		if c.Path == "/usr/bin/apt-get" && slices.Contains(c.Args, "install") {
			installs = append(installs, c.Args[len(c.Args)-1])
		}
	}
	if !slices.Equal(installs, []string{"fail2ban"}) {
		t.Errorf("installed %v, want fail2ban", installs)
	}
}

func TestIgnoreListRendersParsedValues(t *testing.T) {
	d, _ := newEnv(t)
	files, err := render(d, params("192.0.2.7", "2001:db8::/32"), nil)
	if err != nil {
		t.Fatal(err)
	}
	if jails := string(files[2].Content); !strings.Contains(jails, "ignoreip = 127.0.0.1/8 ::1 192.0.2.7/32 2001:db8::/32\n") {
		t.Errorf("zimam.local =\n%s", jails)
	}
	if _, err := render(d, params("192.0.2.7/24"), nil); err == nil {
		t.Error("rendered an ignore entry with host bits")
	}
}

func TestStatusParsesBans(t *testing.T) {
	d, _ := newEnv(t,
		call(systemctl, "is-active", "--quiet", "fail2ban.service"),
		status("sshd, zimam-panel, recidive"),
		out(call(client, "get", "sshd", "banip", "--with-time"), "192.0.2.50 \t2026-11-24 05:29:06 + 600 = 2026-11-24 05:39:06\n2001:db8::50 \t2026-11-24 05:29:06 + 600 = 2026-11-24 05:39:06\n"),
		out(call(client, "get", "zimam-panel", "banip", "--with-time"), "\n"),
	)
	res, err := Status(context.Background(), d)
	if err != nil {
		t.Fatal(err)
	}
	if len(res.Jails) != 2 || res.Jails[0].Name != "sshd" || len(res.Jails[0].Banned) != 2 || len(res.Jails[1].Banned) != 0 {
		t.Fatalf("status = %+v", res)
	}
	want := time.Date(2026, 11, 24, 5, 39, 6, 0, time.Local).UTC()
	if b := res.Jails[0].Banned[1]; b.Address != "2001:db8::50" || !b.Until.Equal(want) {
		t.Errorf("ban = %+v, want until %v", b, want)
	}
}

// A long attack bans tens of thousands of addresses. The reply holds the
// newest ones and their number, and stays far below what one reply may hold.
func TestStatusListsTheNewestBansAndTheirNumber(t *testing.T) {
	const n = 20000
	base := time.Date(2026, 12, 1, 0, 0, 0, 0, time.Local)
	var list strings.Builder
	for i := range n {
		start := base.Add(time.Duration(i) * time.Second)
		// The oldest ban lasts longest, so fail2ban's order, by end, is not the bans' own.
		end := base.Add(time.Duration(3*n-i) * time.Second)
		fmt.Fprintf(&list, "2001:db8:1111:2222:3333:4444:%x:%x \t%s + %d = %s\n", i>>16, i&0xffff+1,
			start.Format(time.DateTime), int(end.Sub(start).Seconds()), end.Format(time.DateTime))
	}
	d, _ := newEnv(t, isActive(), status("sshd, zimam-panel, zimam-site-auth"))
	run := d.Run.(*sysexec.FakeRunner)
	for _, jail := range []string{"sshd", "zimam-panel", "zimam-site-auth"} {
		run.Add(out(call(client, "get", jail, "banip", "--with-time"), list.String()))
	}
	res, err := Status(context.Background(), d)
	if err != nil {
		t.Fatal(err)
	}
	for _, j := range res.Jails {
		if j.Total != n || len(j.Banned) != 500 {
			t.Fatalf("%s: total %d, %d listed; want %d and 500", j.Name, j.Total, len(j.Banned), n)
		}
		if want := fmt.Sprintf("2001:db8:1111:2222:3333:4444:0:%x", n); j.Banned[0].Address != want {
			t.Errorf("%s: the first ban is %s, want the newest, %s", j.Name, j.Banned[0].Address, want)
		}
	}
	if b, err := json.Marshal(res); err != nil || len(b) >= 1<<20 {
		t.Errorf("the reply is %d bytes, %v", len(b), err)
	}
}

func TestStatusWhenNotInstalledOrStopped(t *testing.T) {
	d, _ := newEnv(t)
	if err := os.Remove(d.Paths.Fail2banClient()); err != nil {
		t.Fatal(err)
	}
	if res, err := Status(context.Background(), d); err != nil || res.Installed || res.Running {
		t.Errorf("Status = %+v, %v", res, err)
	}
	stopped := call(systemctl, "is-active", "--quiet", "fail2ban.service")
	stopped.Result.ExitCode = 3
	d, _ = newEnv(t, stopped)
	if res, err := Status(context.Background(), d); err != nil || !res.Installed || res.Running {
		t.Errorf("Status = %+v, %v", res, err)
	}
}

func TestUnban(t *testing.T) {
	d, run := newEnv(t, out(call(client, "set", "zimam-panel", "unbanip", "192.0.2.50"), "1\n"))
	if ok, err := Unban(context.Background(), d, "zimam-panel", "192.0.2.50"); err != nil || !ok {
		t.Errorf("Unban = %v, %v", ok, err)
	}
	run.Add(out(call(client, "set", "sshd", "unbanip", "192.0.2.99"), "0\n"))
	if ok, err := Unban(context.Background(), d, "sshd", "192.0.2.99"); err != nil || ok {
		t.Errorf("Unban of an address that wasn't banned = %v, %v", ok, err)
	}
}

// logpath is what fail2ban-client prints for a jail's monitored files.
func logpath(files ...string) string {
	s := "Current monitored log file(s):\n"
	for i, f := range files {
		mark := "|-"
		if i == len(files)-1 {
			mark = "`-"
		}
		s += mark + " " + f + "\n"
	}
	return s
}

func isActive() sysexec.Script { return call(systemctl, "is-active", "--quiet", unit) }

// ownLog is the jail's own filter file, its log when there is no site.
const ownLog = "/etc/fail2ban/filter.d/zimam-site-auth.conf"

// syncEnv is a server whose jail list and monitored files are as given.
// Every program a sync may run is scripted to succeed, so the calls show
// what it did. onDisk are the sites whose auth-failures.log exists.
func syncEnv(t *testing.T, jails string, onDisk []string, monitored func(sysexec.Deps) []string, first ...func(sysexec.Deps) sysexec.Script) (sysexec.Deps, *sysexec.FakeRunner) {
	t.Helper()
	d, run := newEnv(t, isActive(), status(jails))
	for _, name := range onDisk {
		logFile := d.Paths.SiteAuthFailuresLog(contract.SiteName(name))
		if err := os.MkdirAll(filepath.Dir(logFile), 0o755); err != nil {
			t.Fatal(err)
		}
		if err := os.WriteFile(logFile, nil, 0o644); err != nil {
			t.Fatal(err)
		}
	}
	run.Add(out(call(client, "get", siteAuthJail, "logpath"), logpath(monitored(d)...)))
	for _, s := range first {
		run.Add(s(d))
	}
	anySet(run)
	return d, run
}

// anySet lets every "set" succeed, after any scripted before it.
func anySet(run *sysexec.FakeRunner) {
	run.Add(sysexec.Script{Path: client, Args: []string{"set"}, AnyArgs: true})
}

func ownOnly(sysexec.Deps) []string { return []string{ownLog} }

func sites(names ...string) func() ([]contract.SiteName, error) {
	return func() ([]contract.SiteName, error) {
		var out []contract.SiteName
		for _, n := range names {
			out = append(out, contract.SiteName(n))
		}
		return out, nil
	}
}

func argv(run *sysexec.FakeRunner) []string {
	var all []string
	for _, c := range run.Calls() {
		all = append(all, strings.Join(append([]string{c.Path}, c.Args...), " "))
	}
	return all
}

func wantCalls(t *testing.T, run *sysexec.FakeRunner, want ...string) {
	t.Helper()
	if got := argv(run); !slices.Equal(got, want) {
		t.Errorf("ran\n%s\nwant\n%s", strings.Join(got, "\n"), strings.Join(want, "\n"))
	}
}

var (
	activeCall = systemctl + " is-active --quiet " + unit
	statusCall = client + " status"
	pathsCall  = client + " get " + siteAuthJail + " logpath"
	idleCall   = client + " set " + siteAuthJail + " idle off"
)

func TestSyncAddsTheLogsOfSitesThatHaveOne(t *testing.T) {
	// shop has a log nginx made; blog is watched already; draft has no log yet.
	d, run := syncEnv(t, "sshd, zimam-site-auth", []string{"shop", "blog"}, func(d sysexec.Deps) []string {
		return []string{ownLog, d.Paths.SiteAuthFailuresLog("blog")}
	})
	if err := SyncSiteLogs(context.Background(), d, sites("blog", "draft", "shop")); err != nil {
		t.Fatal(err)
	}
	wantCalls(t, run, activeCall, statusCall, pathsCall,
		client+" set "+siteAuthJail+" addlogpath "+d.Paths.SiteAuthFailuresLog("shop")+" tail", idleCall)
}

// A log whose site is gone is dropped from the jail: fail2ban's polling
// backend counts every check of a missing file as an error, and the errors
// of several files can put the jail idle. So is any other file of the sites'
// log directory, such as the error.log an earlier release's jail read.
func TestSyncRemovesTheLogsOfSitesThatAreGone(t *testing.T) {
	d, run := syncEnv(t, siteAuthJail, []string{"shop"}, func(d sysexec.Deps) []string {
		return []string{ownLog, "/var/log/other/error.log", d.Paths.SiteErrorLog("shop"),
			d.Paths.SiteAuthFailuresLog("shop"), d.Paths.SiteAuthFailuresLog("gone"), d.Paths.SiteAuthFailuresLog("gone2")}
	})
	if err := SyncSiteLogs(context.Background(), d, sites("shop")); err != nil {
		t.Fatal(err)
	}
	wantCalls(t, run, activeCall, statusCall, pathsCall,
		client+" set "+siteAuthJail+" dellogpath "+d.Paths.SiteErrorLog("shop"),
		client+" set "+siteAuthJail+" dellogpath "+d.Paths.SiteAuthFailuresLog("gone"),
		client+" set "+siteAuthJail+" dellogpath "+d.Paths.SiteAuthFailuresLog("gone2"), idleCall)
}

// While the files couldn't be renewed, the jail an earlier release wrote runs.
// Its filter knows only the lines of error.log, so it keeps those logs and gets
// no auth-failures.log. A site that is gone still leaves it.
func TestSyncLeavesAnEarlierJailItsLogs(t *testing.T) {
	d, run := syncEnv(t, siteAuthJail, []string{"shop"}, func(d sysexec.Deps) []string {
		return []string{"/var/log/nginx/error.log", d.Paths.SiteErrorLog("shop"), d.Paths.SiteErrorLog("gone")}
	})
	if err := SyncSiteLogs(context.Background(), d, sites("shop")); err != nil {
		t.Fatal(err)
	}
	wantCalls(t, run, activeCall, statusCall, pathsCall,
		client+" set "+siteAuthJail+" dellogpath "+d.Paths.SiteErrorLog("gone"), idleCall)
}

func TestSyncLeavesTheJailAloneWhenItIsInSync(t *testing.T) {
	d, run := syncEnv(t, siteAuthJail, []string{"shop"}, func(d sysexec.Deps) []string {
		return []string{ownLog, d.Paths.SiteAuthFailuresLog("shop")}
	})
	if err := SyncSiteLogs(context.Background(), d, sites("shop")); err != nil {
		t.Fatal(err)
	}
	// Every sync clears an idle jail, which only a reload or this clears.
	wantCalls(t, run, activeCall, statusCall, pathsCall, idleCall)
}

func TestSyncDoesNothingWithoutAJailToChange(t *testing.T) {
	stopped := isActive()
	stopped.Result.ExitCode = 3
	for name, tc := range map[string]struct {
		missing bool
		scripts []sysexec.Script
		want    []string
	}{
		"not installed": {missing: true},
		"not running":   {scripts: []sysexec.Script{stopped}, want: []string{activeCall}},
		"jail off":      {scripts: []sysexec.Script{isActive(), status("sshd, zimam-panel")}, want: []string{activeCall, statusCall}},
	} {
		t.Run(name, func(t *testing.T) {
			d, run := newEnv(t, tc.scripts...)
			if tc.missing {
				if err := os.Remove(d.Paths.Fail2banClient()); err != nil {
					t.Fatal(err)
				}
			}
			listed := false
			if err := SyncSiteLogs(context.Background(), d, func() ([]contract.SiteName, error) { listed = true; return nil, nil }); err != nil {
				t.Fatal(err)
			}
			wantCalls(t, run, tc.want...)
			if listed && tc.missing {
				t.Error("listed the sites although fail2ban isn't there")
			}
		})
	}
}

// Every change is tried, and every failure is returned.
func TestSyncReportsFailedChanges(t *testing.T) {
	d, run := syncEnv(t, siteAuthJail, []string{"shop"}, func(d sysexec.Deps) []string {
		return []string{ownLog, d.Paths.SiteAuthFailuresLog("gone")}
	}, func(d sysexec.Deps) sysexec.Script {
		s := call(client, "set", siteAuthJail, "dellogpath", d.Paths.SiteAuthFailuresLog("gone"))
		s.Result.ExitCode = 255
		return s
	})
	if err := SyncSiteLogs(context.Background(), d, sites("shop")); err == nil {
		t.Fatal("a failed dellogpath was swallowed")
	}
	if n := len(run.Calls()); n != 6 {
		t.Errorf("ran %d programs, want the removal, the add and idle off all tried:\n%s", n, strings.Join(argv(run), "\n"))
	}
}

func TestSyncChangesNothingWhenTheSiteListFails(t *testing.T) {
	d, run := syncEnv(t, siteAuthJail, []string{"shop"}, func(d sysexec.Deps) []string {
		return []string{ownLog, d.Paths.SiteAuthFailuresLog("gone")}
	})
	if err := SyncSiteLogs(context.Background(), d, func() ([]contract.SiteName, error) { return nil, os.ErrPermission }); err == nil {
		t.Fatal("a failed site list was swallowed")
	}
	wantCalls(t, run, activeCall, statusCall, pathsCall)
}

// The list is read while the reload lock is held, so a site saved before
// another sync ran is in it; fail2ban.config holds the lock for its reload
// (which reads the glob), so a log is added before it or after it.
func TestSyncWaitsForTheReloadLock(t *testing.T) {
	d, run := syncEnv(t, siteAuthJail, []string{"shop"}, ownOnly)
	unlock, err := sysexec.Lock(context.Background(), d.Paths.ReloadLock())
	if err != nil {
		t.Fatal(err)
	}
	listed := false
	list := func() ([]contract.SiteName, error) { listed = true; return []contract.SiteName{"shop"}, nil }
	ctx, cancel := context.WithTimeout(context.Background(), 200*time.Millisecond)
	defer cancel()
	if err := SyncSiteLogs(ctx, d, list); err == nil {
		t.Error("SyncSiteLogs ran while the reload lock was held")
	}
	if n := len(run.Calls()); n != 0 || listed {
		t.Errorf("ran %d programs, listed %v, while the lock was held", n, listed)
	}
	unlock()
	if err := SyncSiteLogs(context.Background(), d, list); err != nil {
		t.Fatal(err)
	}
}

// probe records, for each fail2ban call, whether the reload lock was held
// and whether the call had a time limit of its own.
type probe struct {
	sysexec.Runner
	lock  string
	held  map[string]bool
	limit map[string]time.Duration
}

func (r *probe) Run(ctx context.Context, c sysexec.Cmd) (sysexec.Result, error) {
	unlock, free, err := sysexec.TryLock(r.lock)
	if err == nil && free {
		unlock()
	}
	key := path.Base(c.Path) + " " + strings.Join(c.Args, " ")
	r.held[key] = !free
	if dl, ok := ctx.Deadline(); ok {
		r.limit[key] = time.Until(dl)
	}
	return r.Runner.Run(ctx, c)
}

// A hung fail2ban-client must not hold the reload lock, and so every Nginx
// and PHP-FPM reload, for the job's whole time limit.
func TestConfigureTestsAndReloadsUnderTheReloadLockWithTimeouts(t *testing.T) {
	d, run := newEnv(t)
	add(run, call(systemctl, "enable", "--now", unit), matched(d.Paths, "1"), call(client, "-t"), reload(), status("sshd, zimam-panel"))
	pr := &probe{Runner: run, lock: d.Paths.ReloadLock(), held: map[string]bool{}, limit: map[string]time.Duration{}}
	d.Run = pr
	if _, err := Configure(context.Background(), d, params(), nil); err != nil {
		t.Fatal(err)
	}
	// 30 s for the reload; 10 s for every other call, so the lock is held
	// for less than logrotate's 120 s wait even when each one hangs.
	for key, limit := range map[string]time.Duration{
		"fail2ban-client -t": 10 * time.Second, "fail2ban-client status": 10 * time.Second,
		"fail2ban-regex " + samples[0].line + " " + d.Paths.Fail2banPanelFilter(): 10 * time.Second,
		"fail2ban-regex " + samples[1].line + " " + d.Paths.Fail2banSiteFilter():  10 * time.Second,
		"fail2ban-client reload --restart":                                        30 * time.Second,
	} {
		if l := pr.limit[key]; l <= limit-time.Second || l > limit {
			t.Errorf("%q had a time limit of %v, want %v", key, l, limit)
		}
	}
	for _, key := range []string{"fail2ban-client -t", "fail2ban-client reload --restart"} {
		if !pr.held[key] {
			t.Errorf("the reload lock was free during %q", key)
		}
	}
}

func TestSyncReportsAFailedIdleOff(t *testing.T) {
	d, _ := syncEnv(t, siteAuthJail, nil, func(d sysexec.Deps) []string { return []string{ownLog} }, func(sysexec.Deps) sysexec.Script {
		s := call(client, "set", siteAuthJail, "idle", "off")
		s.Result.ExitCode = 255
		return s
	})
	if err := SyncSiteLogs(context.Background(), d, sites()); err == nil {
		t.Fatal("a failed idle off was swallowed")
	}
}
