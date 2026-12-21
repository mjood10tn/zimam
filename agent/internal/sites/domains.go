package sites

import (
	"context"
	"errors"
	"fmt"
	"io/fs"
	"reflect"
	"slices"
	"time"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/acme"
	"github.com/mjood10tn/zimam/agent/internal/config"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
)

// CheckDomains is site.domains' precheck: not_found for a site that doesn't
// exist, conflict for the panel's own domain and for a name another site
// answers on, validation_failed for the site's own main domain among the
// extra ones. Nothing is written.
func CheckDomains(d sysexec.Deps, p contract.SiteDomainsParams) error {
	if err := p.Validate(); err != nil {
		return err
	}
	st, err := Load(d.Paths, p.Name)
	if errors.Is(err, fs.ErrNotExist) {
		return &contract.AgentError{Code: contract.ErrNotFound, Message: fmt.Sprintf("Site %s doesn't exist.", p.Name)}
	}
	if err != nil {
		return err
	}
	if slices.Contains(p.Aliases, st.Domain) {
		return contract.FieldErrors{"aliases": fmt.Sprintf("%s is the site's main domain", st.Domain)}.Err()
	}
	cfg, err := config.Load(d.Paths)
	if err != nil {
		return err
	}
	for _, n := range p.Aliases {
		if n == cfg.PanelDomain {
			return conflict("%s is the panel's own domain.", n)
		}
		other, used, err := NameInUse(d.Paths, p.Name, n)
		if err != nil {
			return err
		}
		if used {
			return conflict("Site %s already uses %s.", other, n)
		}
	}
	return nil
}

// ApplyDomains sets a site's extra domains (D6). Without a certificate it
// writes the vhost and the state file. With one, the names on the
// certificate follow:
//
//   - adding names: the vhost with the new names goes in first (its port-80
//     server must answer the HTTP-01 challenge for them), then certbot gets
//     the whole new list, then the HTTPS vhost is checked again and the
//     state file saved. If certbot fails the old vhost comes back and the
//     state file is untouched.
//   - removing names only: the vhost goes first, then certbot, then the
//     state file. If certbot fails the shorter vhost stays and the state
//     file keeps the old list, so running the job again converges.
//
// The vhost is one file, so "the port-80 block first" is the whole file
// rendered with the new names: the old certificate keeps the HTTPS server
// working for the old names, and the new names only show a certificate
// mismatch until certbot has run. A nginx -t failure restores every file
// (configtx). Unchanged names and redirect setting do nothing at all.
//
// The sites lock is held throughout, like site.provision, so no other job
// takes a name between the check and the state file. certbot's deploy hook
// takes the reload lock, so that lock is not held here while it runs.
func ApplyDomains(ctx context.Context, d sysexec.Deps, p contract.SiteDomainsParams) (contract.SiteDomainsResult, error) {
	unlock, err := sysexec.Lock(ctx, d.Paths.SitesLock())
	if err != nil {
		return contract.SiteDomainsResult{}, err
	}
	defer unlock()
	if err := CheckDomains(d, p); err != nil {
		return contract.SiteDomainsResult{}, err
	}
	st, err := Load(d.Paths, p.Name)
	if err != nil {
		return contract.SiteDomainsResult{}, err
	}
	next := st
	next.Aliases = slices.Clone(p.Aliases)
	if len(next.Aliases) == 0 {
		next.Aliases = nil
	}
	next.RedirectAliases = p.Redirect && len(next.Aliases) > 0
	result := contract.SiteDomainsResult{Name: p.Name, Aliases: p.Aliases, Redirect: p.Redirect}
	https := exists(d.Paths.LetsEncryptCert("zimam-" + string(p.Name)))
	if https {
		// The expiry is the certificate's own; a changed name list renews it below.
		if exp, err := acme.ReadExpiry(d.Paths.LetsEncryptCert("zimam-" + string(p.Name))); err == nil {
			exp = exp.UTC()
			result.CertificateExpires = &exp
		}
	}
	if reflect.DeepEqual(st, next) {
		d.Logf("%s's extra domains are already as asked", p.Name)
		return result, ensureVhost(ctx, d, st)
	}
	if !https || slices.Equal(st.Aliases, next.Aliases) {
		// No certificate to change, or only the redirect setting.
		if err := ensureVhost(ctx, d, next); err != nil {
			return contract.SiteDomainsResult{}, err
		}
		return result, Save(d.Paths, next)
	}
	adding := slices.ContainsFunc(next.Aliases, func(n contract.Domain) bool { return !slices.Contains(st.Aliases, n) })
	d.Logf("Writing %s's vhost with its new names", p.Name)
	if err := ensureVhost(ctx, d, next); err != nil {
		return contract.SiteDomainsResult{}, err
	}
	expiry, err := acme.Issue(ctx, d, acme.Request{CertName: "zimam-" + string(p.Name), Domains: certNames(next.Domain, next.Aliases)})
	if err != nil {
		if adding {
			d.Logf("Putting %s's vhost back", p.Name)
			if rerr := ensureVhost(ctx, d, st); rerr != nil {
				err = errors.Join(err, fmt.Errorf("putting the vhost back: %w", rerr))
			}
		}
		return contract.SiteDomainsResult{}, err
	}
	if err := ensureVhost(ctx, d, next); err != nil {
		return contract.SiteDomainsResult{}, err
	}
	if err := Save(d.Paths, next); err != nil {
		return contract.SiteDomainsResult{}, err
	}
	if err := acme.WriteRecord(d, string(p.Name), expiry); err != nil {
		return contract.SiteDomainsResult{}, err
	}
	expiry = expiry.UTC()
	result.CertificateExpires = &expiry
	d.Logf("%s's certificate expires on %s", p.Name, expiry.Format(time.DateOnly))
	return result, nil
}
