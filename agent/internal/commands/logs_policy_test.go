package commands_test

import (
	"context"
	"os"
	"reflect"
	"strings"
	"testing"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/commands"
	"github.com/mjood10tn/zimam/agent/internal/config"
	"github.com/mjood10tn/zimam/agent/internal/jobs"
	"github.com/mjood10tn/zimam/agent/internal/sites"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
)

// logs.policy stores the three values in agent.json, re-renders every
// rotation rule and the journald drop-in, and restarts journald (§11.4).
func TestPolicyStoresAndRerenders(t *testing.T) {
	d, ok := contract.Lookup("logs.policy")
	if !ok || d.Kind != contract.KindJob || !d.Audited || d.Subject(&contract.LogsPolicyParams{}) != "server" {
		t.Fatalf("logs.policy = %+v, %v", d, ok)
	}
	if l, ok := jobs.LimitsFor("logs.policy"); !ok || l != (jobs.Limits{MemoryMax: "256M", RuntimeMaxSec: 120}) {
		t.Errorf("limits %+v", l)
	}
	e := newPHPEnv(t)
	if err := sites.Save(e.p, sites.State{Name: "shop", Domain: "shop.example.com", Type: contract.SiteStatic, TemplateVersion: 1, Security: sites.DefaultSecurity()}); err != nil {
		t.Fatal(err)
	}
	if err := sites.Save(e.p, sites.State{Name: "app", Domain: "app.example.com", Type: contract.SiteLaravel, PHPVersion: "8.4", TemplateVersion: 2, Security: sites.DefaultSecurity()}); err != nil {
		t.Fatal(err)
	}
	for _, file := range []string{e.p.OwnLogrotateConf(), e.p.SiteLogrotateConf("app") + ".zimam-tmp", e.p.SiteLogrotateConf("shop") + ".zimam-tmp"} {
		e.run.Add(sysexec.Script{Path: "/usr/sbin/logrotate", Args: []string{"-d", "--state", e.p.LogrotateState(), file}})
	}
	e.run.Add(sysexec.Script{Path: "/usr/bin/systemctl", Args: []string{"restart", "systemd-journald"}})
	cfg, err := config.Load(e.p)
	if err != nil {
		t.Fatal(err)
	}
	h := commands.JobHandlers()["logs.policy"]
	if h == nil {
		t.Fatal("logs.policy has no job handler")
	}
	j := &jobs.Context{ID: "01JBX7Q3A1B2C3D4E5F6G7H8J9", Logf: t.Logf, Config: cfg, Paths: e.p, Run: e.run}
	p := contract.LogsPolicyParams{RetentionDays: 30, AuditRetentionDays: 730, SiteCapBytes: contract.SiteCapBytes(2 * contract.GiB)}
	res, err := h(context.Background(), j, &p)
	if err != nil {
		t.Fatal(err)
	}
	if res != contract.LogsPolicyResult(p) {
		t.Errorf("result %+v", res)
	}
	stored, err := config.Load(e.p)
	if err != nil {
		t.Fatal(err)
	}
	if stored.LogRetentionDays != 30 || stored.AuditRetentionDays != 730 || int64(stored.SiteLogCapBytes) != 2*contract.GiB {
		t.Errorf("agent.json = %+v", stored)
	}
	for path, want := range map[string]string{
		e.p.SiteLogrotateConf("shop"): "maxage 30",
		e.p.OwnLogrotateConf():        "maxage 730",
		e.p.JournaldDropIn():          "MaxRetentionSec=30day",
	} {
		b, err := os.ReadFile(path)
		if err != nil || !strings.Contains(string(b), want) {
			t.Errorf("%s = %q, %v; want %q", path, b, err, want)
		}
	}
	// A laravel site's rules keep rotating its storage's logs (R02-D8).
	if b, _ := os.ReadFile(e.p.SiteLogrotateConf("app")); !strings.Contains(string(b), "/home/s_app/site/shared/storage/logs/*.log {") || !strings.Contains(string(b), "maxage 30") {
		t.Errorf("the laravel site's rules:\n%s", b)
	}
	if b, _ := os.ReadFile(e.p.SiteLogrotateConf("shop")); strings.Contains(string(b), "shared/storage") {
		t.Errorf("the static site's rules rotate a Laravel log:\n%s", b)
	}
	if calls := e.calls(); len(calls) == 0 || calls[len(calls)-1] != "/usr/bin/systemctl restart systemd-journald" {
		t.Errorf("ran %v", calls)
	}
}

// Rules that fail their test leave agent.json as it was too: with the new
// values stored and the old rules live, every later repair would find the log
// policy not done and run into the same failure.
func TestFailedPolicyKeepsAgentJSON(t *testing.T) {
	e := newPHPEnv(t)
	e.run.Add(sysexec.Script{Path: "/usr/sbin/logrotate", AnyArgs: true, Result: sysexec.Result{ExitCode: 1, Stderr: []byte("error: bad rules")}})
	before, err := config.Load(e.p)
	if err != nil {
		t.Fatal(err)
	}
	j := &jobs.Context{ID: "01JBX7Q3A1B2C3D4E5F6G7H8J9", Logf: t.Logf, Config: before, Paths: e.p, Run: e.run}
	p := contract.LogsPolicyParams{RetentionDays: 30, AuditRetentionDays: 730, SiteCapBytes: contract.SiteCapBytes(2 * contract.GiB)}
	if _, err := commands.JobHandlers()["logs.policy"](context.Background(), j, &p); err == nil || !strings.Contains(err.Error(), "bad rules") {
		t.Fatalf("logs.policy = %v, want logrotate's failure", err)
	}
	after, err := config.Load(e.p)
	if err != nil {
		t.Fatal(err)
	}
	if !reflect.DeepEqual(after, before) {
		t.Errorf("agent.json = %+v, want it as before the failed job: %+v", after, before)
	}
}
