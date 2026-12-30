package main

import (
	"context"
	"os"
	"strings"
	"testing"

	"github.com/mjood10tn/zimam/agent/internal/paths"
)

func TestUpgradeUsage(t *testing.T) {
	for _, args := range [][]string{{"upgrade"}, {"upgrade", "0.7.1", "extra"}, {"upgrade", "../0.1.0"}, {"upgrade", "v0.7.1"}} {
		code, _, stderr := runCapture(args)
		if code != exitUsage || stderr == "" {
			t.Errorf("%q: exit %d, %q", args, code, stderr)
		}
	}
	if code, _, stderr := runCapture([]string{"upgrade", "0.7.1"}); code == 0 || !strings.Contains(stderr, "zimam.upgrade") {
		t.Errorf("as a test user: exit %d, %q", code, stderr)
	}
}

func TestRollbackUsage(t *testing.T) {
	if code, _, stderr := runCapture([]string{"rollback", "0.7.0"}); code != exitUsage || !strings.Contains(stderr, "usage") {
		t.Errorf("rollback 0.7.0: exit %d, %q", code, stderr)
	}
	if code, _, stderr := runCapture([]string{"rollback"}); code == 0 || !strings.Contains(stderr, "zimam.rollback") {
		t.Errorf("as a test user: exit %d, %q", code, stderr)
	}
}

// A run killed during its download leaves nothing pending in release.json,
// and is settled all the same.
func TestRecoverUpgradeSettlesAKilledRun(t *testing.T) {
	p := paths.Paths{Root: t.TempDir()}
	if err := os.MkdirAll(p.StateDir(), 0o700); err != nil {
		t.Fatal(err)
	}
	var stderr strings.Builder
	recoverUpgrade(context.Background(), p, &stderr)
	if stderr.Len() != 0 {
		t.Fatalf("nothing to recover, yet: %s", stderr.String())
	}
	if err := os.WriteFile(p.CLIRuns(), []byte(`[{"from":"0.7.0","to":"0.7.1","status":"running","started_at":"2026-11-25T12:00:00Z"}]`), 0o600); err != nil {
		t.Fatal(err)
	}
	// It goes on, as far as the agent.json this server doesn't have.
	recoverUpgrade(context.Background(), p, &stderr)
	if !strings.Contains(stderr.String(), "agent.json") {
		t.Errorf("a killed run wasn't looked at: %q", stderr.String())
	}
}
