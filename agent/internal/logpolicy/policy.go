// Package logpolicy writes the log rotation rules and the journal's limits
// (design §11.3, §11.4).
package logpolicy

import (
	"bytes"
	"context"
	"errors"
	"fmt"
	"io/fs"
	"os"
	"path/filepath"
	"time"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/configtx"
	"github.com/mjood10tn/zimam/agent/internal/paths"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
	"github.com/mjood10tn/zimam/agent/internal/templates"
)

const (
	logrotate = "/usr/sbin/logrotate"
	systemctl = "/usr/bin/systemctl"
)

// Policy is the log policy (§11.4). The rules rotate by RetentionDays;
// zimam-agent maintenance enforces SiteCapBytes.
type Policy struct {
	RetentionDays      contract.RetentionDays
	AuditRetentionDays contract.AuditRetentionDays // the audit log's own (D24)
	SiteCapBytes       contract.SiteCapBytes
}

// Site is what a site's rotation rules are rendered from: a laravel site's
// also rotate the logs in its shared storage (R02-D8).
type Site struct {
	Name contract.SiteName
	Type contract.SiteType
}

func (s Site) validate() error {
	if err := s.Name.Validate(); err != nil {
		return fmt.Errorf("site %q %v", s.Name, err)
	}
	if err := s.Type.Validate(); err != nil {
		return fmt.Errorf("site %s's type %v", s.Name, err)
	}
	return nil
}

func (s Site) logs(days contract.RetentionDays) templates.SiteLogs {
	return templates.SiteLogs{Name: s.Name, RetentionDays: days, Laravel: s.Type == contract.SiteLaravel}
}

// Apply renders /etc/zimam/logrotate.conf, Zimam's own rules, one rules file
// per site and the journald drop-in, tests each rules file with logrotate -d,
// then restarts journald. logrotate.conf isn't tested: it only includes the
// others, for someone who runs logrotate by hand, and through it every site's
// home would decide the test.
func Apply(ctx context.Context, d sysexec.Deps, p Policy, sites []Site) error {
	if err := p.RetentionDays.Validate(); err != nil {
		return fmt.Errorf("log retention %v", err)
	}
	if err := p.AuditRetentionDays.Validate(); err != nil {
		return fmt.Errorf("audit log retention %v", err)
	}
	if err := p.SiteCapBytes.Validate(); err != nil {
		return fmt.Errorf("site log cap %v", err)
	}
	for _, s := range sites {
		if err := s.validate(); err != nil {
			return err
		}
	}
	type file struct {
		path, tmpl string
		data       any
	}
	policy := templates.LogPolicy{RetentionDays: p.RetentionDays, AuditRetentionDays: p.AuditRetentionDays}
	files := []file{
		{d.Paths.LogrotateConf(), "logrotate/zimam.conf", nil},
		{d.Paths.OwnLogrotateConf(), "logrotate/zimam-own.conf", policy},
		{d.Paths.JournaldDropIn(), "journald/50-zimam.conf", policy},
	}
	for _, s := range sites {
		files = append(files, file{d.Paths.SiteLogrotateConf(s.Name), "logrotate/site.conf", s.logs(p.RetentionDays)})
	}
	var changes []configtx.Change
	for _, f := range files {
		content, err := templates.Render(f.tmpl, f.data)
		if err != nil {
			return err
		}
		if err := os.MkdirAll(filepath.Dir(f.path), 0o755); err != nil {
			return err
		}
		changes = append(changes, configtx.RootFile(f.path, content, 0o644))
	}
	d.Logf("Writing the log rules (%d days) for %d sites, then running logrotate -d", p.RetentionDays, len(sites))
	err := configtx.Apply(ctx, changes, func(ctx context.Context) error {
		if err := testRules(ctx, d, d.Paths.OwnLogrotateConf()); err != nil {
			return err
		}
		for _, s := range sites {
			if err := testSite(ctx, d, s.Name); err != nil {
				return err
			}
		}
		return nil
	})
	if err != nil {
		return err
	}
	d.Logf("Restarting journald")
	_, err = d.Run.Run(ctx, sysexec.Cmd{Path: systemctl, Args: []string{"restart", "systemd-journald"}})
	return err
}

// ApplySite writes one site's rotation rules and tests them alone with
// logrotate -d, for a new site (§9.2 step 6); Apply re-renders every site's
// when the policy changes. Rules already as rendered are left alone, so a retry
// changes nothing.
func ApplySite(ctx context.Context, d sysexec.Deps, name contract.SiteName, typ contract.SiteType, days contract.RetentionDays) error {
	site := Site{Name: name, Type: typ}
	if err := site.validate(); err != nil {
		return err
	}
	if err := days.Validate(); err != nil {
		return fmt.Errorf("log retention %v", err)
	}
	content, err := templates.Render("logrotate/site.conf", site.logs(days))
	if err != nil {
		return err
	}
	path := d.Paths.SiteLogrotateConf(name)
	if old, err := os.ReadFile(path); err == nil && bytes.Equal(old, content) {
		return nil
	}
	if err := os.MkdirAll(filepath.Dir(path), 0o755); err != nil {
		return err
	}
	d.Logf("Writing %s's log rules (%d days), then running logrotate -d", name, days)
	return configtx.Apply(ctx, []configtx.Change{configtx.RootFile(path, content, 0o644)}, func(ctx context.Context) error {
		return testSite(ctx, d, name)
	})
}

// testRules runs logrotate -d over one rules file.
func testRules(ctx context.Context, d sysexec.Deps, file string) error {
	return configtx.RunTest(ctx, d.Run, sysexec.Cmd{Path: logrotate, Args: []string{"-d", "--state", d.Paths.LogrotateState(), file}})
}

// testSite tests one site's rules, on a copy whose home doesn't exist.
// logrotate -d also reads the log folders the rules name, as the site's user,
// who can make that fail or take long. In the copy only the rules themselves
// decide, and missingok covers the folders that aren't there. The copy has
// the ending logrotate.conf ignores.
func testSite(ctx context.Context, d sysexec.Deps, name contract.SiteName) error {
	path := d.Paths.SiteLogrotateConf(name)
	rules, err := os.ReadFile(path)
	if errors.Is(err, fs.ErrNotExist) {
		return nil // a new site's rules, undone
	}
	if err != nil {
		return err
	}
	tmp := path + ".zimam-tmp"
	defer os.Remove(tmp)
	rules = bytes.ReplaceAll(rules, []byte("/home/s_"+string(name)+"/"), []byte("/nonexistent/"))
	if err := os.WriteFile(tmp, rules, 0o600); err != nil {
		return err
	}
	return testRules(ctx, d, tmp)
}

// lockWait bounds how long a writer waits for the logrotate lock.
var lockWait = 10 * time.Minute

// WithLock runs fn holding the logrotate lock, which every writer of
// logrotate rules takes (§5.9, R01-D6). It waits at most lockWait, and no
// longer than ctx lasts. A caller loads whatever it renders from inside
// fn, so what it writes is never staler than the last writer.
// The lock isn't re-entrant: fn must not call WithLock again.
func WithLock(ctx context.Context, p paths.Paths, fn func() error) error {
	if err := os.MkdirAll(p.LocksDir(), 0o700); err != nil {
		return err
	}
	ctx, cancel := context.WithTimeout(ctx, lockWait)
	defer cancel()
	unlock, err := sysexec.Lock(ctx, p.LogrotateLock())
	if err != nil {
		return fmt.Errorf("waiting for the logrotate lock: %w", err)
	}
	defer unlock()
	return fn()
}
