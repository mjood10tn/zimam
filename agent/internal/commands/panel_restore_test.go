package commands

import (
	"testing"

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
