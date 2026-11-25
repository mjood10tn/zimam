package main

import (
	"bytes"
	"strings"
	"testing"
)

func TestBootstrapNeedsPanelDomain(t *testing.T) {
	for _, args := range [][]string{
		nil,
		{"--panel-domain", "not a domain"},
		{"--panel-domain", "panel.example.com", "--php", "7.4"},
		{"--panel-domain", "panel.example.com", "--version", "v1"},
		{"--panel-domain", "panel.example.com", "--other"},
		{"--panel-domain", "panel.example.com", "extra"},
	} {
		code, stdout, stderr := runCapture(append([]string{"bootstrap"}, args...))
		if code != exitUsage || stdout != "" || !strings.Contains(stderr, "usage: zimam-agent bootstrap") {
			t.Errorf("bootstrap %q: exit %d, stdout %q, stderr %q; want usage", args, code, stdout, stderr)
		}
	}
}

func TestBootstrapParsesEveryFlag(t *testing.T) {
	var stderr bytes.Buffer
	o, ok := bootstrapOptions([]string{
		"--panel-domain", "panel.example.com", "--email", "admin@example.com", "--php", "8.4", "--version", "1.2.3",
		"--acme-server", "https://pebble:14000/dir", "--acme-ca-bundle", "/root/pebble-ca.pem", "--yes",
	}, &stderr)
	if !ok {
		t.Fatalf("refused: %s", stderr.String())
	}
	if o.PanelDomain != "panel.example.com" || o.Email != "admin@example.com" || o.PHP != "8.4" || o.Version != "1.2.3" ||
		o.ACMEServer != "https://pebble:14000/dir" || o.ACMECABundle != "/root/pebble-ca.pem" {
		t.Fatalf("options %+v", o)
	}
}

// --repair (R07-D7) stands alone: the install flags come from agent.json.
func TestBootstrapRepairFlag(t *testing.T) {
	var stderr strings.Builder
	o, ok := bootstrapOptions([]string{"--repair"}, &stderr)
	if !ok || !o.Repair || o.PanelDomain != "" {
		t.Fatalf("--repair: %+v, %v, %s", o, ok, stderr.String())
	}
	for _, args := range [][]string{
		{"--repair", "--panel-domain", "panel.example.com"},
		{"--repair", "extra"},
		{"--repair", "--yes"},
	} {
		if _, ok := bootstrapOptions(args, &stderr); ok {
			t.Errorf("%q was accepted", args)
		}
	}
}
