package sites

import (
	"context"
	"errors"
	"os"
	"path/filepath"
	"reflect"
	"slices"
	"strings"
	"testing"
	"time"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/config"
	"github.com/mjood10tn/zimam/agent/internal/logpolicy"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
	"github.com/mjood10tn/zimam/agent/internal/templates"
)

var (
	static = contract.SiteProvisionParams{Name: "shop", Domain: "shop.example.com", Type: contract.SiteStatic}
	php84  = contract.SiteProvisionParams{Name: "shop", Domain: "shop.example.com", Type: contract.SitePHP, PHPVersion: "8.4"}
)

const (
	useraddCmd   = "/usr/sbin/useradd -M -d /home/s_shop -s /usr/sbin/nologin -u 1000 -g 1000 s_shop"
	groupaddCmd  = "/usr/sbin/groupadd -g 1000 s_shop"
	usermodCmd   = "/usr/sbin/usermod -aG s_shop www-data"
	nginxTest    = "/usr/sbin/nginx -t"
	nginxReload  = "/usr/bin/systemctl reload-or-restart nginx"
	fpmTest84    = "/usr/sbin/php-fpm8.4 -t"
	fpmActive84  = "/usr/bin/systemctl is-active --quiet php8.4-fpm"
	fpmEnable84  = "/usr/bin/systemctl enable --now php8.4-fpm"
	fpmReload84  = "/usr/bin/systemctl reload php8.4-fpm"
	helperUser   = "s_shop"
	placeholder  = "site/releases/initial/public"
	currentLink  = "site/current"
	initialRelTo = "releases/initial"
)

func (e *env) logrotateTest() string {
	return "/usr/sbin/logrotate -d --state " + e.p.LogrotateState() + " " + e.p.SiteLogrotateConf("shop") + ".zimam-tmp"
}

func TestProvisionStaticSequence(t *testing.T) {
	e := newEnv(t)
	res, err := e.provision(static)
	if err != nil {
		t.Fatalf("Provision: %v", err)
	}
	if res != (contract.SiteProvisionResult{Name: "shop", TemplateVersion: templates.Version}) {
		t.Errorf("result = %+v", res)
	}
	want := []string{groupaddCmd, useraddCmd, usermodCmd, nginxTest, nginxReload, e.logrotateTest()}
	if got := e.calls(); !slices.Equal(got, want) {
		t.Errorf("ran\n%s\nwant\n%s", strings.Join(got, "\n"), strings.Join(want, "\n"))
	}
	wantOps := []string{
		helperUser + " mkdir " + placeholder + " 750",
		helperUser + " write " + placeholder + "/index.html 640",
		helperUser + " symlink-swap " + currentLink + " " + initialRelTo,
		helperUser + " mkdir logs 750",
		helperUser + " mkdir tmp 700",
	}
	if got := e.help.changes(); !slices.Equal(got, wantOps) {
		t.Errorf("helper\n%s\nwant\n%s", strings.Join(got, "\n"), strings.Join(wantOps, "\n"))
	}
	if !strings.Contains(string(e.help.nodes[placeholder+"/index.html"].content), "Zimam site shop is ready") {
		t.Error("the placeholder isn't the static one")
	}
	for _, path := range []string{e.p.SiteSecurityConf("shop"), e.p.NginxSiteAvailable("shop"), e.p.SiteLogrotateConf("shop"), e.p.SiteState("shop")} {
		if !exists(path) {
			t.Errorf("%s wasn't written", path)
		}
	}
	if target, err := os.Readlink(e.p.NginxSiteEnabled("shop")); err != nil || target != e.p.NginxSiteAvailable("shop") {
		t.Errorf("sites-enabled link = %q, %v", target, err)
	}
	checkMode(t, e.p.SiteHome("shop"), 0o750|os.ModeDir)
	checkMode(t, e.p.SiteLogDir("shop"), 0o750|os.ModeDir)
	if exists(e.p.PHPPool("8.4", "shop")) {
		t.Error("a static site got a pool")
	}
}

func TestProvisionPHPSequence(t *testing.T) {
	e := newEnv(t)
	e.fpmActive("8.4", false)
	if _, err := e.provision(php84); err != nil {
		t.Fatalf("Provision: %v", err)
	}
	want := []string{groupaddCmd, useraddCmd, usermodCmd, fpmTest84, fpmTest84, fpmActive84, fpmEnable84, nginxTest, nginxReload, e.logrotateTest()}
	if got := e.calls(); !slices.Equal(got, want) {
		t.Errorf("ran\n%s\nwant\n%s", strings.Join(got, "\n"), strings.Join(want, "\n"))
	}
	pool, err := os.ReadFile(e.p.PHPPool("8.4", "shop"))
	if err != nil || !strings.Contains(string(pool), "listen = /run/php/zimam-shop-8.4.sock") {
		t.Errorf("pool = %q, %v", pool, err)
	}
	vhost, _ := os.ReadFile(e.p.NginxSiteAvailable("shop"))
	if !strings.Contains(string(vhost), "fastcgi_pass unix:/run/php/zimam-shop-8.4.sock;") {
		t.Errorf("vhost doesn't pass PHP to the pool:\n%s", vhost)
	}
	if !strings.Contains(string(e.help.nodes[placeholder+"/index.php"].content), "PHP_VERSION") {
		t.Error("the placeholder isn't the PHP one")
	}
}

// The first pool on a version starts its FPM service; a later one reloads
// it, so the sites already on it keep their in-flight requests (§8.3).
func TestFirstPoolStartsFPM(t *testing.T) {
	e := newEnv(t)
	e.fpmActive("8.4", false)
	if _, err := e.provision(php84); err != nil {
		t.Fatal(err)
	}
	if got := e.calls(); !slices.Contains(got, fpmEnable84) || slices.Contains(got, fpmReload84) {
		t.Errorf("ran %q, want enable --now and no reload", got)
	}
}

func TestSecondPoolReloadsFPM(t *testing.T) {
	e := newEnv(t)
	writeFile(t, e.p.PHPPool("8.4", "blog"), "[zimam-blog]\n")
	e.fpmActive("8.4", true)
	if _, err := e.provision(php84); err != nil {
		t.Fatal(err)
	}
	if got := e.calls(); !slices.Contains(got, fpmReload84) || slices.Contains(got, fpmEnable84) {
		t.Errorf("ran %q, want a reload and no enable", got)
	}
}

// A provision that failed at step 5 is retried: steps 1–3 find their work
// done and change nothing, and the pool is tested and loaded again.
func TestProvisionRetryResumes(t *testing.T) {
	e := newEnv(t)
	e.fpmActive("8.4", false, true)
	failNginx(e)
	if _, err := e.provision(php84); err == nil {
		t.Fatal("Provision passed with nginx -t failing")
	}
	if exists(e.p.SiteState("shop")) {
		t.Error("a failed provision wrote the state file")
	}
	calls, ops := len(e.run.Calls()), len(e.help.changes())

	if _, err := e.provision(php84); err != nil {
		t.Fatalf("the retry: %v", err)
	}
	want := []string{fpmTest84, fpmTest84, fpmActive84, fpmReload84, nginxTest, nginxReload, e.logrotateTest()}
	if got := e.callsSince(calls); !slices.Equal(got, want) {
		t.Errorf("the retry ran\n%s\nwant\n%s", strings.Join(got, "\n"), strings.Join(want, "\n"))
	}
	if got := e.help.changes()[ops:]; len(got) != 0 {
		t.Errorf("the retry changed the home again: %q", got)
	}
	if !exists(e.p.SiteState("shop")) {
		t.Error("the retry wrote no state file")
	}
}

// A reload that failed leaves the new files on disk, so a retry reloads that
// service again instead of taking the files as proof that it runs them.
func TestProvisionRetryReloadsAfterAFailedReload(t *testing.T) {
	for _, reload := range []string{fpmReload84, nginxReload} {
		t.Run(reload, func(t *testing.T) {
			e := newEnv(t)
			e.fpmActive("8.4", true)
			// FPM already runs and has the site's socket from an earlier try.
			sock := e.p.PHPSocket("shop", "8.4")
			mkdir(t, filepath.Dir(sock))
			writeFile(t, sock, "")
			e.failOnce[reload] = "Job failed"
			if _, err := e.provision(php84); err == nil {
				t.Fatal("Provision passed with a failed reload")
			}
			n := len(e.run.Calls())
			if _, err := e.provision(php84); err != nil {
				t.Fatalf("the retry: %v", err)
			}
			if got := e.callsSince(n); !slices.Contains(got, reload) {
				t.Errorf("the retry never ran %s: ran %q", reload, got)
			}
		})
	}
}

// failNginx makes the first nginx -t fail; later ones pass.
func failNginx(e *env) {
	e.failOnce[nginxTest] = "nginx: [emerg] unknown directive \"bogus\""
}

// Root creates the home only where nothing is, or where the site user's own
// directory already is: never through a symlink someone planted.
func TestHomeCreatedSafely(t *testing.T) {
	e := newEnv(t)
	elsewhere := filepath.Join(e.p.Root, "elsewhere")
	mkdir(t, elsewhere)
	if err := os.Symlink(elsewhere, e.p.SiteHome("shop")); err != nil {
		t.Fatal(err)
	}
	if _, err := e.provision(static); err == nil {
		t.Fatal("Provision passed with the home a symlink")
	}
	fi, err := os.Stat(elsewhere)
	if err != nil || fi.Mode().Perm() != 0o755 {
		t.Errorf("the symlink's target changed: %v, %v", fi.Mode(), err)
	}
	if len(e.help.changes()) != 0 {
		t.Errorf("the helper ran: %q", e.help.changes())
	}

	e = newEnv(t)
	writeFile(t, e.p.SiteHome("shop"), "a file")
	if _, err := e.provision(static); err == nil {
		t.Fatal("Provision passed with the home a regular file")
	}
}

// Root writes nothing under the home but the home itself (§5.6): the site's
// files all go through the helper, as the site user.
func TestSiteFilesWrittenOnlyThroughHelper(t *testing.T) {
	e := newEnv(t)
	e.fpmActive("8.4", false)
	if _, err := e.provision(php84); err != nil {
		t.Fatal(err)
	}
	entries, err := os.ReadDir(e.p.SiteHome("shop"))
	if err != nil || len(entries) != 0 {
		t.Errorf("root wrote %v under the home (%v)", entries, err)
	}
	for _, op := range e.help.ops {
		if !strings.HasPrefix(op, helperUser+" ") {
			t.Errorf("helper op %q didn't run as %s", op, helperUser)
		}
	}
}

// When Nginx rejects the site, its vhost, security.conf and sites-enabled
// link are gone again, so the rest of Nginx keeps working.
func TestNginxFailureRollsBackSiteFiles(t *testing.T) {
	e := newEnv(t)
	failNginx(e)
	_, err := e.provision(static)
	if err == nil || !strings.Contains(err.Error(), "unknown directive") {
		t.Fatalf("Provision = %v, want nginx -t's output", err)
	}
	for _, path := range []string{e.p.NginxSiteAvailable("shop"), e.p.NginxSiteEnabled("shop"), e.p.SiteSecurityConf("shop"), e.p.SiteState("shop")} {
		if exists(path) {
			t.Errorf("%s is left after Nginx refused the site", path)
		}
	}
}

func TestStateFileWritten(t *testing.T) {
	e := newEnv(t)
	e.fpmActive("8.4", false)
	if _, err := e.provision(php84); err != nil {
		t.Fatal(err)
	}
	checkMode(t, e.p.SiteState("shop"), 0o600)
	checkMode(t, e.p.SitesStateDir(), 0o700|os.ModeDir)
	st, err := Load(e.p, "shop")
	if err != nil {
		t.Fatal(err)
	}
	want := State{Name: "shop", Domain: "shop.example.com", Type: contract.SitePHP, PHPVersion: "8.4", TemplateVersion: templates.Version, Security: DefaultSecurity()}
	if !reflect.DeepEqual(st, want) {
		t.Errorf("state = %+v, want %+v", st, want)
	}
}

func TestDomainConflict(t *testing.T) {
	e := newEnv(t)
	if err := Save(e.p, State{Name: "blog", Domain: "shop.example.com", Type: contract.SiteStatic, TemplateVersion: 1, Security: DefaultSecurity()}); err != nil {
		t.Fatal(err)
	}
	wantCode(t, Check(e.d, static), contract.ErrConflict)

	panel := static
	panel.Domain = "panel.example.com"
	wantCode(t, Check(e.d, panel), contract.ErrConflict)
}

// A site that exists may be provisioned again only with the same domain,
// type and PHP version: a retry, not a change.
func TestExistingSiteConflict(t *testing.T) {
	e := newEnv(t)
	if err := Save(e.p, State{Name: "shop", Domain: "shop.example.com", Type: contract.SitePHP, PHPVersion: "8.4", TemplateVersion: 1, Security: DefaultSecurity()}); err != nil {
		t.Fatal(err)
	}
	if err := Check(e.d, php84); err != nil {
		t.Errorf("a retry with the same params: %v", err)
	}
	for _, p := range []contract.SiteProvisionParams{
		{Name: "shop", Domain: "other.example.com", Type: contract.SitePHP, PHPVersion: "8.4"},
		static,
		{Name: "shop", Domain: "shop.example.com", Type: contract.SitePHP, PHPVersion: "8.5"},
	} {
		wantCode(t, Check(e.d, p), contract.ErrConflict)
	}
}

func TestPHPVersionChecks(t *testing.T) {
	e := newEnv(t)
	p := php84
	p.PHPVersion = "8.3" // not installed
	wantCode(t, Check(e.d, p), contract.ErrNotFound)

	writeFile(t, e.p.PHPFPMBinary("8.2"), "")
	p.PHPVersion = "8.2"
	if err := Check(e.d, p); err != nil {
		t.Errorf("8.2 before its end: %v", err)
	}
	e.d.Now = func() time.Time { return time.Date(2027, 1, 1, 0, 0, 0, 0, time.UTC) }
	ae := wantCode(t, Check(e.d, p), contract.ErrValidationFailed)
	if ae.Fields["php_version"] == "" {
		t.Errorf("fields = %v, want php_version", ae.Fields)
	}
}

func wantCode(t *testing.T, err error, code contract.ErrorCode) *contract.AgentError {
	t.Helper()
	var ae *contract.AgentError
	if !errors.As(err, &ae) || ae.Code != code {
		t.Fatalf("err = %v, want %s", err, code)
	}
	return ae
}

func checkMode(t *testing.T, path string, want os.FileMode) {
	t.Helper()
	fi, err := os.Lstat(path)
	if err != nil {
		t.Fatal(err)
	}
	if fi.Mode() != want {
		t.Errorf("%s has mode %v, want %v", path, fi.Mode(), want)
	}
}

// FPM reloads in the background, so the site isn't served until its pool's
// socket appears (§9.5): provisioning waits for it before Nginx points at
// it, and fails if it never comes.
func TestProvisionWaitsForPoolSocket(t *testing.T) {
	defer func(w time.Duration) { socketWait = w }(socketWait)
	socketWait = 300 * time.Millisecond
	e := newEnv(t)
	e.noSockets = true
	e.fpmActive("8.4", false)
	_, err := e.provision(php84)
	if err == nil || !strings.Contains(err.Error(), "zimam-shop-8.4.sock") {
		t.Fatalf("Provision = %v, want the missing socket named", err)
	}
	if exists(e.p.NginxSiteAvailable("shop")) {
		t.Error("the vhost was written before the pool's socket existed")
	}
}

// A policy job holds the logrotate lock, saves new retention to agent.json
// and lets go; a provision that started meanwhile renders its rules with
// the policy's retention, not the one it began with.
func TestPolicyAndProvisionShareTheLogrotateLock(t *testing.T) {
	e := newEnv(t)
	provisioned := make(chan error, 1)
	err := logpolicy.WithLock(context.Background(), e.p, func() error {
		go func() {
			_, err := e.provision(static)
			provisioned <- err
		}()
		time.Sleep(500 * time.Millisecond)
		cfg, err := config.Load(e.p)
		if err != nil {
			return err
		}
		cfg.LogRetentionDays = 7
		return config.Save(e.p, cfg)
	})
	if err != nil {
		t.Fatal(err)
	}
	if err := <-provisioned; err != nil {
		t.Fatalf("Provision: %v", err)
	}
	b, err := os.ReadFile(e.p.SiteLogrotateConf("shop"))
	if err != nil || !strings.Contains(string(b), "maxage 7\n") {
		t.Errorf("rules = %q, %v; want maxage 7", b, err)
	}
}

// A logs.policy job waiting for the lock while a site is provisioned must
// find the new site when it gets the lock, or it drops the site's rules.
// So the step that saves the state file still holds the lock: when the
// provision logs that the site is ready, right after saving it, the lock
// is held and the state file is there.
func TestPolicyWaitingOnProvisionSeesTheSite(t *testing.T) {
	e := newEnv(t)
	checked := false
	logf := e.d.Logf
	e.d.Logf = func(format string, args ...any) {
		logf(format, args...)
		if !strings.HasPrefix(format, "Site %s is ready") {
			return
		}
		checked = true
		unlock, ok, err := sysexec.TryLock(e.p.LogrotateLock())
		if err != nil {
			t.Fatal(err)
		}
		if ok {
			unlock()
			t.Error("the provision let go of the logrotate lock before saving the state file; a policy job waiting for it misses the site")
		}
		if !exists(e.p.SiteState("shop")) {
			t.Error("the site is ready without its state file")
		}
	}
	if _, err := e.provision(static); err != nil {
		t.Fatalf("Provision: %v", err)
	}
	if !checked {
		t.Fatal("the provision never logged that the site is ready")
	}
}

// fullState is shop's state with every field set.
func fullState(t *testing.T) State {
	t.Helper()
	tries := 3
	st := State{
		Name: "shop", Domain: "shop.example.com", Aliases: []contract.Domain{"www.shop.example.com"}, RedirectAliases: true,
		Type: contract.SitePHP, PHPVersion: "8.4", TemplateVersion: templates.Version,
		Security:   Security{HSTSMaxAge: 86400, HeadersPreset: true, BlockRiskyFunctions: true, IPAllow: contract.IPList{"192.0.2.0/24"}, IPDeny: contract.IPList{}},
		Repository: "octo/app", Branch: "main", DeployKeyFingerprint: "SHA256:+DiY3wvvV6TuJJhbpZisF/zLDA0zPMSvHdkr4UvCOqU",
		Github:        &contract.GithubRepository{AccountID: 11, RepositoryID: 22},
		KeepReleases:  3,
		Releases:      []contract.Release{{ID: "20261115120000-1111111", Commit: "1111111aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa", Created: time.Date(2026, 11, 15, 12, 0, 0, 0, time.UTC), Active: true}},
		Databases:     []contract.DatabaseName{"s_shop_main"},
		DBUser:        true,
		CacheUserHash: strings.Repeat("ab", 32),
		CachePurge:    &CachePurge{Pass: 1, Cursor: "42"},
		Workers:       []WorkerState{{ID: "queue", Kind: contract.WorkerLaravelQueue, Processes: 2, Tries: &tries}},
		Cron:          &CronState{Scheduler: true, Jobs: []CronJobState{{ID: "nightly", Schedule: "0 3 * * *", Enabled: true}}},
	}
	for v, i := reflect.ValueOf(st), 0; i < v.NumField(); i++ {
		if v.Field(i).IsZero() {
			t.Fatalf("fullState leaves %s empty: set it, so the tests cover it", v.Type().Field(i).Name)
		}
	}
	return st
}

// A provision run again for a site that exists, as Retry does, changes
// nothing its state records: a later site.destroy needs the databases and the
// Valkey user to remove them, and the next deploy must not prune releases it
// should keep.
func TestProvisionRetryKeepsTheState(t *testing.T) {
	e := newEnv(t)
	e.fpmActive("8.4", false, true)
	if _, err := e.provision(php84); err != nil {
		t.Fatal(err)
	}
	st := fullState(t)
	st.TemplateVersion = 1
	if err := Save(e.p, st); err != nil {
		t.Fatal(err)
	}
	mkdir(t, e.p.SystemdUnitDir())
	writeFile(t, e.p.SystemdUnit("zimam-worker-shop_queue@.service"), "[Service]\n")
	mkdir(t, e.p.CronDDir())
	writeFile(t, e.p.CronDFile("shop"), "SHELL=/bin/sh\n")
	if _, err := e.provision(php84); err != nil {
		t.Fatalf("the second provision: %v", err)
	}
	st.TemplateVersion = templates.Version
	got, err := Load(e.p, "shop")
	if err != nil || !reflect.DeepEqual(got, st) {
		t.Errorf("after the second provision, state = %+v, %v; want %+v", got, err, st)
	}
}

// A site.destroy that failed after it removed the worker units and the cron
// file: the retry records neither, because a deploy restarts every worker the
// state lists and would fail on a unit that is gone. The databases stay, so
// the next destroy still finds them.
func TestProvisionRetryForgetsRemovedWorkersAndCron(t *testing.T) {
	e := newEnv(t)
	e.fpmActive("8.4", false, true)
	if _, err := e.provision(php84); err != nil {
		t.Fatal(err)
	}
	if err := Save(e.p, fullState(t)); err != nil {
		t.Fatal(err)
	}
	e.failOnce[userdelCmd] = "userdel: user s_shop is currently used by process 4242"
	if _, err := e.destroy(); err == nil {
		t.Fatal("Destroy passed with userdel failing")
	}
	if _, err := e.provision(php84); err != nil {
		t.Fatalf("the retry: %v", err)
	}
	st, err := Load(e.p, "shop")
	if err != nil || len(st.Workers) != 0 || st.Cron != nil {
		t.Errorf("state = %+v, %v; want no workers and no cron jobs", st, err)
	}
	if !st.HasDatabase("s_shop_main") || !st.DBUser || st.CacheUserHash == "" {
		t.Errorf("state = %+v; want its database, MySQL user and Valkey user kept", st)
	}
	if _, err := e.destroy(); err != nil {
		t.Fatalf("destroying it after the retry: %v", err)
	}
	if exists(e.p.SiteState("shop")) {
		t.Error("the state file is left")
	}
}

// Jobs that are all disabled have no cron file, so a missing one says nothing
// about them.
func TestProvisionRetryKeepsDisabledCronJobs(t *testing.T) {
	e := newEnv(t)
	if _, err := e.provision(static); err != nil {
		t.Fatal(err)
	}
	st, err := Load(e.p, "shop")
	if err != nil {
		t.Fatal(err)
	}
	st.Cron = &CronState{Jobs: []CronJobState{{ID: "nightly", Schedule: "0 3 * * *"}}}
	if err := Save(e.p, st); err != nil {
		t.Fatal(err)
	}
	if _, err := e.provision(static); err != nil {
		t.Fatal(err)
	}
	if got, err := Load(e.p, "shop"); err != nil || !reflect.DeepEqual(got, st) {
		t.Errorf("state = %+v, %v; want %+v", got, err, st)
	}
}

// Two provisions of different sites with one domain run under different
// subjects. The domain check runs again under sites.lock, held until the
// state file is saved, so the one that waits finds the other's site and
// stops (R07-D13).
func TestConcurrentProvisionSameDomainOneWins(t *testing.T) {
	e := newEnv(t)
	unlock, err := sysexec.Lock(context.Background(), e.p.SitesLock())
	if err != nil {
		t.Fatal(err)
	}
	blog := static
	blog.Name = "blog"
	done := make(chan error, 1)
	go func() {
		_, err := e.provision(blog)
		done <- err
	}()
	time.Sleep(300 * time.Millisecond) // blog passed its precheck and waits
	if err := Save(e.p, State{Name: "shop", Domain: static.Domain, Type: contract.SiteStatic, TemplateVersion: 1, Security: DefaultSecurity()}); err != nil {
		t.Fatal(err)
	}
	unlock()
	wantCode(t, <-done, contract.ErrConflict)
	if got := e.calls(); len(got) != 0 {
		t.Errorf("the losing provision ran %q", got)
	}
}
