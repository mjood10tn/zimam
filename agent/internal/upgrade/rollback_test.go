package upgrade

import (
	"context"
	"errors"
	"os"
	"slices"
	"strings"
	"testing"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/release"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
)

// upgraded is a world that upgraded from 0.7.0 to 0.7.1, now running 0.7.1.
func upgraded(t *testing.T) *world {
	t.Helper()
	w := newWorld(t)
	w.mustUpgrade()
	w.d.Running = to
	w.run.calls = nil
	w.logs.Reset()
	return w
}

func (w *world) rollback() (contract.UpgradeResult, error) {
	return Rollback(context.Background(), w.d)
}

func wantConflict(t *testing.T, err error, want string) {
	t.Helper()
	var ae *contract.AgentError
	if !errors.As(err, &ae) || ae.Code != contract.ErrConflict || !strings.Contains(ae.Message, want) {
		t.Fatalf("err = %v, want a conflict saying %q", err, want)
	}
}

func TestRollbackSwapsToKept(t *testing.T) {
	w := upgraded(t)
	res, err := w.rollback()
	if err != nil {
		t.Fatalf("rollback: %v\n%s", err, w.logs)
	}
	if res != (contract.UpgradeResult{From: to, To: from}) {
		t.Fatalf("result %+v", res)
	}
	if got := readFile(t, w.p.AgentBinary()); got != "agent "+from {
		t.Errorf("the agent binary is %q", got)
	}
	if got := w.current(); got != "releases/"+from {
		t.Errorf("current is %q", got)
	}
	st := w.state()
	if st.Installed.Version != from || st.Installed.Panel != from || st.Previous != nil || st.Pending != nil {
		t.Errorf("release.json %+v", st)
	}
	if n := w.run.ran("/usr/bin/systemctl restart zimam-agent.service zimam-panel-queue.service"); n != 1 {
		t.Errorf("commands %q", w.run.commands())
	}
	if entries, _ := os.ReadDir(w.p.AgentKeepDir()); len(entries) != 0 {
		t.Errorf("binaries still kept after the rollback: %v", entries)
	}
	want := []string{"verify", "stage-agent", "swap", "repair", "health", "record"}
	if got := w.steps(); !slices.Equal(got, want) {
		t.Errorf("steps %q, want %q", got, want)
	}
}

// A rollback may go below the floor, once, and leaves it where it was
// (R07-D5): the newer release is still the newest the server ran.
func TestRollbackLeavesFloor(t *testing.T) {
	w := upgraded(t)
	if _, err := w.rollback(); err != nil {
		t.Fatal(err)
	}
	if st := w.state(); st.Floor != to {
		t.Fatalf("floor %s after the rollback, want %s", st.Floor, to)
	}
	// So 0.7.0 can't be "upgraded" back to through anything but a newer release.
	w.d.Running = from
	if _, err := Run(context.Background(), w.d, "0.7.0"); err == nil {
		t.Fatal("an upgrade to the rolled-back release itself went ahead")
	}
}

func TestSecondRollbackRefused(t *testing.T) {
	w := upgraded(t)
	if _, err := w.rollback(); err != nil {
		t.Fatal(err)
	}
	w.d.Running = from
	w.run.calls = nil
	_, err := w.rollback()
	wantConflict(t, err, "no earlier release is kept")
	if n := len(w.run.commands()); n != 0 {
		t.Errorf("ran %q", w.run.commands())
	}
	// A server that never upgraded has nothing kept either.
	_, err = Rollback(context.Background(), newWorld(t).d)
	wantConflict(t, err, "no earlier release is kept")
}

// The panel's database isn't rolled back; migrations are additive within a
// minor only (R07-D8), so an older minor's panel never runs on it.
func TestRollbackAcrossMinorRefused(t *testing.T) {
	w := upgraded(t)
	st := w.state()
	st.Previous = &release.Installed{Version: "0.6.4", Panel: "0.6.4"}
	if err := st.Save(w.p); err != nil {
		t.Fatal(err)
	}
	writeFile(t, w.p.AgentKept("0.6.4"), "agent 0.6.4", 0o755)
	_, err := w.rollback()
	wantConflict(t, err, "older minor")
	if got := readFile(t, w.p.AgentBinary()); got != "agent "+to {
		t.Errorf("the agent binary is %q", got)
	}
}

func TestRollbackNeedsWhatItSwapsTo(t *testing.T) {
	w := upgraded(t)
	os.Remove(w.p.AgentKept(from))
	_, err := w.rollback()
	wantConflict(t, err, "kept agent")
	w = upgraded(t)
	os.RemoveAll(w.help.path("panel/releases/" + from))
	_, err = w.rollback()
	wantConflict(t, err, "panel release")
}

// A rollback whose job ends during the repair puts the newer release back.
func TestRollbackPutsNewerBackWhenItsJobEnds(t *testing.T) {
	for _, stopped := range []bool{false, true} {
		w := upgraded(t)
		ctx, cancel := w.endsInRepair(stopped)
		defer cancel()
		_, err := Rollback(ctx, w.d)
		wantStep(t, err, "repair")
		if st := w.state(); st.Installed.Version != to || st.Previous == nil || st.Previous.Version != from || st.Pending != nil {
			t.Errorf("stopped %v: release.json %+v", stopped, st)
		}
		if got := readFile(t, w.p.AgentBinary()); got != "agent "+to || w.current() != "releases/"+to {
			t.Errorf("stopped %v: the agent is %q and current %q", stopped, got, w.current())
		}
	}
}

// The previous release converges the server with its own agent.
func TestRollbackRunsPreviousRepair(t *testing.T) {
	w := upgraded(t)
	var binary string
	var st release.State
	w.run.seen = func(c sysexec.Cmd) {
		if c.Path == w.p.AgentBinary() {
			binary = readFile(t, w.p.AgentBinary())
			st = w.state()
		}
	}
	if _, err := w.rollback(); err != nil {
		t.Fatal(err)
	}
	if binary != "agent "+from {
		t.Fatalf("the repair ran %q", binary)
	}
	// It finds itself installed, so its release-state step has nothing to do
	// and doesn't refuse a release below the floor.
	if st.Installed.Version != from {
		t.Fatalf("release.json during the repair: %+v", st)
	}
}

// A rollback that fails its health check puts the newer release back.
func TestFailedRollbackPutsTheNewerBack(t *testing.T) {
	w := upgraded(t)
	w.health = func(context.Context, string) error { return errors.New("GET /up: 502") }
	_, err := w.rollback()
	wantStep(t, err, "health")
	if got := readFile(t, w.p.AgentBinary()); got != "agent "+to {
		t.Errorf("the agent binary is %q", got)
	}
	if got := w.current(); got != "releases/"+to {
		t.Errorf("current is %q", got)
	}
	st := w.state()
	if st.Installed.Version != to || st.Previous == nil || st.Previous.Version != from || st.Pending != nil || st.Floor != to {
		t.Errorf("release.json %+v", st)
	}
	if _, err := os.Stat(w.p.AgentKept(from)); err != nil {
		t.Errorf("the kept %s is gone: %v", from, err)
	}
}

// A rollback that can't be recorded puts the newer release back too, and a
// kept binary that can't be deleted doesn't hide the reason.
func TestRollbackRecordFailurePutsTheNewerBack(t *testing.T) {
	w := upgraded(t)
	stuck := w.p.AgentKept("0.6.4")
	if err := os.MkdirAll(stuck+"/full", 0o700); err != nil {
		t.Fatal(err)
	}
	dir, restarts := w.p.StateDir(), 0
	w.health = func(context.Context, string) error { return os.Rename(dir, dir+".gone") }
	w.run.seen = func(c sysexec.Cmd) {
		if c.Args[0] == "restart" {
			if restarts++; restarts == 2 {
				os.Rename(dir+".gone", dir)
			}
		}
	}
	_, err := w.rollback()
	wantStep(t, err, "record")
	if strings.Contains(err.Error(), "also failed") || !strings.Contains(w.logs.String(), stuck) {
		t.Errorf("err = %v; want the stuck file in the log only:\n%s", err, w.logs)
	}
	if got := readFile(t, w.p.AgentBinary()); got != "agent "+to || w.current() != "releases/"+to {
		t.Errorf("the agent is %q and current is %q, want %s live", got, w.current(), to)
	}
	if st := w.state(); st.Installed.Version != to || st.Previous == nil || st.Previous.Version != from || st.Pending != nil {
		t.Errorf("release.json %+v", st)
	}
}

// A crash in the middle of a rollback: the next start puts the newer
// release back, and the older one is still there to roll back to.
func TestInterruptedRollbackRecovered(t *testing.T) {
	w := upgraded(t)
	w.health = func(context.Context, string) error {
		// The power goes: the rollback's process is gone, its swap pending.
		panic("power lost")
	}
	func() {
		defer func() { recover() }()
		w.rollback()
	}()
	if st := w.state(); st.Pending == nil || st.Installed.Version != from {
		t.Fatalf("release.json after the crash %+v", st)
	}
	w.health = nil
	if recovered, err := Recover(context.Background(), w.d); err != nil || !recovered {
		t.Fatalf("Recover = %v, %v", recovered, err)
	}
	if got := readFile(t, w.p.AgentBinary()); got != "agent "+to {
		t.Errorf("the agent binary is %q", got)
	}
	st := w.state()
	if st.Installed.Version != to || st.Previous == nil || st.Previous.Version != from || st.Pending != nil {
		t.Fatalf("release.json %+v", st)
	}
	if _, err := w.rollback(); err != nil {
		t.Fatalf("rolling back after the recovery: %v", err)
	}
}
