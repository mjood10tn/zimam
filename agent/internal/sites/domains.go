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

// certHasNames reports whether the site's certificate covers exactly the
// names its state lists.
func certHasNames(d sysexec.Deps, st State) bool {
	got, err := acme.ReadNames(d.Paths.LetsEncryptCert(CertName(st.Name)))
	if err != nil {
		return false
	}
	want := make([]string, 0, len(st.Aliases)+1)
	for _, n := range certNames(st.Domain, st.Aliases) {
		want = append(want, string(n))
	}
	slices.Sort(want)
	got = slices.Clone(got)
	slices.Sort(got)
	return slices.Equal(got, want)
}

// cleanupTimeout is how long putting a site back may take. Steps that can be
// undone end that long before the job does: once the job's time is up,
// systemd's stop kills whatever command is running, an undo's too.
const cleanupTimeout = time.Minute

// undoContext is the context to put a site back with after a step failed, ctx
// being the steps'. The end of their time may be why it failed, so it doesn't
// end with ctx, and the job log says so: the job ends before its own limit, so
// its runner doesn't.
func undoContext(ctx context.Context, d sysexec.Deps) (context.Context, context.CancelFunc) {
	if errors.Is(ctx.Err(), context.DeadlineExceeded) {
		d.Logf("Ran out of time, so the change is undone")
	}
	return context.WithTimeout(context.WithoutCancel(ctx), cleanupTimeout)
}

// lockSites takes the sites lock, which keeps a name check and the state file
// that records the name together. It is held across certbot (up to the job's
// time limit) on purpose: letting go in between would let another site take a
// name this job has already put in a vhost. The job log says when it waits.
func lockSites(ctx context.Context, d sysexec.Deps) (func(), error) {
	if unlock, ok, err := sysexec.TryLock(d.Paths.SitesLock()); err != nil || ok {
		return unlock, err
	}
	d.Logf("Waiting for another site change to finish.")
	return sysexec.Lock(ctx, d.Paths.SitesLock())
}

// ApplyDomains sets a site's extra domains (D6). Without a certificate it
// writes the vhost and the state file. With one, the names on the
// certificate follow:
//
//   - adding names: the vhost with the new names goes in first (its port-80
//     server must answer the HTTP-01 challenge for them), then certbot gets
//     the whole new list, then the HTTPS vhost is checked again and the
//     state file saved. If any step fails the old vhost comes back and the
//     state file is untouched.
//   - removing names only: the vhost goes first, then certbot, then the
//     state file. If certbot fails the shorter vhost stays and the state
//     file keeps the old list, so running the job again converges.
//
// The vhost is one file, so "the port-80 block first" is the whole file
// rendered with the new names: the old certificate keeps the HTTPS server
// working for the old names, and the new names only show a certificate
// mismatch until certbot has run. A nginx -t failure restores every file
// (configtx). Unchanged names and redirect setting only test and reload the
// vhost again: an earlier job may have failed at the reload.
//
// Whatever stops an addition, the vhost goes back to the names the state file
// holds: the name checks read the state files, so another site may take a name
// that isn't in one, and both vhosts would then answer on it.
//
// The sites lock is held throughout, like site.provision, so no other job
// takes a name between the check and the state file. certbot's deploy hook
// takes the reload lock, so that lock is not held here while it runs.
func ApplyDomains(ctx context.Context, d sysexec.Deps, p contract.SiteDomainsParams) (contract.SiteDomainsResult, error) {
	unlock, err := lockSites(ctx, d)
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
	cert := d.Paths.LetsEncryptCert(CertName(p.Name))
	https := exists(cert)
	if https {
		// The expiry is the certificate's own; a changed name list renews it below.
		if exp, err := acme.ReadExpiry(cert); err == nil {
			exp = exp.UTC()
			result.CertificateExpires = &exp
		}
	}
	if reflect.DeepEqual(st, next) {
		// Nothing to change, unless a run that was killed after certbot and
		// before the state file left the vhost with other names than the
		// state's (D6): then the state's list is put back, vhost first and
		// certbot after, as for a removal, so the site converges.
		drifted := !vhostInSync(d, st)
		if drifted {
			d.Logf("%s's vhost differs from its extra domains, so it is written again", p.Name)
		} else {
			d.Logf("%s's extra domains are already as asked", p.Name)
		}
		// certbot runs only when the certificate itself lacks a name the
		// state has (or holds one it doesn't): any other drift, such as a
		// hand edit, costs no rate-limited issuance.
		reissue := drifted && https && !certHasNames(d, st)
		if reissue {
			if _, err := acme.CheckNames(ctx, d, certNames(st.Domain, st.Aliases)); err != nil {
				return contract.SiteDomainsResult{}, err
			}
		}
		if err := ensureVhost(ctx, d, st); err != nil {
			return contract.SiteDomainsResult{}, err
		}
		if reissue {
			expiry, err := issueAndRecord(ctx, d, p.Name, certNames(st.Domain, st.Aliases), true)
			if err != nil {
				return contract.SiteDomainsResult{}, err
			}
			result.CertificateExpires = &expiry
		}
		return result, nil
	}
	adding := slices.ContainsFunc(next.Aliases, func(n contract.Domain) bool { return !slices.Contains(st.Aliases, n) })
	// Only an addition is undone, so only it keeps time back for that.
	sctx := ctx
	if adding {
		var cancel context.CancelFunc
		sctx, cancel = sysexec.EndEarly(ctx, cleanupTimeout)
		defer cancel()
	}
	// fail puts the old vhost back after an addition that failed with err. A
	// refused nginx -t has already done it.
	fail := func(err error) (contract.SiteDomainsResult, error) {
		if adding && !vhostInSync(d, st) {
			d.Logf("Putting %s's vhost back", p.Name)
			rctx, cancel := undoContext(sctx, d)
			defer cancel()
			if rerr := ensureVhost(rctx, d, st); rerr != nil {
				err = errors.Join(err, fmt.Errorf("putting the vhost back: %w", rerr))
			}
		}
		return contract.SiteDomainsResult{}, err
	}
	if !https || slices.Equal(st.Aliases, next.Aliases) {
		// No certificate to change, or only the redirect setting.
		if err := ensureVhost(sctx, d, next); err != nil {
			return fail(err)
		}
		if err := Save(d.Paths, next); err != nil {
			return fail(err)
		}
		return result, nil
	}
	// Every name on the new list must resolve before anything changes (D2).
	if _, err := acme.CheckNames(sctx, d, certNames(next.Domain, next.Aliases)); err != nil {
		return contract.SiteDomainsResult{}, err
	}
	d.Logf("Writing %s's vhost with its new names", p.Name)
	if err := ensureVhost(sctx, d, next); err != nil {
		return fail(err)
	}
	expiry, err := issueAndRecord(sctx, d, p.Name, certNames(next.Domain, next.Aliases), true)
	if err != nil {
		return fail(err)
	}
	if !vhostInSync(d, next) {
		if err := ensureVhost(sctx, d, next); err != nil {
			return fail(err)
		}
	}
	if err := Save(d.Paths, next); err != nil {
		return fail(err)
	}
	result.CertificateExpires = &expiry
	d.Logf("%s's certificate expires on %s", p.Name, expiry.Format(time.DateOnly))
	return result, nil
}
