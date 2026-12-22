// Package acme issues certificates with certbot over HTTP-01 through the
// shared webroot (design §10), and keeps their expiry records.
package acme

import (
	"context"
	"crypto/x509"
	"encoding/pem"
	"errors"
	"fmt"
	"net"
	"os"
	"strings"
	"time"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
)

const (
	certbot = "/usr/bin/certbot"
	// failureLines is how much of certbot's output a failed job shows.
	failureLines = 20
)

// Request is one certificate to issue.
type Request struct {
	CertName string            // zimam-panel, or zimam-<site>
	Domains  []contract.Domain // the names on the certificate, the main name first
	DryRun   bool              // certonly --dry-run: surfaces DNS and firewall problems, saves nothing
	// NamesChecked says the caller ran CheckNames on Domains already, so Issue
	// doesn't look the names up a second time.
	NamesChecked bool
}

// Issue checks that every name resolves, then runs certbot certonly with
// §10's arguments (one -d per name, in order), and returns the new
// certificate's expiry (the zero time for a dry run). After a real issuance
// certbot runs the deploy hook, zimam-agent hook cert-deployed, which takes
// the reload lock: never call Issue while holding it.
func Issue(ctx context.Context, d sysexec.Deps, r Request) (time.Time, error) {
	if _, err := recordName(r.CertName); err != nil {
		return time.Time{}, err
	}
	var names []string
	if r.NamesChecked && len(r.Domains) > 0 {
		for _, dom := range r.Domains {
			names = append(names, string(dom))
		}
	} else {
		var err error
		if names, err = CheckNames(ctx, d, r.Domains); err != nil {
			return time.Time{}, err
		}
	}
	list := strings.Join(names, ", ")
	args := []string{"certonly", "--webroot", "-w", d.Paths.ACMEWebroot(), "--cert-name", r.CertName}
	for _, name := range names {
		args = append(args, "-d", name)
	}
	args = append(args, "--non-interactive", "--agree-tos")
	if d.Config.ACMEEmail != "" {
		args = append(args, "--email", d.Config.ACMEEmail)
	} else {
		args = append(args, "--register-unsafely-without-email")
	}
	args = append(args, "--server", d.Config.ACMEDirectory, "--deploy-hook", d.Paths.AgentBinary()+" hook cert-deployed")
	if r.DryRun {
		args = append(args, "--dry-run")
	}
	var env []string
	if d.Config.ACMECABundle != "" {
		env = append(env, "REQUESTS_CA_BUNDLE="+d.Config.ACMECABundle)
	}
	if r.DryRun {
		d.Logf("Trying a certificate for %s without saving it (certbot --dry-run)", list)
	} else {
		d.Logf("Requesting a certificate for %s", list)
	}
	res, err := d.Run.Run(ctx, sysexec.Cmd{Path: certbot, Args: args, Env: env})
	if errors.As(err, new(*sysexec.ExitError)) {
		return time.Time{}, fmt.Errorf("certbot couldn't get a certificate for %s:\n%s", list, lastLines(string(res.Stdout)+string(res.Stderr), failureLines))
	}
	if err != nil {
		return time.Time{}, err
	}
	if r.DryRun {
		return time.Time{}, nil
	}
	return ReadExpiry(d.Paths.LetsEncryptCert(r.CertName))
}

// CheckNames validates every name and checks that each one resolves, before
// anything is changed for a certificate. It returns the names as strings.
func CheckNames(ctx context.Context, d sysexec.Deps, domains []contract.Domain) ([]string, error) {
	if len(domains) == 0 {
		return nil, errors.New("no domain to issue a certificate for")
	}
	names := make([]string, len(domains))
	for i, dom := range domains {
		if err := dom.Validate(); err != nil {
			return nil, fmt.Errorf("domain %q %v", dom, err)
		}
		names[i] = string(dom)
	}
	for _, name := range names {
		addrs, err := d.DNSResolver().LookupIPAddr(ctx, name)
		var dnsErr *net.DNSError
		if err != nil && !(errors.As(err, &dnsErr) && dnsErr.IsNotFound) {
			return nil, fmt.Errorf("couldn't look up %s: %w", name, err)
		}
		if err != nil || len(addrs) == 0 {
			return nil, fmt.Errorf("%s has no DNS record. Add one that points at this server, wait for it to spread, then add the name again.", name)
		}
		for _, a := range addrs {
			if a.IP.To4() == nil {
				d.Logf("%s has an AAAA record, so Let's Encrypt may validate it over IPv6: port 80 must answer there too", name)
				break
			}
		}
	}
	return names, nil
}

// lastLines is the last n non-empty lines of out.
func lastLines(out string, n int) string {
	lines := strings.Split(strings.TrimSpace(out), "\n")
	return strings.Join(lines[max(len(lines)-n, 0):], "\n")
}

// ReadNames returns the DNS names on the first certificate in a PEM file.
func ReadNames(certPath string) ([]string, error) {
	cert, err := readCert(certPath)
	if err != nil {
		return nil, err
	}
	return cert.DNSNames, nil
}

// ReadExpiry returns the expiry of the first certificate in a PEM file.
func ReadExpiry(certPath string) (time.Time, error) {
	cert, err := readCert(certPath)
	if err != nil {
		return time.Time{}, err
	}
	return cert.NotAfter, nil
}

func readCert(certPath string) (*x509.Certificate, error) {
	b, err := os.ReadFile(certPath)
	if err != nil {
		return nil, err
	}
	block, _ := pem.Decode(b)
	if block == nil || block.Type != "CERTIFICATE" {
		return nil, fmt.Errorf("%s holds no PEM certificate", certPath)
	}
	cert, err := x509.ParseCertificate(block.Bytes)
	if err != nil {
		return nil, fmt.Errorf("%s: %w", certPath, err)
	}
	return cert, nil
}
