package bootstrap

import (
	"context"
	"crypto/tls"
	"crypto/x509"
	"fmt"
	"net"
	"net/http"
	"os"
	"time"

	"zimam/agent/internal/sysexec"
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
	if _, err := os.Stat(d.Paths.LetsEncryptCert("zimam-panel")); err == nil {
		scheme, port = "https", "443"
		roots, err := x509.SystemCertPool()
		if err != nil {
			return err
		}
		if d.Config.ACMECABundle != "" { // a test CA (e2e's Pebble)
			if pem, err := os.ReadFile(d.Config.ACMECABundle); err == nil {
				roots.AppendCertsFromPEM(pem)
			}
		}
		tr.TLSClientConfig = &tls.Config{ServerName: domain, RootCAs: roots}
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
