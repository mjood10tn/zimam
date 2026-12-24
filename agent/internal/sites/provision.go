package sites

import (
	"bytes"
	"context"
	"crypto/rand"
	"encoding/base64"
	"errors"
	"fmt"
	"io"
	"io/fs"
	"os"
	"os/user"
	"slices"
	"strings"
	"time"

	"golang.org/x/sys/unix"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/config"
	"github.com/mjood10tn/zimam/agent/internal/configtx"
	"github.com/mjood10tn/zimam/agent/internal/helper"
	"github.com/mjood10tn/zimam/agent/internal/logpolicy"
	"github.com/mjood10tn/zimam/agent/internal/nginx"
	"github.com/mjood10tn/zimam/agent/internal/paths"
	"github.com/mjood10tn/zimam/agent/internal/php"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
	"github.com/mjood10tn/zimam/agent/internal/systemd"
	"github.com/mjood10tn/zimam/agent/internal/templates"
)

const (
	useradd   = "/usr/sbin/useradd"
	usermod   = "/usr/sbin/usermod"
	systemctl = "/usr/bin/systemctl"
)

// Helper is what provisioning and destroying need of the site-user helper:
// root never opens a path inside a site's home (§5.6). *helper.Client is
// the real one.
type Helper interface {
	Mkdir(ctx context.Context, a helper.Account, name string, mode fs.FileMode) error
	Write(ctx context.Context, a helper.Account, name string, mode fs.FileMode, content io.Reader) error
	Stat(ctx context.Context, a helper.Account, name string) (helper.FileInfo, error)
	SymlinkSwap(ctx context.Context, a helper.Account, link, target string) error
	RemoveTree(ctx context.Context, a helper.Account, name string) error
}

// Lookup finds the account the helper runs as; helper.LookupAccount is the
// real one. An account that doesn't exist yet is a user.UnknownUserError.
type Lookup func(username string) (helper.Account, error)

// Check is site.provision's precheck (§9.2). It answers not_found for a PHP
// version that isn't installed and validation_failed for one past its end
// of support. It answers conflict for the panel's domain, for a domain
// another site has, and for a site that exists with another domain, type
// or PHP version: provisioning again is a retry, never a change. agent.json
// and the state files are read on every call.
func Check(d sysexec.Deps, p contract.SiteProvisionParams) error {
	if p.Type.RunsPHP() {
		if err := checkPHP(d, p.PHPVersion); err != nil {
			return err
		}
	}
	cfg, err := config.Load(d.Paths)
	if err != nil {
		return err
	}
	for _, n := range certNames(p.Domain, p.Aliases) {
		if n == cfg.PanelDomain {
			return conflict("%s is the panel's own domain.", n)
		}
	}
	return checkTaken(d, p)
}

// checkTaken answers conflict for a domain another site has and for a site
// that exists with other settings.
func checkTaken(d sysexec.Deps, p contract.SiteProvisionParams) error {
	all, err := All(d.Paths)
	if err != nil {
		return err
	}
	for _, st := range all {
		switch {
		case st.Name == p.Name && (st.Domain != p.Domain || st.Type != p.Type || st.PHPVersion != p.PHPVersion):
			return conflict("Site %s already exists with other settings. Its domain and PHP version change through their own actions.", p.Name)
		case st.Name != p.Name:
			if n, ok := st.holds(certNames(p.Domain, p.Aliases)); ok {
				return conflict("Site %s already uses %s.", st.Name, n)
			}
		}
	}
	return nil
}

// certNames is a site's main domain followed by its extra domains: the names
// on its certificate.
func certNames(domain contract.Domain, aliases []contract.Domain) []contract.Domain {
	return append([]contract.Domain{domain}, aliases...)
}

// holds reports the first of names the site answers on, as its main domain
// or an extra one.
func (s State) holds(names []contract.Domain) (contract.Domain, bool) {
	for _, n := range names {
		if n == s.Domain || slices.Contains(s.Aliases, n) {
			return n, true
		}
	}
	return "", false
}

// NameInUse reports the site other than except that answers on name, as its
// main domain or an extra one.
func NameInUse(p paths.Paths, except contract.SiteName, name contract.Domain) (contract.SiteName, bool, error) {
	all, err := All(p)
	if err != nil {
		return "", false, err
	}
	for _, st := range all {
		if _, ok := st.holds([]contract.Domain{name}); ok && st.Name != except {
			return st.Name, true, nil
		}
	}
	return "", false, nil
}

func checkPHP(d sysexec.Deps, v contract.PHPVersion) error {
	if err := checkPHPInstalled(d, v); err != nil {
		return err
	}
	r, _ := v.Release() // the params passed Validate
	now := time.Now()
	if d.Now != nil {
		now = d.Now()
	}
	if !r.SupportedOn(now) {
		return contract.FieldErrors{"php_version": fmt.Sprintf("PHP %s's security support ended on %s, so sites can't move to it", v, r.SecurityEnd)}.Err()
	}
	return nil
}

func conflict(format string, args ...any) error {
	return &contract.AgentError{Code: contract.ErrConflict, Message: fmt.Sprintf(format, args...)}
}

// Provision creates a site (§9.2): its user and home, its files through the
// helper (for a laravel site also its shared .env and storage, R02-D8), its
// log directory, its pool for a PHP site, its security.conf and
// HTTP vhost, its log rules, and last its state file. A retry creates only
// what is missing, but writes, tests and loads the pool and the vhost again:
// the last attempt may have failed at a reload.
func Provision(ctx context.Context, d sysexec.Deps, h Helper, lookup Lookup, p contract.SiteProvisionParams) (contract.SiteProvisionResult, error) {
	if err := p.Validate(); err != nil {
		return contract.SiteProvisionResult{}, err
	}
	// Held until the state file is saved: a provision of another site with
	// the same domain runs under another subject, and checking first and
	// saving last would let both take the domain (R07-D13).
	unlock, err := lockSites(ctx, d)
	if err != nil {
		return contract.SiteProvisionResult{}, err
	}
	defer unlock()
	if err := checkTaken(d, p); err != nil {
		return contract.SiteProvisionResult{}, err
	}
	st := State{Name: p.Name, Domain: p.Domain, Aliases: p.Aliases, RedirectAliases: p.RedirectAliases && len(p.Aliases) > 0, Type: p.Type, PHPVersion: p.PHPVersion, TemplateVersion: templates.Version, Security: DefaultSecurity()}
	switch old, err := Load(d.Paths, p.Name); {
	case err == nil:
		// A retry keeps everything the state records: site.destroy needs the
		// databases and the Valkey user to remove them, and the next deploy
		// the releases, so that it prunes none it should keep. site.domains
		// owns the extra domains once the site exists.
		st = old
		st.TemplateVersion = templates.Version
		if err := forgetRemoved(d, &st); err != nil {
			return contract.SiteProvisionResult{}, err
		}
	case !errors.Is(err, fs.ErrNotExist):
		return contract.SiteProvisionResult{}, err
	}
	sec := st.Security
	a, err := ensureUser(ctx, d, lookup, p.Name)
	if err != nil {
		return contract.SiteProvisionResult{}, err
	}
	if err := ensureSiteFiles(ctx, h, a, p); err != nil {
		return contract.SiteProvisionResult{}, err
	}
	if p.Type == contract.SiteLaravel {
		if err := ensureLaravelShared(ctx, h, a, p.Domain); err != nil {
			return contract.SiteProvisionResult{}, err
		}
	}
	if err := ensureLogDir(d, p.Name); err != nil {
		return contract.SiteProvisionResult{}, err
	}
	if p.Type.RunsPHP() {
		if err := ensurePool(ctx, d, p.Name, p.PHPVersion, sec); err != nil {
			return contract.SiteProvisionResult{}, err
		}
	}
	if err := ensureVhost(ctx, d, st); err != nil {
		return contract.SiteProvisionResult{}, err
	}
	// The retention comes from agent.json read inside the lock, not from
	// d.Config: a policy job that ran while this one waited has changed it.
	// The state file is saved inside the lock too, so a policy job waiting
	// for it finds the site and keeps its rules.
	if err := logpolicy.WithLock(ctx, d.Paths, func() error {
		cfg, err := config.Load(d.Paths)
		if err != nil {
			return err
		}
		if err := logpolicy.ApplySite(ctx, d, p.Name, p.Type, cfg.LogRetentionDays); err != nil {
			return err
		}
		if err := Save(d.Paths, st); err != nil {
			return err
		}
		d.Logf("Site %s is ready at http://%s/", p.Name, p.Domain)
		return nil
	}); err != nil {
		return contract.SiteProvisionResult{}, err
	}
	return contract.SiteProvisionResult{Name: p.Name, TemplateVersion: templates.Version}, nil
}

// forgetRemoved takes the workers and cron jobs that are gone from the server
// out of st: a site.destroy that failed late has already removed their units
// and the cron file. A deploy restarts every worker the state lists, and
// fails on a unit that isn't there. Jobs that are all disabled have no cron
// file to miss.
func forgetRemoved(d sysexec.Deps, st *State) error {
	ids, err := systemd.WorkerIDs(d, st.Name)
	if err != nil {
		return err
	}
	st.Workers = slices.DeleteFunc(st.Workers, func(w WorkerState) bool { return !slices.Contains(ids, w.ID) })
	if c := st.Cron; c != nil && !exists(d.Paths.CronDFile(st.Name)) &&
		(c.Scheduler || slices.ContainsFunc(c.Jobs, func(j CronJobState) bool { return j.Enabled })) {
		st.Cron = nil
	}
	return nil
}

// ensureUser is step 1: the user s_<name> with its own group, its home
// (root makes it, since nobody else may write /home), and www-data in its
// group, so Nginx can read the site and reach its PHP socket. Nginx's next
// reload starts workers with the new group.
func ensureUser(ctx context.Context, d sysexec.Deps, lookup Lookup, name contract.SiteName) (helper.Account, error) {
	username := "s_" + string(name)
	a, err := lookup(username)
	if errors.As(err, new(user.UnknownUserError)) {
		if err := createSiteUser(ctx, d, username); err != nil {
			return helper.Account{}, err
		}
		a, err = lookup(username)
	}
	if err != nil {
		return helper.Account{}, err
	}
	if err := ensureHome(d.Paths.SiteHome(name), a); err != nil {
		return helper.Account{}, err
	}
	member, err := groupHasMember(d.Paths.EtcGroup(), username, "www-data")
	if err != nil {
		return helper.Account{}, err
	}
	if !member {
		d.Logf("Adding www-data to the group %s", username)
		if _, err := d.Run.Run(ctx, sysexec.Cmd{Path: usermod, Args: []string{"-aG", username, "www-data"}}); err != nil {
			return helper.Account{}, err
		}
	}
	return a, nil
}

// ensureHome makes path a directory a owns, mode 0750. Something else
// there, a symlink above all, is refused: root acts on the directory only
// through a descriptor opened without following links. A directory that
// is already there must be a's, or root's and empty, which is what a crash
// right after the mkdir leaves.
func ensureHome(path string, a helper.Account) error {
	fi, err := os.Lstat(path)
	switch {
	case errors.Is(err, fs.ErrNotExist):
		if err := os.Mkdir(path, 0o700); err != nil {
			return err
		}
	case err != nil:
		return err
	case fi.Mode().Type() != fs.ModeDir:
		return fmt.Errorf("%s exists and isn't a directory, so it can't be the site's home", path)
	}
	f, err := os.OpenFile(path, os.O_RDONLY|unix.O_DIRECTORY|unix.O_NOFOLLOW, 0)
	if err != nil {
		return fmt.Errorf("opening the site's home: %w", err)
	}
	defer f.Close()
	var st unix.Stat_t
	if err := unix.Fstat(int(f.Fd()), &st); err != nil {
		return err
	}
	if st.Uid != a.UID {
		names, err := f.Readdirnames(1)
		if st.Uid != 0 || len(names) > 0 || err != io.EOF {
			return fmt.Errorf("%s already exists and isn't %s's", path, a.Name)
		}
	}
	if st.Uid != a.UID || st.Gid != a.GID {
		if err := f.Chown(int(a.UID), int(a.GID)); err != nil {
			return err
		}
	}
	if fs.FileMode(st.Mode)&fs.ModePerm != 0o750 || st.Mode&(unix.S_ISUID|unix.S_ISGID|unix.S_ISVTX) != 0 {
		return f.Chmod(0o750)
	}
	return nil
}

// groupHasMember reports whether member is listed in group's line of
// /etc/group.
func groupHasMember(path, group, member string) (bool, error) {
	data, err := os.ReadFile(path)
	if err != nil {
		return false, err
	}
	for line := range strings.Lines(string(data)) {
		fields := strings.Split(strings.TrimRight(line, "\n"), ":")
		if len(fields) == 4 && fields[0] == group {
			return slices.Contains(strings.Split(fields[3], ","), member), nil
		}
	}
	return false, nil
}

// ensureSiteFiles is step 2, as the site user through the helper: the
// placeholder in site/releases/initial/public, site/current pointing at
// that release, logs/ and tmp/ (§9.1). A current link that is already
// there is left alone, since a deploy may have moved it.
func ensureSiteFiles(ctx context.Context, h Helper, a helper.Account, p contract.SiteProvisionParams) error {
	index := "index.html"
	if p.Type.RunsPHP() {
		index = "index.php"
	}
	const public = "site/releases/initial/public"
	missing := func(name string) (bool, error) {
		_, err := h.Stat(ctx, a, name)
		if errors.Is(err, fs.ErrNotExist) {
			return true, nil
		}
		return false, err
	}
	if m, err := missing(public + "/" + index); err != nil {
		return err
	} else if m {
		body, err := templates.Render("site/"+index, templates.SitePlaceholder{Name: p.Name})
		if err != nil {
			return err
		}
		if err := h.Mkdir(ctx, a, public, 0o750); err != nil {
			return err
		}
		if err := h.Write(ctx, a, public+"/"+index, 0o640, bytes.NewReader(body)); err != nil {
			return err
		}
	}
	if m, err := missing("site/current"); err != nil {
		return err
	} else if m {
		if err := h.SymlinkSwap(ctx, a, "site/current", "releases/initial"); err != nil {
			return err
		}
	}
	for _, dir := range []struct {
		name string
		mode fs.FileMode
	}{{"logs", 0o750}, {"tmp", 0o700}} {
		if m, err := missing(dir.name); err != nil {
			return err
		} else if m {
			if err := h.Mkdir(ctx, a, dir.name, dir.mode); err != nil {
				return err
			}
		}
	}
	return nil
}

// laravelShared are a laravel site's shared directories (R02-D8), parents
// first, each made with its mode explicitly, not whatever mkdir -p leaves.
// www-data, in the site's group, reaches storage/app/public through
// public/storage, so that chain is 0750. Sessions, cache, compiled views
// and logs are the site user's alone: 0700.
var laravelShared = []struct {
	name string
	mode fs.FileMode
}{
	{"site/shared", 0o750},
	{"site/shared/storage", 0o750},
	{"site/shared/storage/app", 0o750},
	{"site/shared/storage/app/public", 0o750},
	{"site/shared/storage/framework", 0o700},
	{"site/shared/storage/framework/cache", 0o700},
	{"site/shared/storage/framework/sessions", 0o700},
	{"site/shared/storage/framework/views", 0o700},
	{"site/shared/storage/logs", 0o700},
}

// ensureLaravelShared is step 2 for a laravel site, as the site user
// through the helper: site/shared/ and its storage tree, then shared/.env,
// 0600, with production settings and an APP_KEY the agent generates. Every
// release links both (R02-D5). An .env already there is never written
// again: a new key would break everything the app encrypted, and the owner
// may have changed it.
func ensureLaravelShared(ctx context.Context, h Helper, a helper.Account, domain contract.Domain) error {
	// Like the rest of step 2, a directory already there is left as it is:
	// a retry creates only what is missing.
	for _, dir := range laravelShared {
		if _, err := h.Stat(ctx, a, dir.name); err == nil {
			continue
		} else if !errors.Is(err, fs.ErrNotExist) {
			return err
		}
		if err := h.Mkdir(ctx, a, dir.name, dir.mode); err != nil {
			return err
		}
	}
	const env = "site/shared/.env"
	if _, err := h.Stat(ctx, a, env); err == nil {
		return nil
	} else if !errors.Is(err, fs.ErrNotExist) {
		return err
	}
	key, err := laravelAppKey()
	if err != nil {
		return err
	}
	body, err := templates.Render("site/laravel.env", templates.LaravelEnv{Domain: domain, AppKey: key})
	if err != nil {
		return err
	}
	// The helper reads the content on its stdin, so the key never reaches
	// argv; nothing here logs it.
	return h.Write(ctx, a, env, 0o600, bytes.NewReader(body))
}

// laravelAppKey is a new APP_KEY as Laravel's key:generate makes one for
// AES-256-CBC: 32 bytes from crypto/rand, in standard base64.
func laravelAppKey() (string, error) {
	b := make([]byte, 32)
	if _, err := rand.Read(b); err != nil {
		return "", err
	}
	return "base64:" + base64.StdEncoding.EncodeToString(b), nil
}

// ensureLogDir is step 3: /var/log/zimam/sites/<name>/, root's, 0750.
func ensureLogDir(d sysexec.Deps, name contract.SiteName) error {
	dir := d.Paths.SiteLogDir(name)
	if err := os.MkdirAll(dir, 0o750); err != nil {
		return err
	}
	return os.Chmod(dir, 0o750)
}

// ensurePool is step 4: the site's pool on v, tested with php-fpm -t, then
// v's FPM service started or reloaded. It holds v's job lock meanwhile, so
// a php.uninstall of v waits for it or has already finished, and checks
// again that v is installed.
func ensurePool(ctx context.Context, d sysexec.Deps, name contract.SiteName, v contract.PHPVersion, sec Security) error {
	unlock, err := sysexec.Lock(ctx, d.Paths.SubjectLock("php_"+string(v)))
	if err != nil {
		return err
	}
	defer unlock()
	if err := checkPHPInstalled(d, v); err != nil {
		return err
	}
	pool, err := templates.Render("php/site-pool.conf", templates.SitePool{
		Name: name, PHPVersion: v, BlockRiskyFunctions: sec.BlockRiskyFunctions, RestrictToSiteFolder: sec.RestrictToSiteFolder,
	})
	if err != nil {
		return err
	}
	d.Logf("Writing %s's PHP %s pool, then running php-fpm%s -t", name, v, v)
	err = configtx.WithReloadLock(ctx, d.Paths, func() error {
		return configtx.Apply(ctx, []configtx.Change{configtx.RootFile(d.Paths.PHPPool(v, name), pool, 0o644)}, func(ctx context.Context) error {
			return testPools(ctx, d, v)
		})
	})
	if err != nil {
		return err
	}
	if err := php.ApplyFPM(ctx, d, v); err != nil {
		return err
	}
	return waitForSocket(ctx, d.Paths.PHPSocket(name, v))
}

// socketWait is how long FPM gets to make a new pool's socket. A reload
// returns before FPM has started again, which takes seconds on a small
// server. A variable, so tests can shorten it.
var socketWait = 30 * time.Second

// waitForSocket waits for FPM to make a pool's socket (§9.5), so Nginx
// never points at a socket that isn't there yet.
func waitForSocket(ctx context.Context, sock string) error {
	ctx, cancel := context.WithTimeout(ctx, socketWait)
	defer cancel()
	for !exists(sock) {
		select {
		case <-ctx.Done():
			return fmt.Errorf("PHP-FPM didn't create %s within %s; its log says why", sock, socketWait)
		case <-time.After(100 * time.Millisecond):
		}
	}
	return nil
}

// testPools runs php-fpm<v> -t while v has a pool. With none, there is
// nothing to test: php-fpm -t refuses a config without a pool, and the
// service is stopped instead (php.ApplyFPM).
func testPools(ctx context.Context, d sysexec.Deps, v contract.PHPVersion) error {
	pools, err := php.HasPools(d, v)
	if err != nil || !pools {
		return err
	}
	return configtx.RunTest(ctx, d.Run, sysexec.Cmd{Path: "/usr/sbin/php-fpm" + string(v), Args: []string{"-t"}})
}

func checkPHPInstalled(d sysexec.Deps, v contract.PHPVersion) error {
	installed, err := php.Installed(d, v)
	if err != nil {
		return err
	}
	if !installed {
		return &contract.AgentError{Code: contract.ErrNotFound, Message: fmt.Sprintf("PHP %s isn't installed.", v)}
	}
	return nil
}

// ensureVhost is step 5: security.conf, with every setting in the state
// file, and the vhost, HTTP only until the site's certificate exists,
// enabled, tested and Nginx reloaded. If Nginx rejects them, they are removed
// again, or the previous ones restored. site.php re-renders the vhost through
// it too. It reloads Nginx even when the files are already right, since they
// don't prove that Nginx runs on them.
func ensureVhost(ctx context.Context, d sysexec.Deps, st State) error {
	secConf, vhost, _, err := siteFiles(d, st)
	if err != nil {
		return err
	}
	avail, enabled := d.Paths.NginxSiteAvailable(st.Name), d.Paths.NginxSiteEnabled(st.Name)
	if err := os.MkdirAll(d.Paths.SiteNginxDir(st.Name), 0o755); err != nil {
		return err
	}
	gid, err := groupID(d.Paths.EtcGroup(), "www-data")
	if err != nil {
		return err
	}
	changes, err := vhostChanges(d, st.Name, vhost)
	if err != nil {
		return err
	}
	d.Logf("Writing %s's vhost and security settings, then running nginx -t", st.Name)
	return nginx.ApplySite(ctx, d, append(changes, securityConf(d, st.Name, secConf, gid)), nginx.Link{Path: enabled, Target: avail})
}

// vhostChanges writes a site's vhost, and the log format every vhost names.
// The format goes along even when it is already right: each site's job shares
// that path then, so configtx first undoes one whose process died with the
// format staged. Undone later, it would take the format from this vhost too.
func vhostChanges(d sysexec.Deps, name contract.SiteName, vhost []byte) ([]configtx.Change, error) {
	format, err := templates.Render("nginx/zimam-auth-log.conf", nil)
	if err != nil {
		return nil, err
	}
	return []configtx.Change{
		configtx.RootFile(d.Paths.NginxAuthLogConf(), format, 0o644),
		configtx.RootFile(d.Paths.NginxSiteAvailable(name), vhost, 0o644),
	}, nil
}

// vhostInSync reports whether the site's vhost and security.conf on disk are
// what its state renders to.
func vhostInSync(d sysexec.Deps, st State) bool {
	secConf, vhost, _, err := siteFiles(d, st)
	if err != nil {
		return false
	}
	avail := d.Paths.NginxSiteAvailable(st.Name)
	target, err := os.Readlink(d.Paths.NginxSiteEnabled(st.Name))
	return err == nil && target == avail && fileIs(avail, vhost) && fileIs(d.Paths.SiteSecurityConf(st.Name), secConf)
}

func fileIs(path string, content []byte) bool {
	fi, err := os.Lstat(path)
	if err != nil || !fi.Mode().IsRegular() {
		return false
	}
	b, err := os.ReadFile(path)
	return err == nil && bytes.Equal(b, content)
}

func exists(path string) bool {
	_, err := os.Lstat(path)
	return err == nil
}
