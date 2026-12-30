package main

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"io/fs"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"testing"
	"time"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/bootstrap"
	"github.com/mjood10tn/zimam/agent/internal/paths"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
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

// testBootstrap is a bootstrap under a temporary root whose directories step
// fails: it wants an owner the test isn't.
func testBootstrap(t *testing.T) (*bootstrap.Bootstrap, *sysexec.FakeRunner) {
	t.Helper()
	run := &sysexec.FakeRunner{}
	d := sysexec.Deps{Paths: paths.Paths{Root: t.TempDir()}, Run: run, Logf: t.Logf, Now: time.Now}
	return &bootstrap.Bootstrap{Deps: d, IDs: bootstrap.IDs{RootUID: os.Getuid() + 1}}, run
}

func tree(t *testing.T, root string) []string {
	t.Helper()
	var names []string
	if err := filepath.WalkDir(root, func(path string, _ fs.DirEntry, err error) error {
		names = append(names, path)
		return err
	}); err != nil {
		t.Fatal(err)
	}
	return names
}

// An install run again waits while a panel restore runs, as a repair does
// (v0.9.0 D9): stopped while waiting, it runs and writes nothing.
func TestBootstrapWaitsForPanelRestore(t *testing.T) {
	b, run := testBootstrap(t)
	if err := os.MkdirAll(b.Deps.Paths.LocksDir(), 0o700); err != nil {
		t.Fatal(err)
	}
	unlock, err := sysexec.Lock(context.Background(), b.Deps.Paths.PanelRestoreLock())
	if err != nil {
		t.Fatal(err)
	}
	defer unlock()
	before := tree(t, b.Deps.Paths.Root)
	ctx, cancel := context.WithTimeout(context.Background(), 300*time.Millisecond)
	defer cancel()
	_, err = runAfterPanelRestore(ctx, b, bootstrap.Options{Version: "1.2.3"})
	if !errors.Is(err, context.DeadlineExceeded) || len(run.Calls()) != 0 {
		t.Errorf("err = %v, %d calls; want the wait cut short", err, len(run.Calls()))
	}
	if after := tree(t, b.Deps.Paths.Root); !slices.Equal(before, after) {
		t.Errorf("wrote %q, had %q", after, before)
	}
}

// A first install has no locks folder yet.
func TestBootstrapWithoutLocksDir(t *testing.T) {
	b, _ := testBootstrap(t)
	_, err := runAfterPanelRestore(context.Background(), b, bootstrap.Options{Version: "1.2.3"})
	var se *bootstrap.StepError
	if !errors.As(err, &se) || se.Step != "directories" {
		t.Fatalf("err = %v; want the run to reach the directories step", err)
	}
}

// A restore cut short leaves a swap to be undone: no run, repair or not, may
// migrate the panel's database or write a unit before it is.
func TestBootstrapRefusesUnfinishedPanelRestore(t *testing.T) {
	for _, repair := range []bool{false, true} {
		b, run := testBootstrap(t)
		p := b.Deps.Paths
		if err := os.MkdirAll(filepath.Dir(p.PanelRestoreRecord()), 0o700); err != nil {
			t.Fatal(err)
		}
		if err := os.WriteFile(p.PanelRestoreRecord(), []byte(`{"at":"2026-12-30T10:00:00Z","outcome":"pending"}`), 0o600); err != nil {
			t.Fatal(err)
		}
		writeBackupPlan(t, p)
		_, err := runAfterPanelRestore(context.Background(), b, bootstrap.Options{Repair: repair, Version: "1.2.3"})
		var ae *contract.AgentError
		if !errors.As(err, &ae) || ae.Code != contract.ErrConflict || len(run.Calls()) != 0 {
			t.Errorf("repair %v: err = %v, %d calls; want the refusal and nothing run", repair, err, len(run.Calls()))
		}
	}
}

// writeBackupPlan gives a repair a plan whose units it would refresh.
func writeBackupPlan(t *testing.T, p paths.Paths) {
	t.Helper()
	for _, dir := range []string{filepath.Dir(p.BackupPlansState()), p.SystemdUnitDir()} {
		if err := os.MkdirAll(dir, 0o755); err != nil {
			t.Fatal(err)
		}
	}
	plans, err := json.Marshal(map[string]any{"plans": []contract.BackupPlanParams{{ID: "nightly", Destination: "offsite",
		Panel: true, Schedule: "daily 03:30", Retention: contract.Retention{KeepLast: 7}}}})
	if err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(p.BackupPlansState(), plans, 0o600); err != nil {
		t.Fatal(err)
	}
}

// A repair also brings the backup plans' units up to date. That failing (here
// systemd-analyze does) never fails the repair, which an upgrade needs.
func TestRepairRefreshesBackupPlans(t *testing.T) {
	b, run := testBootstrap(t)
	p := b.Deps.Paths
	writeBackupPlan(t, p)
	_, err := runAfterPanelRestore(context.Background(), b, bootstrap.Options{Repair: true, Version: "1.2.3"})
	if err == nil || !strings.Contains(err.Error(), "a repair needs an installed server") {
		t.Errorf("err = %v, want the repair's own", err)
	}
	if calls := run.Calls(); len(calls) == 0 || !slices.Contains(calls[0].Args, p.SystemdUnit("zimam-backup-nightly.service")) {
		t.Errorf("calls %+v, want the plan's unit verified", calls)
	}
}
