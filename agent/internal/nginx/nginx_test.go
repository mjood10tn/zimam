package nginx

import (
	"context"
	"errors"
	"io/fs"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"testing"
	"time"

	"github.com/mjood10tn/zimam/agent/internal/configtx"
	"github.com/mjood10tn/zimam/agent/internal/paths"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
)

var (
	nginxTest   = sysexec.Script{Path: "/usr/sbin/nginx", Args: []string{"-t"}}
	reloadNginx = sysexec.Script{Path: "/usr/bin/systemctl", Args: []string{"reload-or-restart", "nginx"}}
)

func line(s sysexec.Script) string { return strings.Join(append([]string{s.Path}, s.Args...), " ") }

func commands(run *sysexec.FakeRunner) []string {
	var lines []string
	for _, c := range run.Calls() {
		lines = append(lines, strings.Join(append([]string{c.Path}, c.Args...), " "))
	}
	return lines
}

// newDeps is a server tree under a temporary root, with Nginx's directories
// and the locks directory, and a FakeRunner answering scripts.
func newDeps(t *testing.T, scripts ...sysexec.Script) (sysexec.Deps, *sysexec.FakeRunner) {
	t.Helper()
	p := paths.Paths{Root: t.TempDir()}
	for _, dir := range []string{p.LocksDir(), filepath.Dir(p.NginxPanelAvailable()), filepath.Dir(p.NginxPanelEnabled())} {
		if err := os.MkdirAll(dir, 0o755); err != nil {
			t.Fatal(err)
		}
	}
	run := sysexec.NewFakeRunner(scripts...)
	return sysexec.Deps{Paths: p, Run: run, Logf: t.Logf}, run
}

func panelSite(d sysexec.Deps, content string) ([]configtx.Change, Link) {
	return []configtx.Change{configtx.RootFile(d.Paths.NginxPanelAvailable(), []byte(content), 0o644)},
		Link{Path: d.Paths.NginxPanelEnabled(), Target: d.Paths.NginxPanelAvailable()}
}

func TestApplySiteEnablesTestsAndReloads(t *testing.T) {
	d, run := newDeps(t, nginxTest, reloadNginx)
	changes, link := panelSite(d, "server {}\n")
	if err := ApplySite(context.Background(), d, changes, link); err != nil {
		t.Fatalf("ApplySite: %v", err)
	}
	if target, err := os.Readlink(link.Path); err != nil || target != link.Target {
		t.Errorf("sites-enabled link = %q, %v; want %q", target, err, link.Target)
	}
	if b, err := os.ReadFile(link.Target); err != nil || string(b) != "server {}\n" {
		t.Errorf("vhost = %q, %v", b, err)
	}
	if got, want := commands(run), []string{line(nginxTest), line(reloadNginx)}; !slices.Equal(got, want) {
		t.Errorf("ran %q, want %q", got, want)
	}
}

// linkWatcher records, at each command it runs, whether the link exists.
type linkWatcher struct {
	sysexec.Runner
	link string
	seen []bool
}

func (w *linkWatcher) Run(ctx context.Context, c sysexec.Cmd) (sysexec.Result, error) {
	_, err := os.Lstat(w.link)
	w.seen = append(w.seen, err == nil)
	return w.Runner.Run(ctx, c)
}

func TestApplySiteRestoresLinkOnFailure(t *testing.T) {
	bad := nginxTest
	bad.Result = sysexec.Result{ExitCode: 1, Stderr: []byte(`nginx: [emerg] unknown directive "servr" in /etc/nginx/sites-enabled/zimam-panel.conf:1`)}
	d, run := newDeps(t, bad, nginxTest)
	changes, link := panelSite(d, "servr {}\n")
	watcher := &linkWatcher{Runner: run, link: link.Path}
	d.Run = watcher
	err := ApplySite(context.Background(), d, changes, link)
	var failed *configtx.TestFailed
	if !errors.As(err, &failed) || !strings.Contains(err.Error(), `unknown directive "servr"`) {
		t.Fatalf("ApplySite = %v, want a test failure with nginx's output", err)
	}
	for _, path := range []string{link.Path, link.Target} {
		if _, err := os.Lstat(path); !errors.Is(err, fs.ErrNotExist) {
			t.Errorf("%s is still there (Lstat: %v)", path, err)
		}
	}
	if got, want := commands(run), []string{line(nginxTest), line(nginxTest)}; !slices.Equal(got, want) {
		t.Errorf("ran %q, want the test, then the retest, and no reload", got)
	}
	// The test saw the new site enabled; the retest ran without the link,
	// which would otherwise dangle.
	if want := []bool{true, false}; !slices.Equal(watcher.seen, want) {
		t.Errorf("the link existed during the tests: %v, want %v", watcher.seen, want)
	}
}

func TestApplySiteKeepsAnExistingLink(t *testing.T) {
	bad := nginxTest
	bad.Result = sysexec.Result{ExitCode: 1, Stderr: []byte("nginx: [emerg] bad")}
	d, _ := newDeps(t, bad, nginxTest)
	changes, link := panelSite(d, "servr {}\n")
	if err := os.WriteFile(link.Target, []byte("server {}\n"), 0o644); err != nil {
		t.Fatal(err)
	}
	if err := os.Symlink(link.Target, link.Path); err != nil {
		t.Fatal(err)
	}
	if err := ApplySite(context.Background(), d, changes, link); err == nil {
		t.Fatal("ApplySite succeeded although nginx -t failed")
	}
	if target, err := os.Readlink(link.Path); err != nil || target != link.Target {
		t.Errorf("the existing link was changed: %q, %v", target, err)
	}
	if b, _ := os.ReadFile(link.Target); string(b) != "server {}\n" {
		t.Errorf("vhost = %q, want the previous one back", b)
	}
}

// A run that died after it enabled a new site leaves the link while its vhost
// is undone. When the next run's vhost fails too, the link goes with it: a
// link to nothing fails nginx -t for every site.
func TestApplySiteRemovesALinkToNothing(t *testing.T) {
	bad := nginxTest
	bad.Result = sysexec.Result{ExitCode: 1, Stderr: []byte("nginx: [emerg] bad")}
	d, run := newDeps(t, bad, nginxTest)
	changes, link := panelSite(d, "servr {}\n")
	if err := os.Symlink(link.Target, link.Path); err != nil {
		t.Fatal(err)
	}
	watcher := &linkWatcher{Runner: run, link: link.Path}
	d.Run = watcher
	if err := ApplySite(context.Background(), d, changes, link); err == nil {
		t.Fatal("ApplySite succeeded although nginx -t failed")
	}
	if want := []bool{true, false}; !slices.Equal(watcher.seen, want) {
		t.Errorf("the link existed during the tests: %v, want %v", watcher.seen, want)
	}
}

// Another site's link to a vhost that isn't there goes before the test, also
// when nothing is changed.
func TestApplySiteRemovesAnotherSitesLinkToNothing(t *testing.T) {
	d, run := newDeps(t, nginxTest, reloadNginx)
	link := d.Paths.NginxSiteEnabled("gone")
	if err := os.Symlink(d.Paths.NginxSiteAvailable("gone"), link); err != nil {
		t.Fatal(err)
	}
	watcher := &linkWatcher{Runner: run, link: link}
	d.Run = watcher
	if err := ApplySite(context.Background(), d, nil, Link{}); err != nil {
		t.Fatal(err)
	}
	if want := []bool{false, false}; !slices.Equal(watcher.seen, want) { // the test and the reload
		t.Errorf("the link existed: %v, want %v", watcher.seen, want)
	}
}

func TestApplySiteLeavesADisabledSiteDisabled(t *testing.T) {
	// The vhost exists but isn't enabled. After a failed test it is back
	// as it was, and so is sites-enabled: no link.
	bad := nginxTest
	bad.Result = sysexec.Result{ExitCode: 1, Stderr: []byte("nginx: [emerg] bad")}
	d, _ := newDeps(t, bad, nginxTest)
	changes, link := panelSite(d, "servr {}\n")
	if err := os.WriteFile(link.Target, []byte("server {}\n"), 0o644); err != nil {
		t.Fatal(err)
	}
	if err := ApplySite(context.Background(), d, changes, link); err == nil {
		t.Fatal("ApplySite succeeded although nginx -t failed")
	}
	if _, err := os.Lstat(link.Path); !errors.Is(err, fs.ErrNotExist) {
		t.Errorf("the site was left enabled (Lstat: %v)", err)
	}
	if b, _ := os.ReadFile(link.Target); string(b) != "server {}\n" {
		t.Errorf("vhost = %q, want the previous one back", b)
	}
}

func TestApplySiteRefusesForeignLink(t *testing.T) {
	d, run := newDeps(t, nginxTest, reloadNginx)
	changes, link := panelSite(d, "server {}\n")
	if err := os.Symlink("/etc/shadow", link.Path); err != nil {
		t.Fatal(err)
	}
	if err := ApplySite(context.Background(), d, changes, link); err == nil {
		t.Fatal("ApplySite replaced a link that points elsewhere")
	}
	if _, err := os.Lstat(link.Target); !errors.Is(err, fs.ErrNotExist) {
		t.Errorf("the vhost was written (Lstat: %v)", err)
	}
	if got := commands(run); len(got) != 0 {
		t.Errorf("ran %q", got)
	}
}

func TestReloadTakesTheLock(t *testing.T) {
	d, run := newDeps(t, reloadNginx)
	unlock, err := sysexec.Lock(context.Background(), d.Paths.ReloadLock())
	if err != nil {
		t.Fatal(err)
	}
	ctx, cancel := context.WithTimeout(context.Background(), 200*time.Millisecond)
	defer cancel()
	if err := Reload(ctx, d); !errors.Is(err, context.DeadlineExceeded) {
		t.Errorf("Reload with the lock held = %v, want it to wait", err)
	}
	if got := commands(run); len(got) != 0 {
		t.Errorf("ran %q while another process held the lock", got)
	}
	unlock()
	if err := Reload(context.Background(), d); err != nil {
		t.Fatalf("Reload: %v", err)
	}
	if got := commands(run); !slices.Equal(got, []string{line(reloadNginx)}) {
		t.Errorf("ran %q", got)
	}
}

// Only Zimam's own links to a vhost that isn't there go, and only once no one
// holds the reload lock: ApplySite makes the link before the vhost.
func TestRemoveDeadLinks(t *testing.T) {
	d, run := newDeps(t)
	enabled := filepath.Dir(d.Paths.NginxPanelEnabled())
	vhost := d.Paths.NginxSiteAvailable("shop")
	if err := os.WriteFile(vhost, nil, 0o644); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(filepath.Join(enabled, "zimam-file.conf"), nil, 0o644); err != nil {
		t.Fatal(err)
	}
	dead := d.Paths.NginxSiteEnabled("dead")
	for link, target := range map[string]string{
		d.Paths.NginxSiteEnabled("shop"): vhost,
		dead:                             d.Paths.NginxSiteAvailable("dead"),
		filepath.Join(enabled, "mine"):   filepath.Join(enabled, "not-there"),
	} {
		if err := os.Symlink(target, link); err != nil {
			t.Fatal(err)
		}
	}
	unlock, err := sysexec.Lock(context.Background(), d.Paths.ReloadLock())
	if err != nil {
		t.Fatal(err)
	}
	ctx, cancel := context.WithTimeout(context.Background(), 200*time.Millisecond)
	defer cancel()
	if removed, err := RemoveDeadLinks(ctx, d); !errors.Is(err, context.DeadlineExceeded) || len(removed) != 0 {
		t.Errorf("RemoveDeadLinks with the lock held = %q, %v; want it to wait", removed, err)
	}
	unlock()
	if removed, err := RemoveDeadLinks(context.Background(), d); err != nil || !slices.Equal(removed, []string{dead}) {
		t.Errorf("RemoveDeadLinks = %q, %v; want only %q", removed, err, dead)
	}
	var left []string
	entries, err := os.ReadDir(enabled)
	if err != nil {
		t.Fatal(err)
	}
	for _, e := range entries {
		left = append(left, e.Name())
	}
	if want := []string{"mine", "zimam-file.conf", "zimam-shop.conf"}; !slices.Equal(left, want) {
		t.Errorf("sites-enabled holds %q, want %q", left, want)
	}
	if got := commands(run); len(got) != 0 {
		t.Errorf("ran %q", got)
	}
}

// DisableSite takes the site out of sites-enabled, tests and reloads; a
// vhost Nginx no longer includes needs no test of its own.
func TestDisableSiteRemovesLinkThenReloads(t *testing.T) {
	d, run := newDeps(t, nginxTest, reloadNginx)
	changes, link := panelSite(d, "server {}\n")
	if err := os.WriteFile(link.Target, changes[0].Content, 0o644); err != nil {
		t.Fatal(err)
	}
	if err := os.Symlink(link.Target, link.Path); err != nil {
		t.Fatal(err)
	}
	if err := DisableSite(context.Background(), d, link); err != nil {
		t.Fatalf("DisableSite: %v", err)
	}
	if _, err := os.Lstat(link.Path); !errors.Is(err, fs.ErrNotExist) {
		t.Errorf("the link is still there: %v", err)
	}
	if got, want := commands(run), []string{line(nginxTest), line(reloadNginx)}; !slices.Equal(got, want) {
		t.Errorf("ran %q, want %q", got, want)
	}
	// Run again with nothing left, it changes nothing.
	if err := DisableSite(context.Background(), d, link); err != nil || len(run.Calls()) != 2 {
		t.Errorf("a second DisableSite = %v, ran %q", err, commands(run))
	}
}

// When Nginx fails its test without the site, the link comes back, so
// Nginx stays as it was.
func TestDisableSiteRestoresLinkOnFailure(t *testing.T) {
	failing := nginxTest
	failing.Result = sysexec.Result{ExitCode: 1, Stderr: []byte("nginx: [emerg] host not found")}
	d, _ := newDeps(t, failing)
	_, link := panelSite(d, "")
	if err := os.WriteFile(link.Target, []byte("server {}\n"), 0o644); err != nil {
		t.Fatal(err)
	}
	if err := os.Symlink(link.Target, link.Path); err != nil {
		t.Fatal(err)
	}
	err := DisableSite(context.Background(), d, link)
	if err == nil || !strings.Contains(err.Error(), "host not found") {
		t.Fatalf("DisableSite = %v, want nginx -t's output", err)
	}
	if target, err := os.Readlink(link.Path); err != nil || target != link.Target {
		t.Errorf("the link wasn't restored: %q, %v", target, err)
	}
}
