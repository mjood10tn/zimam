package upgrade

import (
	"bufio"
	"context"
	"crypto/tls"
	"crypto/x509"
	"encoding/json"
	"errors"
	"fmt"
	"net"
	"net/http"
	"os"
	"time"

	"zimam/agent/internal/jobs"
	"zimam/agent/internal/sysexec"
)

const (
	healthWait  = 90 * time.Second // the restarted agent and panel get this long
	healthEvery = 2 * time.Second
)

// Healthy is the upgrade's health check (R07-D7 step 7), the e2e repair
// scenario's: the agent answers agent.version on its socket with the new
// version, the panel answers GET /up with 200 over 127.0.0.1 with its own
// Host, and maintenance runs.
func Healthy(d Deps) func(ctx context.Context, version string) error {
	return func(ctx context.Context, version string) error {
		if err := retry(ctx, func() error { return agentAnswers(ctx, d, version) }); err != nil {
			return fmt.Errorf("the agent: %w", err)
		}
		if err := retry(ctx, func() error { return panelAnswers(ctx, d) }); err != nil {
			return fmt.Errorf("the panel: %w", err)
		}
		if _, err := d.Run.Run(ctx, sysexec.Cmd{Path: systemctl, Args: []string{"start", "zimam-maintenance.service"}}); err != nil {
			return fmt.Errorf("maintenance: %w", err)
		}
		return nil
	}
}

func retry(ctx context.Context, f func() error) error {
	deadline := time.Now().Add(healthWait)
	for {
		err := f()
		if err == nil || time.Now().After(deadline) {
			return err
		}
		select {
		case <-ctx.Done():
			return errors.Join(err, ctx.Err())
		case <-time.After(healthEvery):
		}
	}
}

// agentAnswers asks the agent's socket for agent.version.
func agentAnswers(ctx context.Context, d Deps, version string) error {
	var dialer net.Dialer
	conn, err := dialer.DialContext(ctx, "unix", d.Paths.Socket())
	if err != nil {
		return err
	}
	defer conn.Close()
	conn.SetDeadline(time.Now().Add(10 * time.Second))
	req, _ := json.Marshal(map[string]any{
		"v": 1, "id": jobs.NewULID(time.Now()), "command": "agent.version", "actor": "upgrade", "params": map[string]any{},
	})
	if _, err := conn.Write(append(req, '\n')); err != nil {
		return err
	}
	line, err := bufio.NewReader(conn).ReadBytes('\n')
	if err != nil {
		return err
	}
	var resp struct {
		OK   bool `json:"ok"`
		Data struct {
			Version string `json:"version"`
		} `json:"data"`
	}
	if err := json.Unmarshal(line, &resp); err != nil || !resp.OK {
		return fmt.Errorf("agent.version answered %q", line)
	}
	if resp.Data.Version != version {
		return fmt.Errorf("agent.version is %s, not %s", resp.Data.Version, version)
	}
	return nil
}

// panelAnswers sends GET /up to Nginx on 127.0.0.1 with the panel's Host:
// over HTTPS, checked against the panel's name, once its certificate
// exists; over HTTP before.
func panelAnswers(ctx context.Context, d Deps) error {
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
