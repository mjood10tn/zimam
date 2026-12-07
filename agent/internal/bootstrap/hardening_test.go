package bootstrap

import (
	"context"
	"crypto/tls"
	"crypto/x509"
	"encoding/pem"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"github.com/mjood10tn/zimam/agent/internal/config"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
)

// SetupLink returns only a link to this server's panel domain, and only
// the allowlist line after it with control characters taken out, so a
// compromised zimam can't send escape sequences to root's terminal
// (R07-D16).
func TestSetupLinkPrintedOnlyWhenValid(t *testing.T) {
	const token = "abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQ"
	for _, tc := range []struct {
		name, out string
		ok        bool
	}{
		{"valid", "https://panel.example.com/setup/" + token + "\nPanel IP allowlist: empty\nmore\n", true},
		{"escape in the host", "https://panel\x1b]0;x\x07.example.com/setup/" + token + "\n", false},
		{"another host", "https://evil.example.net/setup/" + token + "\n", false},
		{"short token", "https://panel.example.com/setup/abc\n", false},
	} {
		t.Run(tc.name, func(t *testing.T) {
			run := sysexec.NewFakeRunner(setupLinkScript(tc.out))
			d := sysexec.Deps{Run: run, Config: config.New("panel.example.com", "8.5", "8.5"), Logf: t.Logf, Now: time.Now}
			out, link, err := SetupLink(context.Background(), d, false)
			if !tc.ok {
				if err == nil || link != "" || out != nil {
					t.Fatalf("SetupLink = %q, %q, %v; want it refused", out, link, err)
				}
				return
			}
			if err != nil || link != "https://panel.example.com/setup/"+token || string(out) != link+"\nPanel IP allowlist: empty\n" {
				t.Fatalf("SetupLink = %q, %q, %v", out, link, err)
			}
		})
	}
	run := sysexec.NewFakeRunner(setupLinkScript("https://panel.example.com/setup/" + token + "\nPanel IP allowlist: \x1b[2J10.0.0.0/8\x9b\n"))
	out, _, err := SetupLink(context.Background(), sysexec.Deps{Run: run, Config: config.New("panel.example.com", "8.5", "8.5")}, false)
	if err != nil || strings.ContainsAny(string(out), "\x1b\x9b") || !strings.HasSuffix(string(out), "Panel IP allowlist: [2J10.0.0.0/8\n") {
		t.Errorf("SetupLink = %q, %v; want the allowlist line without control characters", out, err)
	}
}

// A re-run that finds the panel's certificate record but not its lineage
// (a renewal gone wrong, a restored backup) keeps the HTTPS vhost instead
// of falling back to HTTP until certApply gets a certificate again
// (R07-D16).
func TestPanelVhostStaysHTTPSWithCertRecord(t *testing.T) {
	w := newWorld(t)
	w.mustRun(opts())
	https := mustRead(t, w.p.NginxPanelAvailable())
	if !strings.Contains(https, "listen 443 ssl;") {
		t.Fatal("the install didn't switch the panel to HTTPS")
	}
	if err := os.Remove(w.p.LetsEncryptCert("zimam-panel")); err != nil {
		t.Fatal(err)
	}
	cfg, err := config.Load(w.p)
	if err != nil {
		t.Fatal(err)
	}
	if err := os.Remove(w.p.PanelPool(cfg.PanelPHP)); err != nil { // the panel-site step runs again
		t.Fatal(err)
	}
	w.sys.fail = func(c sysexec.Cmd) error {
		if c.Path == "/usr/bin/certbot" {
			return &sysexec.ExitError{Path: c.Path, Code: 1, Stderr: []byte("Timeout during connect")}
		}
		return nil
	}
	if _, err := w.b.Run(context.Background(), Options{Repair: true}); err == nil {
		t.Fatal("the repair passed without a certificate")
	}
	if got := mustRead(t, w.p.NginxPanelAvailable()); got != https {
		t.Errorf("the panel vhost went back to HTTP:\n%s", got)
	}
}

// setupLinkScript answers zimam:setup-link with out.
func setupLinkScript(out string) sysexec.Script {
	return sysexec.Script{Path: "/usr/sbin/runuser", Args: []string{"-u", "zimam", "--", "/usr/bin/php8.5", "/home/zimam/panel/current/artisan", "zimam:setup-link"}, Result: sysexec.Result{Stdout: []byte(out)}}
}

// The HTTPS check trusts the panel's own lineage, not a CA pool: a test CA
// (e2e's Pebble) issues from a root the server doesn't trust. Nginx must
// serve that certificate, valid now and for the panel's name.
func TestPanelHTTPSCheckMatchesLineage(t *testing.T) {
	dir := t.TempDir()
	mine, other := filepath.Join(dir, "mine.pem"), filepath.Join(dir, "other.pem")
	writeCert(t, mine)
	writeCert(t, other)
	leaf := func(path string) tls.ConnectionState {
		block, _ := pem.Decode([]byte(mustRead(t, path)))
		c, err := x509.ParseCertificate(block.Bytes)
		if err != nil {
			t.Fatal(err)
		}
		return tls.ConnectionState{PeerCertificates: []*x509.Certificate{c}}
	}
	lineage := []byte(mustRead(t, mine))
	at := func(d time.Duration) func() time.Time { return func() time.Time { return testNow.Add(d) } }
	if err := servesCert(lineage, testDomain, at(time.Hour))(leaf(mine)); err != nil {
		t.Errorf("the lineage's own certificate: %v", err)
	}
	for name, err := range map[string]error{
		"another certificate": servesCert(lineage, testDomain, at(time.Hour))(leaf(other)),
		"expired":             servesCert(lineage, testDomain, at(200*24*time.Hour))(leaf(mine)),
		"another name":        servesCert(lineage, "evil.example.net", at(time.Hour))(leaf(mine)),
	} {
		if err == nil {
			t.Errorf("%s passed", name)
		}
	}
}
