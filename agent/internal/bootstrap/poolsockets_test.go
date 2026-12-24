package bootstrap

import (
	"context"
	"errors"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"testing"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/sites"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
	"github.com/mjood10tn/zimam/agent/internal/templates"
)

// socketRun is a repair's run on a server whose sites all run at the current
// template version. Every file belongs to the test's user, which isn't root
// to this run, so each socket looks like one its site's user still owns.
func socketRun(t *testing.T, versions map[contract.SiteName]contract.PHPVersion) (*world, *run) {
	t.Helper()
	w := installedWithSites(t, templates.Version, "static")
	for name, v := range versions {
		if err := sites.Save(w.p, sites.State{Name: name, Domain: contract.Domain(string(name) + ".example.com"), Type: contract.SitePHP, PHPVersion: v, TemplateVersion: templates.Version, Security: sites.DefaultSecurity()}); err != nil {
			t.Fatal(err)
		}
		mustMkdir(t, w.p.PHPPoolDir(v))
		mustWrite(t, w.p.PHPPool(v, name), "[zimam-"+string(name)+"]\nlisten.owner = root\n")
		mustMkdir(t, filepath.Dir(w.p.PHPSocket(name, v)))
		mustWrite(t, w.p.PHPSocket(name, v), "")
	}
	b := *w.b
	b.IDs.RootUID = os.Getuid() + 1
	return w, &run{Bootstrap: &b}
}

// commandsSince are the commands run from the n-th on, as "path args...".
func (w *world) commandsSince(n int) []string {
	var out []string
	for _, c := range w.sys.commands()[n:] {
		out = append(out, argv(c))
	}
	return out
}

// PHP-FPM keeps its open sockets across a reload, so a socket made before its
// pool said root still belongs to the site's user. The repair restarts each
// such version once, whatever the site's template version.
func TestPoolSocketsRestartsOnlyStaleVersions(t *testing.T) {
	w, r := socketRun(t, map[contract.SiteName]contract.PHPVersion{"blog": "8.4", "shop": "8.4", "news": "8.3", "wiki": "8.5"})
	mustWrite(t, w.p.PHPPool("8.3", "news"), "[zimam-news]\nlisten.owner = s_news\n") // not re-rendered yet
	if err := os.Remove(w.p.PHPSocket("wiki", "8.5")); err != nil {                   // its FPM isn't running
		t.Fatal(err)
	}
	ctx := context.Background()
	if done, err := r.poolSocketsDone(ctx); err != nil || done {
		t.Fatalf("Done = %v, %v; want work to do", done, err)
	}
	n := len(w.sys.commands())
	if err := r.poolSocketsApply(ctx); err != nil {
		t.Fatal(err)
	}
	if got, want := w.commandsSince(n), []string{"/usr/sbin/php-fpm8.4 -t", "/usr/bin/systemctl try-restart php8.4-fpm"}; !slices.Equal(got, want) {
		t.Errorf("ran %q, want %q", got, want)
	}
	r.IDs.RootUID = os.Getuid() // the restart made the sockets root's
	if done, err := r.poolSocketsDone(ctx); err != nil || !done {
		t.Errorf("Done = %v, %v with every socket root's; want done", done, err)
	}
}

// A config PHP-FPM refuses would keep it down after a restart, so it goes on
// as it is, and the repair goes on too. A restart that fails takes sites
// down, so the repair fails.
func TestPoolSocketsFailures(t *testing.T) {
	w, r := socketRun(t, map[contract.SiteName]contract.PHPVersion{"shop": "8.4", "blog": "8.5"})
	broken := ""
	w.sys.fail = func(c sysexec.Cmd) error {
		if argv(c) == broken {
			return &sysexec.ExitError{Path: c.Path, Code: 1, Stderr: []byte("failed")}
		}
		return nil
	}
	broken = "/usr/sbin/php-fpm8.4 -t"
	n := len(w.sys.commands())
	if err := r.poolSocketsApply(context.Background()); err != nil {
		t.Fatalf("a refused config failed the repair: %v", err)
	}
	if got := w.commandsSince(n); slices.Contains(got, "/usr/bin/systemctl try-restart php8.4-fpm") || !slices.Contains(got, "/usr/bin/systemctl try-restart php8.5-fpm") {
		t.Errorf("ran %q, want only PHP 8.5's FPM restarted", got)
	}
	broken = "/usr/bin/systemctl try-restart php8.4-fpm"
	var exit *sysexec.ExitError
	if err := r.poolSocketsApply(context.Background()); !errors.As(err, &exit) || !strings.Contains(err.Error(), "8.4") {
		t.Errorf("poolSocketsApply = %v, want PHP 8.4's failed restart", err)
	}
}
