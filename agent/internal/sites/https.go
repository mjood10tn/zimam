package sites

import (
	"context"
	"errors"
	"fmt"
	"io/fs"
	"time"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/acme"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
)

// CheckCertificate is cert.issue's precheck: not_found for a site that
// doesn't exist. A site whose provisioning never finished has no state
// file, and nothing to serve over HTTPS yet.
func CheckCertificate(d sysexec.Deps, name contract.SiteName) error {
	_, err := Load(d.Paths, name)
	if errors.Is(err, fs.ErrNotExist) {
		return &contract.AgentError{Code: contract.ErrNotFound, Message: fmt.Sprintf("Site %s doesn't exist.", name)}
	}
	return err
}

// IssueCertificate gets the site a certificate over HTTP-01 (§10), then
// turns on force_https and serves the site over HTTPS, with the HTTP server
// redirecting. If certbot fails, the site keeps its HTTP vhost and the
// error carries certbot's last lines. If Nginx refuses the HTTPS vhost, the
// HTTP one is restored and force_https stays off; a retry finds the
// certificate already there, which certbot keeps without a new order.
//
// acme.Issue runs certbot, whose deploy hook takes the reload lock, so the
// reload lock is never held here while it runs.
func IssueCertificate(ctx context.Context, d sysexec.Deps, name contract.SiteName) (contract.CertIssueResult, error) {
	st, err := Load(d.Paths, name)
	if err != nil {
		return contract.CertIssueResult{}, err
	}
	expiry, err := issueAndRecord(ctx, d, name, certNames(st.Domain, st.Aliases), false)
	if err != nil {
		return contract.CertIssueResult{}, err
	}
	next := st
	next.Security.ForceHTTPS = true
	d.Logf("Switching %s to HTTPS", name)
	if err := ensureVhost(ctx, d, next); err != nil {
		return contract.CertIssueResult{}, err
	}
	if err := Save(d.Paths, next); err != nil {
		return contract.CertIssueResult{}, err
	}
	d.Logf("%s's certificate expires on %s", name, expiry.Format(time.DateOnly))
	return contract.CertIssueResult{ExpiresAt: expiry}, nil
}

// CertName is the certbot lineage of a site's certificate.
func CertName(name contract.SiteName) string { return "zimam-" + string(name) }

// issueAndRecord gets the site's certificate for names, as soon as it can,
// and writes its expiry record. checked says acme.CheckNames already passed.
// It returns the expiry in UTC.
func issueAndRecord(ctx context.Context, d sysexec.Deps, name contract.SiteName, names []contract.Domain, checked bool) (time.Time, error) {
	expiry, err := acme.Issue(ctx, d, acme.Request{CertName: CertName(name), Domains: names, NamesChecked: checked})
	if err != nil {
		return time.Time{}, err
	}
	if err := acme.WriteRecord(d, string(name), expiry); err != nil {
		return time.Time{}, err
	}
	return expiry.UTC(), nil
}
