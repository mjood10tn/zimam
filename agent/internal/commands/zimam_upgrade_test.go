package commands

import (
	"context"
	"encoding/json"
	"os"
	"strings"
	"testing"

	"github.com/mjood10tn/zimam/agent/internal/config"
	"github.com/mjood10tn/zimam/agent/internal/paths"
	"github.com/mjood10tn/zimam/agent/internal/release"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
	"github.com/mjood10tn/zimam/agent/internal/upgrade"
)

// The runs over SSH are in zimam.updates only: the jobs that share its other
// fields answer as they always did.
func TestOnlyZimamUpdatesAnswersCLIRuns(t *testing.T) {
	p := paths.Paths{Root: t.TempDir()}
	for _, dir := range []string{p.StateDir(), p.ConfigDir()} {
		if err := os.MkdirAll(dir, 0o700); err != nil {
			t.Fatal(err)
		}
	}
	cfg := config.New("panel.example.com", "8.5", "8.5")
	if err := config.Save(p, cfg); err != nil {
		t.Fatal(err)
	}
	st := release.State{Installed: release.Installed{Version: "0.7.0"}, Floor: "0.7.0"}
	if err := st.Save(p); err != nil {
		t.Fatal(err)
	}
	run := `{"from":"0.7.0","to":"0.7.1","status":"failed","message":"health","started_at":"2026-11-25T12:00:00Z","finished_at":"2026-11-25T12:01:00Z"}`
	if err := os.WriteFile(p.CLIRuns(), []byte("["+run+"]"), 0o600); err != nil {
		t.Fatal(err)
	}
	answer, err := zimamUpdates(sysexec.Deps{Paths: p})(context.Background(), nil)
	if err != nil {
		t.Fatal(err)
	}
	if b, _ := json.Marshal(answer); !strings.Contains(string(b), `"cli_runs":[`+run+`]`) {
		t.Errorf("zimam.updates answered %s", b)
	}
	shared, err := upgrade.Updates(p, cfg, release.Version) // what refresh_updates and channel return
	if err != nil {
		t.Fatal(err)
	}
	if b, _ := json.Marshal(shared); strings.Contains(string(b), "0.7.1") {
		t.Errorf("the jobs answer %s", b)
	}
}
