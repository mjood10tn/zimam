package commands_test

import (
	"context"
	"os"
	"testing"
	"time"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/commands"
	"github.com/mjood10tn/zimam/agent/internal/config"
	"github.com/mjood10tn/zimam/agent/internal/jobs"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
)

// logs.policy and php.default rewrite agent.json under the config lock, as
// zimam.auto_patch does, so a change made while they wait isn't lost to a
// load-change-save that started before it.
func TestConfigWritersTakeTheConfigLock(t *testing.T) {
	for _, tc := range []struct {
		command string
		params  contract.Params
		script  []sysexec.Script
		check   func(config.Agent) bool
	}{
		{"php.default", &contract.PHPVersionParams{Version: "8.3"}, alternatives("8.3", true, true),
			func(c config.Agent) bool { return c.DefaultPHP == "8.3" }},
		{"logs.policy", &contract.LogsPolicyParams{RetentionDays: 30, AuditRetentionDays: 730, SiteCapBytes: contract.SiteCapBytes(contract.GiB)}, nil,
			func(c config.Agent) bool { return c.LogRetentionDays == 30 }},
	} {
		t.Run(tc.command, func(t *testing.T) {
			e := newPHPEnv(t)
			for _, s := range tc.script {
				e.run.Add(s)
			}
			e.run.Add(sysexec.Script{Path: "/usr/sbin/logrotate", Args: []string{"-d", "--state", e.p.LogrotateState(), e.p.OwnLogrotateConf()}})
			e.run.Add(sysexec.Script{Path: "/usr/bin/systemctl", Args: []string{"restart", "systemd-journald"}})
			if err := os.MkdirAll(e.p.LocksDir(), 0o700); err != nil {
				t.Fatal(err)
			}
			unlock, err := sysexec.Lock(context.Background(), e.p.ConfigLock())
			if err != nil {
				t.Fatal(err)
			}
			cfg, err := config.Load(e.p)
			if err != nil {
				t.Fatal(err)
			}
			j := &jobs.Context{ID: "01JBX7Q3A1B2C3D4E5F6G7H8J9", Logf: t.Logf, Config: cfg, Paths: e.p, Run: e.run}
			done := make(chan error, 1)
			go func() {
				_, err := commands.JobHandlers()[tc.command](context.Background(), j, tc.params)
				done <- err
			}()
			time.Sleep(300 * time.Millisecond) // the job has loaded agent.json, unless it waits
			cfg.AutoPatch = &contract.AutoPatch{Enabled: true, WindowStart: "04:00", WindowHours: 2}
			if err := config.Save(e.p, cfg); err != nil {
				t.Fatal(err)
			}
			unlock()
			if err := <-done; err != nil {
				t.Fatal(err)
			}
			got, err := config.Load(e.p)
			if err != nil {
				t.Fatal(err)
			}
			if !tc.check(got) || got.AutoPatch == nil || !got.AutoPatch.Enabled {
				t.Errorf("agent.json = %+v; want both the job's change and the one made while it waited", got)
			}
		})
	}
}
