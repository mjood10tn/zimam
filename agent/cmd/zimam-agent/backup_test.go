package main

import (
	"bytes"
	"context"
	"os"
	"strings"
	"testing"
	"time"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/audit"
	"github.com/mjood10tn/zimam/agent/internal/backup"
	"github.com/mjood10tn/zimam/agent/internal/paths"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
)

// A timer's run is audited as cli:root whatever its outcome; a run that
// finds its plan running is skipped with exit 0, and audited too.
func TestCLIRunIsAudited(t *testing.T) {
	p := paths.Paths{Root: t.TempDir()}
	for _, dir := range []string{p.LogDir(), p.LocksDir()} {
		if err := os.MkdirAll(dir, 0o700); err != nil {
			t.Fatal(err)
		}
	}
	d := sysexec.Deps{Paths: p, Run: sysexec.NewFakeRunner(), Logf: t.Logf, Now: time.Now}
	run := func() (int, string) {
		var stderr bytes.Buffer
		code := runBackup(context.Background(), d, backup.RunEnv{LogGID: -1}, audit.Writer{Paths: p}, "nightly", &stderr)
		return code, stderr.String()
	}
	if code, stderr := run(); code != 1 || !strings.Contains(stderr, "nightly doesn't exist") {
		t.Errorf("a missing plan: exit %d, %q", code, stderr)
	}
	// A held lock makes the real run wait a minute before it answers busy;
	// package backup tests that.
	old := runPlan
	runPlan = func(context.Context, sysexec.Deps, backup.RunEnv, contract.PlanID, contract.BackupTrigger) (contract.BackupRunResult, error) {
		return contract.BackupRunResult{}, &contract.AgentError{Code: contract.ErrBusy, Message: "backup plan nightly is running"}
	}
	t.Cleanup(func() { runPlan = old })
	if code, stderr := run(); code != 0 || !strings.Contains(stderr, "skipped") {
		t.Errorf("a running plan: exit %d, %q", code, stderr)
	}
	entries := readAudit(t, p)
	if len(entries) != 2 {
		t.Fatalf("audit has %d entries, want 2", len(entries))
	}
	for i, want := range []string{"error:not_found", "error:busy"} {
		e := entries[i]
		params, _ := e["params"].(map[string]any)
		if e["actor"] != "cli:root" || e["command"] != "backup run" || e["outcome"] != want || params["plan"] != "nightly" {
			t.Errorf("entry %d = %v, want cli:root backup run nightly %s", i, e, want)
		}
	}
}

// The timer's run has a deadline, before the plan's service is stopped after
// 6 hours: the parts' time limits come from it.
func TestCLIRunHasADeadline(t *testing.T) {
	p := paths.Paths{Root: t.TempDir()}
	for _, dir := range []string{p.LogDir(), p.LocksDir()} {
		if err := os.MkdirAll(dir, 0o700); err != nil {
			t.Fatal(err)
		}
	}
	var left time.Duration
	old := runPlan
	runPlan = func(ctx context.Context, _ sysexec.Deps, _ backup.RunEnv, _ contract.PlanID, _ contract.BackupTrigger) (contract.BackupRunResult, error) {
		if end, ok := ctx.Deadline(); ok {
			left = time.Until(end)
		}
		return contract.BackupRunResult{}, nil
	}
	t.Cleanup(func() { runPlan = old })
	d := sysexec.Deps{Paths: p, Run: sysexec.NewFakeRunner(), Logf: t.Logf, Now: time.Now}
	if code := runBackup(context.Background(), d, backup.RunEnv{LogGID: -1}, audit.Writer{Paths: p}, "nightly", new(bytes.Buffer)); code != 0 {
		t.Errorf("exit %d", code)
	}
	if left <= 5*time.Hour+59*time.Minute || left >= 6*time.Hour {
		t.Errorf("the run has %s, want a little under 6h", left)
	}
}

func TestBackupRunUsage(t *testing.T) {
	for _, args := range [][]string{nil, {"Nightly"}, {"a", "b"}} {
		var stderr bytes.Buffer
		if code := backupRun(args, nil, nil, &stderr); code != exitUsage {
			t.Errorf("%q: exit %d, want usage", args, code)
		}
	}
}
