package commands

import (
	"testing"

	"github.com/mjood10tn/zimam/agent/internal/jobs"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
)

func TestNewAddsJobCommands(t *testing.T) {
	if h := New(sysexec.Deps{}, nil); len(h) != 20 || h["backup.plans"] == nil || h["ssh.status"] == nil || h["zimam.updates"] == nil || h["change.confirm"] == nil || h["change.revert"] == nil || h["firewall.status"] == nil || h["fail2ban.status"] == nil || h["backup.destination.keys"] == nil || h["backup.runs"] == nil || h["backup.list"] == nil || h["site.workers.status"] == nil || h["agent.version"] == nil || h["system.status"] == nil || h["system.metrics"] == nil || h["logs.list"] == nil || h["logs.read"] == nil || h["site.releases"] == nil || h["site.env.read"] == nil || h["db.list"] == nil || h["site.list"] == nil {
		t.Errorf("New(d, nil) has %d handlers, want only the reads, change.confirm and change.revert: agent.version, system.status, system.metrics, logs.list, logs.read, site.releases, site.env.read, site.list, db.list, site.workers.status, backup.destination.keys, backup.runs, backup.list, backup.plans and zimam.updates", len(h))
	}
	m := &jobs.Manager{Handlers: map[string]jobs.Handler{"php.default": nil}}
	h := New(sysexec.Deps{}, m)
	for _, name := range []string{"agent.version", "system.status", "system.metrics", "site.releases", "site.env.read", "db.list", "job.status", "job.follow", "job.cancel", "php.default"} {
		if h[name] == nil {
			t.Errorf("New(d, m) has no handler for %s", name)
		}
	}
}

func TestMySQLInstallHasAHandlerAndNoPrecheck(t *testing.T) {
	if JobHandlers()["mysql.install"] == nil {
		t.Error("JobHandlers has no mysql.install")
	}
	if _, ok := Prechecks(sysexec.Deps{})["mysql.install"]; ok {
		t.Error("mysql.install has a precheck: running it again must converge, not conflict")
	}
}

func TestValkeyInstallHasAHandlerAndNoPrecheck(t *testing.T) {
	if JobHandlers()["valkey.install"] == nil {
		t.Error("JobHandlers has no valkey.install")
	}
	if _, ok := Prechecks(sysexec.Deps{})["valkey.install"]; ok {
		t.Error("valkey.install has a precheck: running it again must converge, not conflict")
	}
}
