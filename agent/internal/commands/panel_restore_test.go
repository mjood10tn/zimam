package commands

import (
	"context"
	"errors"
	"os"
	"path/filepath"
	"testing"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/jobs"
	"github.com/mjood10tn/zimam/agent/internal/paths"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
)

func TestPanelRestoreHasAHandlerAndAPrecheck(t *testing.T) {
	if JobHandlers()["panel.restore"] == nil {
		t.Error("JobHandlers has no panel.restore")
	}
	if Prechecks(sysexec.Deps{})["panel.restore"] == nil {
		t.Error("panel.restore has no precheck: a restore that needs no download to refuse must refuse at once")
	}
}

// Neither an upgrade nor a rollback starts while a panel restore's record
// says pending (v0.9.0 D9).
func TestUpgradeRefusedWhilePanelRestorePending(t *testing.T) {
	p := paths.Paths{Root: t.TempDir()}
	if err := os.MkdirAll(filepath.Dir(p.PanelRestoreRecord()), 0o700); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(p.PanelRestoreRecord(), []byte(`{"at":"2026-12-22T10:00:00Z","outcome":"pending"}`), 0o600); err != nil {
		t.Fatal(err)
	}
	pre := Prechecks(sysexec.Deps{Paths: p})
	for _, name := range []string{"zimam.upgrade", "zimam.rollback"} {
		var ae *contract.AgentError
		if err := pre[name](context.Background(), nil); !errors.As(err, &ae) || ae.Code != contract.ErrConflict {
			t.Errorf("%s precheck = %v", name, err)
		}
		if _, err := JobHandlers()[name](context.Background(), &jobs.Context{Paths: p}, &contract.ZimamUpgradeParams{}); !errors.As(err, &ae) {
			t.Errorf("%s job = %v", name, err)
		}
	}
}
