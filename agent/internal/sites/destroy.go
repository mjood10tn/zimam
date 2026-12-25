package sites

import (
	"context"
	"errors"
	"fmt"
	"io/fs"
	"os"
	"os/user"
	"path/filepath"
	"strings"
	"time"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/helper"
	"github.com/mjood10tn/zimam/agent/internal/logpolicy"
	"github.com/mjood10tn/zimam/agent/internal/nginx"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
	"github.com/mjood10tn/zimam/agent/internal/systemd"
)

const (
	pkill    = "/usr/bin/pkill"
	pgrep    = "/usr/bin/pgrep"
	userdel  = "/usr/sbin/userdel"
	groupdel = "/usr/sbin/groupdel"
	certbot  = "/usr/bin/certbot"
)

// processWait is how long killAll may take in all, and processQuiet how
// long pgrep must find nothing before the site user counts as stopped
// (R07-D13). Variables, so tests can shorten them.
var (
	processWait  = 30 * time.Second
	processQuiet = 2 * time.Second
)

// CheckDestroy is site.destroy's precheck: not_found for a site with
// nothing on the server. A site whose provisioning failed has no state
// file yet but can still be destroyed (§9.2), so any of its traces counts.
func CheckDestroy(d sysexec.Deps, lookup Lookup, name contract.SiteName) error {
	found, err := siteTraces(d, lookup, name)
	if err != nil {
		return err
	}
	if !found {
		return &contract.AgentError{Code: contract.ErrNotFound, Message: fmt.Sprintf("Site %s doesn't exist.", name)}
	}
	return nil
}

func siteTraces(d sysexec.Deps, lookup Lookup, name contract.SiteName) (bool, error) {
	p := d.Paths
	for _, path := range []string{
		p.SiteState(name), p.SiteHome(name), p.NginxSiteEnabled(name), p.NginxSiteAvailable(name), p.SiteNginxDir(name),
		p.SiteLogDir(name), p.SiteLogrotateConf(name), p.LetsEncryptCert(CertName(name)), p.CertRecord(string(name)),
	} {
		if exists(path) {
			return true, nil
		}
	}
	for _, r := range contract.PHPAllowlist {
		if exists(p.PHPPool(r.Version, name)) {
			return true, nil
		}
	}
	username := "s_" + string(name)
	if _, err := lookup(username); err == nil {
		return true, nil
	} else if !errors.As(err, new(user.UnknownUserError)) {
		return false, err
	}
	return groupExists(p.EtcGroup(), username)
}

// Destroy removes a site in §9.8's order: Nginx stops serving it, its pools
// go, its user's processes are killed, the helper empties its home as the
// site user, and root removes the empty home, the site's logs, Nginx
// directory, log rules, certificate, user, group and, last, its state file.
// Each step skips what is already gone, so a failed destroy is finished by
// running it again.
func Destroy(ctx context.Context, d sysexec.Deps, h Helper, lookup Lookup, name contract.SiteName) (contract.SiteNameResult, error) {
	if err := name.Validate(); err != nil {
		return contract.SiteNameResult{}, fmt.Errorf("site %q %v", name, err)
	}
	p := d.Paths
	username := "s_" + string(name)

	// Step 1: Nginx.
	if err := nginx.DisableSite(ctx, d, nginx.Link{Path: p.NginxSiteEnabled(name), Target: p.NginxSiteAvailable(name)}); err != nil {
		return contract.SiteNameResult{}, err
	}
	if err := removeFile(p.NginxSiteAvailable(name)); err != nil {
		return contract.SiteNameResult{}, err
	}

	// Step 2: every pool the site has, and the version the state file names
	// even without one, so a rerun still stops an FPM left with no pool.
	versions := map[contract.PHPVersion]bool{}
	if st, err := Load(p, name); err == nil && st.Type.RunsPHP() {
		versions[st.PHPVersion] = true
	} else if err != nil && !errors.Is(err, fs.ErrNotExist) {
		return contract.SiteNameResult{}, err
	}
	for _, r := range contract.PHPAllowlist {
		if versions[r.Version] || exists(p.PHPPool(r.Version, name)) {
			if err := removePool(ctx, d, name, r.Version, 0); err != nil {
				return contract.SiteNameResult{}, err
			}
		}
	}

	// Step 2b: the site's worker units and target go while the user still
	// exists (R04-D4): stopped first, so systemd restarts nothing during the
	// kill, and a unit left naming a deleted user would only fail (spike).
	if err := systemd.RemoveSiteUnits(ctx, d, name); err != nil {
		return contract.SiteNameResult{}, err
	}

	// Step 2c: the cron file goes with them, and before userdel: one line
	// naming a missing user makes cron ignore the whole file (spike, R04-D5).
	// Cron needs no reload to notice.
	if err := removeFile(p.CronDFile(name)); err != nil {
		return contract.SiteNameResult{}, err
	}

	a, err := lookup(username)
	userExists := err == nil
	if err != nil && !errors.As(err, new(user.UnknownUserError)) {
		return contract.SiteNameResult{}, err
	}
	if userExists {
		// Step 3: nothing of the site user may run while its home goes. Its
		// cron and at jobs go first, so cron can't start a process after
		// the kill that makes userdel fail, and none runs as whoever gets
		// this uid.
		if err := removeSchedules(ctx, d, username); err != nil {
			return contract.SiteNameResult{}, err
		}
		if err := killAll(ctx, d, username); err != nil {
			return contract.SiteNameResult{}, err
		}
		// Step 4: the helper empties the home as the site user, inside an
		// os.Root, so a symlink planted there leads nowhere outside it.
		if exists(p.SiteHome(name)) {
			d.Logf("Removing everything in %s's home", name)
			if err := h.RemoveTree(ctx, a, "."); err != nil {
				return contract.SiteNameResult{}, err
			}
		}
	}

	// Step 5, as root.
	if err := removeHome(p.SiteHome(name)); err != nil {
		return contract.SiteNameResult{}, err
	}
	for _, dir := range []string{p.SiteLogDir(name), p.SiteNginxDir(name)} {
		if err := os.RemoveAll(dir); err != nil {
			return contract.SiteNameResult{}, err
		}
	}
	// Now the log is gone, the jail drops it. Not before: until the state
	// file goes, another job's sync still lists this site and would add the
	// log again, while it exists. With the file gone nobody adds it, and
	// while the jail still lists it a sync keeps it, so every order ends with
	// it dropped (see fail2ban.SyncSiteLogs).
	SyncFail2banLogs(ctx, d, name)
	// From the site's log rules to its state file, the logrotate lock is
	// held: a policy job that ran in between would find the state file, and
	// write and test the site's rules again. They run logrotate as the site's
	// user, so once that user is deleted the test fails, and the whole policy
	// job with it. Nothing in here takes the lock again.
	err = logpolicy.WithLock(ctx, p, func() error {
		for _, file := range []string{p.SiteLogrotateConf(name), p.SiteLogrotateState(name)} {
			if err := removeFile(file); err != nil {
				return err
			}
		}
		if exists(p.LetsEncryptCert(CertName(name))) {
			d.Logf("Deleting %s's certificate", name)
			if _, err := d.Run.Run(ctx, sysexec.Cmd{Path: certbot, Args: []string{"delete", "--cert-name", CertName(name), "--non-interactive"}}); err != nil {
				return err
			}
		}
		if err := removeFile(p.CertRecord(string(name))); err != nil {
			return err
		}
		if userExists {
			d.Logf("Deleting the user %s", username)
			if _, err := d.Run.Run(ctx, sysexec.Cmd{Path: userdel, Args: []string{username}}); err != nil {
				return err
			}
		}
		// userdel removes the user's own group when nobody else is in it;
		// with www-data in it, the group is left for groupdel.
		if ok, err := groupExists(p.EtcGroup(), username); err != nil {
			return err
		} else if ok {
			if _, err := d.Run.Run(ctx, sysexec.Cmd{Path: groupdel, Args: []string{username}}); err != nil {
				return err
			}
		}
		return removeFile(p.SiteState(name))
	})
	if err != nil {
		return contract.SiteNameResult{}, err
	}
	d.Logf("Site %s is deleted", name)
	return contract.SiteNameResult{Name: name}, nil
}

// killAll sends SIGKILL to every process of username, and again whenever
// pgrep finds one, until pgrep has found none for processQuiet: a process
// that forks during pkill outlives a single pass. pkill and pgrep exit 1
// when nothing matches. -u matches the effective uid and -U the real one,
// which is all a setuid program keeps of the user who started it, and userdel
// refuses for either. They are separate runs: in one, both would have to match.
func killAll(ctx context.Context, d sysexec.Deps, username string) error {
	d.Logf("Stopping every process of %s", username)
	uidFlags := []string{"-u", "-U"}
	kill := func() error {
		for _, flag := range uidFlags {
			if _, err := d.Run.Run(ctx, sysexec.Cmd{Path: pkill, Args: []string{"-KILL", flag, username}}); err != nil && !exitCode(err, 1) {
				return err
			}
		}
		return nil
	}
	// find answers nil for a process that is left, and exit code 1 for none.
	find := func() (err error) {
		for _, flag := range uidFlags {
			if _, err = d.Run.Run(ctx, sysexec.Cmd{Path: pgrep, Args: []string{flag, username}}); !exitCode(err, 1) {
				return err
			}
		}
		return err
	}
	if err := kill(); err != nil {
		return err
	}
	deadline := time.Now().Add(processWait)
	var quiet time.Time // since when pgrep has found nothing
	for {
		err := find()
		switch {
		case exitCode(err, 1):
			if quiet.IsZero() {
				quiet = time.Now()
			}
			if time.Since(quiet) >= processQuiet {
				return nil
			}
		case err != nil:
			return err
		case time.Now().After(deadline):
			return fmt.Errorf("processes of %s were still running %s after SIGKILL", username, processWait)
		default:
			quiet = time.Time{}
			if err := kill(); err != nil {
				return err
			}
		}
		select {
		case <-ctx.Done():
			return ctx.Err()
		case <-time.After(100 * time.Millisecond):
		}
	}
}

func exitCode(err error, code int) bool {
	var exit *sysexec.ExitError
	return errors.As(err, &exit) && exit.Code == code
}

// removeHome removes the emptied home. rmdir refuses one with anything
// left in it, and the job fails rather than root deleting inside it.
func removeHome(path string) error {
	fi, err := os.Lstat(path)
	switch {
	case errors.Is(err, fs.ErrNotExist):
		return nil
	case err != nil:
		return err
	case !fi.IsDir():
		return fmt.Errorf("%s isn't a directory, so it isn't removed", path)
	}
	if err := os.Remove(path); err != nil {
		names, _ := os.ReadDir(path)
		if len(names) > 0 {
			return fmt.Errorf("%s isn't empty after the helper emptied it (%s is left), so it isn't removed", path, filepath.Join(path, names[0].Name()))
		}
		return err
	}
	return nil
}

func removeFile(path string) error {
	if err := os.Remove(path); err != nil && !errors.Is(err, fs.ErrNotExist) {
		return err
	}
	return nil
}

// groupExists reports whether /etc/group has a line for group.
func groupExists(path, group string) (bool, error) {
	data, err := os.ReadFile(path)
	if errors.Is(err, fs.ErrNotExist) {
		return false, nil
	}
	if err != nil {
		return false, err
	}
	for line := range strings.Lines(string(data)) {
		if strings.HasPrefix(line, group+":") {
			return true, nil
		}
	}
	return false, nil
}

var _ Helper = (*helper.Client)(nil)

const (
	atq  = "/usr/bin/atq"
	atrm = "/usr/bin/atrm"
)

// removeSchedules removes username's crontab and at jobs, each only when its
// program is installed. It runs while the user still exists: atq names no
// owner for a deleted user's jobs. The crontab is deleted from cron's spool
// directly, not with crontab -r -u, which refuses a user /etc/cron.allow
// doesn't list (OQ1), so every site user since v0.4.0, though one may still
// have a crontab from before. Cron notices the spool directory change on its
// next minute.
func removeSchedules(ctx context.Context, d sysexec.Deps, username string) error {
	if exists(d.Paths.Crontab()) {
		spool := d.Paths.CrontabSpool(username)
		if err := os.Remove(spool); err == nil {
			d.Logf("Removed the crontab of %s", username)
		} else if !errors.Is(err, fs.ErrNotExist) {
			return fmt.Errorf("removing the crontab of %s: %w", username, err)
		}
	}
	if exists(d.Paths.Atq()) {
		res, err := d.Run.Run(ctx, sysexec.Cmd{Path: atq})
		if err != nil {
			return err
		}
		ids := atJobsOf(string(res.Stdout), username)
		if len(ids) > 0 {
			d.Logf("Removing %d at job(s) of %s", len(ids), username)
			if _, err := d.Run.Run(ctx, sysexec.Cmd{Path: atrm, Args: ids}); err != nil {
				return err
			}
		}
	}
	return nil
}

// atJobsOf picks the ids of username's jobs out of atq's output, one job a
// line: "<id>\t<date> <queue> <user>". The user is the whole last field, so
// s_shop doesn't take s_shop2's jobs.
func atJobsOf(out, username string) []string {
	var ids []string
	for line := range strings.Lines(out) {
		id, rest, ok := strings.Cut(strings.TrimSpace(line), "\t")
		f := strings.Fields(rest)
		if ok && id != "" && len(f) > 0 && f[len(f)-1] == username {
			ids = append(ids, id)
		}
	}
	return ids
}
