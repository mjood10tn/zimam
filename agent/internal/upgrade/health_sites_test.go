package upgrade

import (
	"context"
	"errors"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/audit"
	"github.com/mjood10tn/zimam/agent/internal/helper"
	"github.com/mjood10tn/zimam/agent/internal/maintenance"
	"github.com/mjood10tn/zimam/agent/internal/sites"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
)

// siteHomes lists and deletes in a site's real folder, as the helper does.
type siteHomes struct{}

func (siteHomes) List(_ context.Context, a helper.Account, dir string) (helper.Listing, error) {
	_, err := os.ReadDir(filepath.Join(a.Home, dir))
	return helper.Listing{}, err
}

func (siteHomes) RemoveTree(_ context.Context, a helper.Account, name string) error {
	return os.RemoveAll(filepath.Join(a.Home, name))
}

type noJobs struct{}

func (noJobs) Reconcile(context.Context) (int, error) { return 0, nil }

// maintains makes the health check's `systemctl start
// zimam-maintenance.service` a real maintenance run, whose failure is the
// unit's, and gives the server a site named shop. logrotate fails over the
// site's rules while its logs/ can't be read, as the real one does.
func (w *world) maintains() (logs string) {
	w.t.Helper()
	if err := sites.Save(w.p, sites.State{Name: "shop", Domain: "shop.example.com", Type: contract.SiteStatic, TemplateVersion: 1, Security: sites.DefaultSecurity()}); err != nil {
		w.t.Fatal(err)
	}
	logs = w.p.SiteHomeLogsDir("shop")
	for _, dir := range []string{logs, w.p.LogrotateDir(), w.p.LogDir()} {
		if err := os.MkdirAll(dir, 0o755); err != nil {
			w.t.Fatal(err)
		}
	}
	writeFile(w.t, w.p.SiteLogrotateConf("shop"), "# rules\n", 0o644)
	homes := maintenance.Homes{Helper: siteHomes{}, Lookup: func(name string) (helper.Account, error) {
		return helper.Account{Name: name, Home: filepath.Join(w.p.Root, "home", name)}, nil
	}}
	const start = "/usr/bin/systemctl start zimam-maintenance.service"
	w.run.fail = func(ctx context.Context, c sysexec.Cmd) error {
		var err error
		switch {
		case argv(c) == start:
			err = maintenance.Run(ctx, w.d.Deps, noJobs{}, homes, audit.Writer{Paths: w.p}, nil)
		case strings.HasSuffix(argv(c), w.p.SiteLogrotateConf("shop")):
			_, err = os.ReadDir(logs)
			if errors.Is(err, os.ErrNotExist) {
				err = nil
			}
		}
		if err != nil {
			return &sysexec.ExitError{Path: c.Path, Code: 1, Stderr: []byte(err.Error())}
		}
		return nil
	}
	w.health = func(ctx context.Context, _ string) error {
		_, err := w.run.Run(ctx, sysexec.Cmd{Path: "/usr/bin/systemctl", Args: []string{"start", "zimam-maintenance.service"}})
		return err
	}
	return logs
}

// The health check starts maintenance, which works in every site's logs/. A
// site's user owns that folder, and what it does there must not send an
// upgrade or a rollback back.
func TestSiteLogsFolderDoesNotFailTheHealthCheck(t *testing.T) {
	for name, damage := range map[string]func(logs string) error{
		"mode 000": func(logs string) error { return os.Chmod(logs, 0) },
		"a regular file": func(logs string) error {
			return errors.Join(os.Remove(logs), os.WriteFile(logs, nil, 0o644))
		},
	} {
		t.Run(name, func(t *testing.T) {
			if name == "mode 000" && os.Geteuid() == 0 {
				t.Skip("root ignores directory modes")
			}
			w := newWorld(t)
			logs := w.maintains()
			if err := damage(logs); err != nil {
				t.Fatal(err)
			}
			t.Cleanup(func() { os.Chmod(logs, 0o755) }) // so TempDir can go
			w.mustUpgrade()
			if got := w.state().Installed.Version; got != to {
				t.Errorf("release %s installed after the upgrade, want %s", got, to)
			}
			w.d.Running = to
			if _, err := w.rollback(); err != nil {
				t.Fatalf("rollback: %v\n%s", err, w.logs)
			}
			if got := w.state().Installed.Version; got != from {
				t.Errorf("release %s installed after the rollback, want %s", got, from)
			}
			if !strings.Contains(w.logs.String(), "Site shop's logs: ") || !strings.Contains(w.logs.String(), "Rotating logs over ") {
				t.Errorf("maintenance didn't log what failed in the site's home:\n%s", w.logs)
			}
		})
	}
}

// Zimam's own rotation rules failing is the new release's fault, so the
// health check still fails on it.
func TestOwnRotationFailureFailsTheHealthCheck(t *testing.T) {
	w := newWorld(t)
	w.maintains()
	site := w.run.fail
	w.run.fail = func(ctx context.Context, c sysexec.Cmd) error {
		if strings.HasSuffix(argv(c), w.p.OwnLogrotateConf()) {
			return &sysexec.ExitError{Path: c.Path, Code: 1, Stderr: []byte("error: bad rules")}
		}
		return site(ctx, c)
	}
	_, err := w.upgrade()
	wantStep(t, err, "health")
	w.unchanged()
}
