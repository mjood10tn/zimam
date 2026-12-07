package bootstrap

import (
	"bytes"
	"context"
	"crypto/tls"
	"encoding/pem"
	"errors"
	"fmt"
	"net"
	"net/http"
	"os"
	"time"

	"github.com/mjood10tn/zimam/agent/internal/sysexec"
)

// PanelAnswers sends GET /up to Nginx on 127.0.0.1 with the panel's Host:
// over HTTPS, checked against the panel's name, once its certificate
// exists; over HTTP before.
func PanelAnswers(ctx context.Context, d sysexec.Deps) error {
	domain := string(d.Config.PanelDomain)
	scheme, port := "http", "80"
	tr := &http.Transport{
		DialContext: func(ctx context.Context, network, _ string) (net.Conn, error) {
			var dialer net.Dialer
			return dialer.DialContext(ctx, network, net.JoinHostPort("127.0.0.1", port))
		},
	}
	if lineage, err := os.ReadFile(d.Paths.LetsEncryptCert("zimam-panel")); err == nil {
		scheme, port = "https", "443"
		// Nginx must serve the panel's own certificate, valid now and for its
		// name. Checked against the lineage rather than a CA pool: a test CA
		// (e2e's Pebble) issues from a root the server doesn't trust.
		tr.TLSClientConfig = &tls.Config{ServerName: domain, InsecureSkipVerify: true,
			VerifyConnection: servesCert(lineage, domain, time.Now)}
	}
	client := &http.Client{Transport: tr, Timeout: 10 * time.Second,
		CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse }}
	req, err := http.NewRequestWithContext(ctx, http.MethodGet, scheme+"://"+domain+"/up", nil)
	if err != nil {
		return err
	}
	resp, err := client.Do(req)
	if err != nil {
		return err
	}
	resp.Body.Close()
	if resp.StatusCode != http.StatusOK {
		return fmt.Errorf("GET /up: %s", resp.Status)
	}
	return nil
}

// servesCert checks that the server's leaf certificate is the one in
// lineage (cert.pem), that it is valid now and that it names domain.
func servesCert(lineage []byte, domain string, now func() time.Time) func(tls.ConnectionState) error {
	return func(cs tls.ConnectionState) error {
		block, _ := pem.Decode(lineage)
		if block == nil {
			return errors.New("the panel's cert.pem holds no certificate")
		}
		if len(cs.PeerCertificates) == 0 || !bytes.Equal(cs.PeerCertificates[0].Raw, block.Bytes) {
			return errors.New("Nginx serves another certificate than the panel's")
		}
		leaf := cs.PeerCertificates[0]
		if t := now(); t.Before(leaf.NotBefore) || t.After(leaf.NotAfter) {
			return fmt.Errorf("the panel's certificate is valid from %s to %s", leaf.NotBefore, leaf.NotAfter)
		}
		return leaf.VerifyHostname(domain)
	}
}
