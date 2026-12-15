package fail2ban

import (
	"context"
	"os"
	"path"
	"path/filepath"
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
	run := sysexec.NewFakeRunner(scripts...)
	return sysexec.Deps{Paths: p, Run: run, Logf: t.Logf, Now: time.Now}, run
}

func matched(p paths.Paths, n string) sysexec.Script {
	return out(call(regex, sampleLine, p.Fail2banPanelFilter()), "Lines: 1 lines, 0 ignored, "+n+" matched, 0 missed\n")
}

func TestConfigureWritesTestsAndReloads(t *testing.T) {
	d, run := newEnv(t)
	for _, s := range []sysexec.Script{
		call(systemctl, "enable", "--now", "fail2ban.service"), matched(d.Paths, "1"),
		call(client, "-t"), call(client, "reload"), status("sshd, zimam-panel"),
		call(systemctl, "is-active", "--quiet", "fail2ban.service"),
		call(client, "get", "sshd", "banip", "--with-time"), call(client, "get", "zimam-panel", "banip", "--with-time"),
	} {
		run.Add(s)
	}
	res, err := Configure(context.Background(), d, params("203.0.113.0/24"))
	if err != nil {
		t.Fatal(err)
	}
	if !res.Installed || !res.Running || len(res.Jails) != 2 {
		t.Errorf("status = %+v", res)
	}
	b, _ := os.ReadFile(d.Paths.Fail2banJails())
	if !strings.Contains(string(b), "ignoreip = 127.0.0.1/8 ::1 203.0.113.0/24\n") || !strings.Contains(string(b), "[zimam-site-auth]\nenabled = false\n") {
		t.Errorf("zimam.local =\n%s", b)
	}
	if _, err := os.Stat(d.Paths.Fail2banPanelFilter()); err != nil {
		t.Errorf("no panel filter: %v", err)
	}
	for _, c := range run.Calls() {
		if c.Path == "/usr/bin/apt-get" {
			t.Error("installed fail2ban again")
		}
	}
}

// The filter must match a real line: -t alone accepts a broken regex.
func TestFilterThatMatchesNothingRestoresPrevious(t *testing.T) {
	d, run := newEnv(t)
	if err := os.WriteFile(d.Paths.Fail2banJails(), []byte("# before\n"), 0o644); err != nil {
		t.Fatal(err)
	}
	for _, s := range []sysexec.Script{
		call(systemctl, "enable", "--now", "fail2ban.service"),
		matched(d.Paths, "0"), matched(d.Paths, "1"), // the new files, then the old ones
		call(client, "-t"), call(client, "reload"),
	} {
		run.Add(s)
	}
	if _, err := Configure(context.Background(), d, params()); err == nil || !strings.Contains(err.Error(), "doesn't match") {
		t.Fatalf("Configure = %v, want the filter test to fail", err)
	}
	if b, _ := os.ReadFile(d.Paths.Fail2banJails()); string(b) != "# before\n" {
		t.Errorf("zimam.local = %q, want the earlier one", b)
	}
	if _, err := os.Stat(d.Paths.Fail2banPanelFilter()); !os.IsNotExist(err) {
		t.Errorf("the new filter is still there: %v", err)
	}
}

// fail2ban must run exactly the enabled jails, or the old files come back.
func TestMissingJailRestoresPrevious(t *testing.T) {
	d, run := newEnv(t)
	for _, s := range []sysexec.Script{
		call(systemctl, "enable", "--now", "fail2ban.service"), matched(d.Paths, "1"),
		call(client, "-t"), call(client, "reload"), status("sshd"),
	} {
		run.Add(s)
	}
	_, err := Configure(context.Background(), d, params())
	if err == nil || !strings.Contains(err.Error(), "runs the jails [sshd]") {
		t.Fatalf("Configure = %v", err)
	}
	if _, err := os.Stat(d.Paths.Fail2banJails()); !os.IsNotExist(err) {
		t.Errorf("zimam.local left in place: %v", err)
	}
	var reloads int
	for _, c := range run.Calls() {
		if c.Path == client && slices.Equal(c.Args, []string{"reload"}) {
			reloads++
		}
	}
	if reloads != 2 {
		t.Errorf("reloaded %d times, want the new files then the old", reloads)
	}
}

func TestConfigureInstallsOnFirstUse(t *testing.T) {
	d, run := newEnv(t)
	if err := os.Remove(d.Paths.Fail2banClient()); err != nil {
		t.Fatal(err)
	}
	run.Add(sysexec.Script{Path: "/usr/bin/apt-get", AnyArgs: true})
	run.Add(call(systemctl, "enable", "--now", "fail2ban.service"))
	run.Add(matched(d.Paths, "0"))
	run.Add(call(client, "-t"))
	run.Add(call(client, "reload"))
	_, _ = Configure(context.Background(), d, params())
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
	p := params("192.0.2.7", "2001:db8::/32")
	if err := p.Validate(); err != nil {
		t.Fatal(err)
	}
	b, err := renderJails(p)
	if err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(string(b), "ignoreip = 127.0.0.1/8 ::1 192.0.2.7/32 2001:db8::/32\n") {
		t.Errorf("zimam.local =\n%s", b)
	}
	if _, err := renderJails(params("192.0.2.7/24")); err == nil {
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

const nginxLog = "/var/log/nginx/error.log"

// syncEnv is a server whose jail list and monitored files are as given.
// Every program a sync may run is scripted to succeed, so the calls show
// what it did. onDisk are the sites whose error log exists.
func syncEnv(t *testing.T, jails string, onDisk []string, monitored func(sysexec.Deps) []string, first ...func(sysexec.Deps) sysexec.Script) (sysexec.Deps, *sysexec.FakeRunner) {
	t.Helper()
	d, run := newEnv(t, isActive(), status(jails))
	for _, name := range onDisk {
		logFile := d.Paths.SiteErrorLog(contract.SiteName(name))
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

func nginxOnly(sysexec.Deps) []string { return []string{nginxLog} }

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
		return []string{nginxLog, d.Paths.SiteErrorLog("blog")}
	})
	if err := SyncSiteLogs(context.Background(), d, sites("blog", "draft", "shop")); err != nil {
		t.Fatal(err)
	}
	wantCalls(t, run, activeCall, statusCall, pathsCall,
		client+" set "+siteAuthJail+" addlogpath "+d.Paths.SiteErrorLog("shop")+" tail", idleCall)
}

// A log whose site is gone is dropped from the jail: fail2ban's polling
// backend counts every check of a missing file as an error, and the errors
// of several files can put the jail idle. Only <sites dir>/<name>/error.log
// is a site's.
func TestSyncRemovesTheLogsOfSitesThatAreGone(t *testing.T) {
	d, run := syncEnv(t, siteAuthJail, []string{"shop"}, func(d sysexec.Deps) []string {
		return []string{nginxLog, "/var/log/other/error.log", d.Paths.SitesLogDir() + "/old/access.log",
			d.Paths.SiteErrorLog("shop"), d.Paths.SiteErrorLog("gone"), d.Paths.SiteErrorLog("gone2")}
	})
	if err := SyncSiteLogs(context.Background(), d, sites("shop")); err != nil {
		t.Fatal(err)
	}
	wantCalls(t, run, activeCall, statusCall, pathsCall,
		client+" set "+siteAuthJail+" dellogpath "+d.Paths.SiteErrorLog("gone"),
		client+" set "+siteAuthJail+" dellogpath "+d.Paths.SiteErrorLog("gone2"), idleCall)
}

func TestSyncLeavesTheJailAloneWhenItIsInSync(t *testing.T) {
	d, run := syncEnv(t, siteAuthJail, []string{"shop"}, func(d sysexec.Deps) []string {
		return []string{nginxLog, d.Paths.SiteErrorLog("shop")}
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
		return []string{nginxLog, d.Paths.SiteErrorLog("gone")}
	}, func(d sysexec.Deps) sysexec.Script {
		s := call(client, "set", siteAuthJail, "dellogpath", d.Paths.SiteErrorLog("gone"))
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
		return []string{nginxLog, d.Paths.SiteErrorLog("gone")}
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
	d, run := syncEnv(t, siteAuthJail, []string{"shop"}, nginxOnly)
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
	for _, s := range []sysexec.Script{
		call(systemctl, "enable", "--now", unit), matched(d.Paths, "1"),
		call(client, "-t"), call(client, "reload"), status("sshd, zimam-panel"),
		isActive(), call(client, "get", "sshd", "banip", "--with-time"), call(client, "get", "zimam-panel", "banip", "--with-time"),
	} {
		run.Add(s)
	}
	pr := &probe{Runner: run, lock: d.Paths.ReloadLock(), held: map[string]bool{}, limit: map[string]time.Duration{}}
	d.Run = pr
	if _, err := Configure(context.Background(), d, params()); err != nil {
		t.Fatal(err)
	}
	// 30 s for the reload; 10 s for every other call, so the lock is held
	// for less than logrotate's 120 s wait even when each one hangs.
	for key, limit := range map[string]time.Duration{
		"fail2ban-client -t": 10 * time.Second, "fail2ban-client status": 10 * time.Second,
		"fail2ban-regex " + sampleLine + " " + d.Paths.Fail2banPanelFilter(): 10 * time.Second,
		"fail2ban-client reload": 30 * time.Second,
	} {
		if l := pr.limit[key]; l <= limit-time.Second || l > limit {
			t.Errorf("%q had a time limit of %v, want %v", key, l, limit)
		}
	}
	for _, key := range []string{"fail2ban-client -t", "fail2ban-client reload"} {
		if !pr.held[key] {
			t.Errorf("the reload lock was free during %q", key)
		}
	}
}

func TestSyncReportsAFailedIdleOff(t *testing.T) {
	d, _ := syncEnv(t, siteAuthJail, nil, func(d sysexec.Deps) []string { return []string{nginxLog} }, func(sysexec.Deps) sysexec.Script {
		s := call(client, "set", siteAuthJail, "idle", "off")
		s.Result.ExitCode = 255
		return s
	})
	if err := SyncSiteLogs(context.Background(), d, sites()); err == nil {
		t.Fatal("a failed idle off was swallowed")
	}
}
