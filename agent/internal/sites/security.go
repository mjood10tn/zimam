package sites

import (
	"bufio"
	"bytes"
	"context"
	"errors"
	"fmt"
	"io/fs"
	"net/netip"
	"os"
	"reflect"
	"strconv"
	"strings"
	"syscall"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/config"
	"github.com/mjood10tn/zimam/agent/internal/configtx"
	"github.com/mjood10tn/zimam/agent/internal/logpolicy"
	"github.com/mjood10tn/zimam/agent/internal/nginx"
	"github.com/mjood10tn/zimam/agent/internal/php"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
	"github.com/mjood10tn/zimam/agent/internal/templates"
)

// CheckSecurity is site.security's precheck: not_found for a site that
// doesn't exist, conflict for force_https on a site without a certificate
// (§9.6).
func CheckSecurity(d sysexec.Deps, p contract.SiteSecurityParams) error {
	_, err := Load(d.Paths, p.Name)
	if errors.Is(err, fs.ErrNotExist) {
		return &contract.AgentError{Code: contract.ErrNotFound, Message: fmt.Sprintf("Site %s doesn't exist.", p.Name)}
	}
	if err != nil {
		return err
	}
	if p.ForceHTTPS && !exists(d.Paths.LetsEncryptCert("zimam-"+string(p.Name))) {
		return conflict("Site %s has no certificate yet, so HTTPS can't be forced. Issue one first.", p.Name)
	}
	return nil
}

// securityFrom is the settings a site.security request asks for, as the
// state file keeps them; the users go to htpasswd only.
func securityFrom(p contract.SiteSecurityParams) Security {
	s := Security{
		ForceHTTPS:            p.ForceHTTPS,
		HSTSIncludeSubdomains: p.HSTS.IncludeSubdomains,
		HeadersPreset:         p.HeadersPreset,
		BlockRiskyFunctions:   p.BlockRiskyFunctions,
		RestrictToSiteFolder:  p.RestrictToSiteFolder,
		IPAllow:               p.IPAllow,
		IPDeny:                p.IPDeny,
		PasswordProtection:    p.PasswordProtection.Enabled,
	}
	if p.HSTS.MaxAge != nil {
		s.HSTSMaxAge = int(*p.HSTS.MaxAge)
	}
	return s
}

// securityData fills security.conf from a site's state. IP entries are
// parsed again, so the template gets the canonical prefix (D21).
func securityData(st State) (templates.SiteSecurity, error) {
	parse := func(l contract.IPList) ([]netip.Prefix, error) {
		var out []netip.Prefix
		for _, e := range l {
			p, err := contract.ParseIPEntry(e)
			if err != nil {
				return nil, fmt.Errorf("%s's IP entry %q %v", st.Name, e, err)
			}
			out = append(out, p)
		}
		return out, nil
	}
	allow, err := parse(st.Security.IPAllow)
	if err != nil {
		return templates.SiteSecurity{}, err
	}
	deny, err := parse(st.Security.IPDeny)
	if err != nil {
		return templates.SiteSecurity{}, err
	}
	return templates.SiteSecurity{
		Name:               st.Name,
		HeadersPreset:      st.Security.HeadersPreset,
		IPDeny:             deny,
		IPAllow:            allow,
		PasswordProtection: st.Security.PasswordProtection,
	}, nil
}

// siteFiles renders the files a site's security settings live in: its
// security.conf and vhost, and for a PHP site its pool.
func siteFiles(d sysexec.Deps, st State) (secConf, vhost, pool []byte, err error) {
	sec, err := securityData(st)
	if err != nil {
		return nil, nil, nil, err
	}
	if secConf, err = templates.Render("nginx/security.conf", sec); err != nil {
		return nil, nil, nil, err
	}
	https := exists(d.Paths.LetsEncryptCert("zimam-" + string(st.Name)))
	vhost, err = templates.Render("nginx/site.conf", templates.SiteVhost{
		Name: st.Name, Domain: st.Domain, Aliases: st.Aliases, RedirectAliases: st.RedirectAliases, PHPVersion: st.PHPVersion, HTTPS: https, ForceHTTPS: https && st.Security.ForceHTTPS,
		HSTSMaxAge: contract.HSTSMaxAge(st.Security.HSTSMaxAge), HSTSIncludeSubdomains: st.Security.HSTSIncludeSubdomains,
		PasswordProtection: st.Security.PasswordProtection,
	})
	if err != nil {
		return nil, nil, nil, err
	}
	if st.Type.RunsPHP() {
		pool, err = templates.Render("php/site-pool.conf", templates.SitePool{
			Name: st.Name, PHPVersion: st.PHPVersion, BlockRiskyFunctions: st.Security.BlockRiskyFunctions, RestrictToSiteFolder: st.Security.RestrictToSiteFolder,
		})
	}
	return secConf, vhost, pool, err
}

// ApplySecurity applies a site's whole set of security settings (§9.6).
// security.conf, htpasswd, the vhost and, for a PHP site, the pool are one
// configtx transaction whose test is nginx -t and then php-fpm -t; if either
// fails, every file comes back. Then Nginx and PHP-FPM reload, and the state
// file takes the new set. The password hashes reach only htpasswd: they
// come in through spec.json, which the job system deletes after the run.
//
// Locks, in Task 26's order: the job holds the site's; php_<v> is held
// around the pool, and the reload lock around the test and Nginx's reload,
// then again by PHP-FPM's reload, never nested.
func ApplySecurity(ctx context.Context, d sysexec.Deps, p contract.SiteSecurityParams) (contract.SiteSecurityResult, error) {
	if err := CheckSecurity(d, p); err != nil {
		return contract.SiteSecurityResult{}, err
	}
	st, err := Load(d.Paths, p.Name)
	if err != nil {
		return contract.SiteSecurityResult{}, err
	}
	next := st
	next.Security = securityFrom(p)
	secConf, vhost, pool, err := siteFiles(d, next)
	if err != nil {
		return contract.SiteSecurityResult{}, err
	}
	gid, err := groupID(d.Paths.EtcGroup(), "www-data")
	if err != nil {
		return contract.SiteSecurityResult{}, err
	}
	htpasswd := configtx.Change{Path: d.Paths.SiteHtpasswd(p.Name), Remove: true}
	if p.PasswordProtection.Enabled {
		content, err := templates.Render("nginx/htpasswd", templates.Htpasswd{Users: p.PasswordProtection.Users})
		if err != nil {
			return contract.SiteSecurityResult{}, err
		}
		htpasswd = configtx.Change{Path: htpasswd.Path, Content: content, Mode: 0o640, UID: -1, GID: gid}
	}
	changes := []configtx.Change{
		securityConf(d, p.Name, secConf, gid),
		htpasswd,
		configtx.RootFile(d.Paths.NginxSiteAvailable(p.Name), vhost, 0o644),
	}
	if pool != nil {
		changes = append(changes, configtx.RootFile(d.Paths.PHPPool(st.PHPVersion, p.Name), pool, 0o644))
	}
	if !allApplied(changes) {
		if err := applySecurityFiles(ctx, d, next, changes); err != nil {
			return contract.SiteSecurityResult{}, err
		}
	}
	if !reflect.DeepEqual(st, next) {
		if err := Save(d.Paths, next); err != nil {
			return contract.SiteSecurityResult{}, err
		}
	}
	d.Logf("%s's security settings apply", p.Name)
	return contract.SiteSecurityResult{Name: p.Name}, nil
}

// securityConf is the change that writes a site's security.conf, root:www-data
// 0640 like htpasswd (R07-D14): Nginx reads it, site users don't.
func securityConf(d sysexec.Deps, name contract.SiteName, content []byte, wwwData int) configtx.Change {
	return configtx.Change{Path: d.Paths.SiteSecurityConf(name), Content: content, Mode: 0o640, UID: -1, GID: wwwData}
}

// Rerender writes a site's vhost, security.conf, pool and log rules from
// this release's templates and records templates.Version in its state file
// (R07-D12). It holds the site's subject lock, so no site job runs
// meanwhile, and tests the files as site.security does: a failed test puts
// every file back and leaves the state file as it was.
func Rerender(ctx context.Context, d sysexec.Deps, name contract.SiteName) error {
	unlock, err := sysexec.Lock(ctx, d.Paths.SubjectLock("site_"+string(name)))
	if err != nil {
		return err
	}
	defer unlock()
	st, err := Load(d.Paths, name)
	if err != nil {
		return err
	}
	secConf, vhost, pool, err := siteFiles(d, st)
	if err != nil {
		return err
	}
	gid, err := groupID(d.Paths.EtcGroup(), "www-data")
	if err != nil {
		return err
	}
	changes := []configtx.Change{securityConf(d, name, secConf, gid), configtx.RootFile(d.Paths.NginxSiteAvailable(name), vhost, 0o644)}
	if pool != nil {
		changes = append(changes, configtx.RootFile(d.Paths.PHPPool(st.PHPVersion, name), pool, 0o644))
	}
	d.Logf("Re-rendering %s's files from template version %d to %d", name, st.TemplateVersion, templates.Version)
	if err := applySecurityFiles(ctx, d, st, changes); err != nil {
		return err
	}
	return logpolicy.WithLock(ctx, d.Paths, func() error {
		cfg, err := config.Load(d.Paths)
		if err != nil {
			return err
		}
		if err := logpolicy.ApplySite(ctx, d, name, st.Type, cfg.LogRetentionDays); err != nil {
			return err
		}
		st.TemplateVersion = templates.Version
		return Save(d.Paths, st)
	})
}

// applySecurityFiles is ApplySecurity's transaction and reloads.
func applySecurityFiles(ctx context.Context, d sysexec.Deps, st State, changes []configtx.Change) error {
	if err := os.MkdirAll(d.Paths.SiteNginxDir(st.Name), 0o755); err != nil {
		return err
	}
	isPHP := st.Type.RunsPHP()
	if isPHP {
		unlock, err := sysexec.Lock(ctx, d.Paths.SubjectLock("php_"+string(st.PHPVersion)))
		if err != nil {
			return err
		}
		defer unlock()
		if err := checkPHPInstalled(d, st.PHPVersion); err != nil {
			return err
		}
	}
	d.Logf("Writing %s's security settings, then testing Nginx and PHP-FPM", st.Name)
	err := configtx.WithReloadLock(ctx, d.Paths, func() error {
		err := configtx.Apply(ctx, changes, func(ctx context.Context) error {
			if err := nginx.Test(ctx, d); err != nil {
				return err
			}
			if isPHP {
				return testPools(ctx, d, st.PHPVersion)
			}
			return nil
		})
		if err != nil {
			return err
		}
		d.Logf("Reloading Nginx")
		_, err = d.Run.Run(ctx, sysexec.Cmd{Path: systemctl, Args: []string{"reload-or-restart", "nginx"}})
		return err
	})
	if err != nil || !isPHP {
		return err
	}
	if err := php.ApplyFPM(ctx, d, st.PHPVersion); err != nil {
		return err
	}
	return waitForSocket(ctx, d.Paths.PHPSocket(st.Name, st.PHPVersion))
}

// allApplied reports whether every change is already on disk, content, mode
// and owner (a uid or gid of -1 keeps whatever it is), or already absent for a removal.
func allApplied(changes []configtx.Change) bool {
	for _, c := range changes {
		if c.Remove {
			if exists(c.Path) {
				return false
			}
			continue
		}
		fi, err := os.Lstat(c.Path)
		if err != nil || fi.Mode().Perm() != c.Mode.Perm() || !fileIs(c.Path, c.Content) {
			return false
		}
		if st, ok := fi.Sys().(*syscall.Stat_t); ok && (c.UID >= 0 && int(st.Uid) != c.UID || c.GID >= 0 && int(st.Gid) != c.GID) {
			return false
		}
	}
	return true
}

// groupID reads a group's id from /etc/group, as getent would: htpasswd
// belongs to www-data's group (§5.9).
func groupID(path, group string) (int, error) {
	b, err := os.ReadFile(path)
	if err != nil {
		return 0, err
	}
	sc := bufio.NewScanner(bytes.NewReader(b))
	for sc.Scan() {
		f := strings.Split(sc.Text(), ":")
		if len(f) >= 3 && f[0] == group {
			return strconv.Atoi(f[2])
		}
	}
	if err := sc.Err(); err != nil {
		return 0, err
	}
	return 0, fmt.Errorf("%s has no group %s", path, group)
}

// ExpectedFiles is what a site's vhost, security.conf and, for a PHP site,
// pool render to from its state file, by path: config_matches_template
// compares them with the files on disk (§9.7).
func ExpectedFiles(d sysexec.Deps, st State) (map[string][]byte, error) {
	secConf, vhost, pool, err := siteFiles(d, st)
	if err != nil {
		return nil, err
	}
	files := map[string][]byte{
		d.Paths.NginxSiteAvailable(st.Name): vhost,
		d.Paths.SiteSecurityConf(st.Name):   secConf,
	}
	if pool != nil {
		files[d.Paths.PHPPool(st.PHPVersion, st.Name)] = pool
	}
	return files, nil
}
