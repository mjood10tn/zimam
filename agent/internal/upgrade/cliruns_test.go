package upgrade

import (
	"context"
	"errors"
	"os"
	"strings"
	"testing"
	"time"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/release"
)

// cliWorld makes w's runs come from a shell, on a clock that moves half a
// second at each look.
func cliWorld(w *world) *world {
	w.d.CLI = true
	now := testNow
	w.d.Now = func() time.Time { now = now.Add(500 * time.Millisecond); return now }
	return w
}

// answered is what zimam.updates says of the runs.
func (w *world) answered() []contract.CLIRun {
	w.t.Helper()
	res, err := Updates(w.p, w.d.Config, w.d.Running)
	if err != nil {
		w.t.Fatal(err)
	}
	return res.CLIRuns
}

func wantRun(t *testing.T, got contract.CLIRun, from, to string, status contract.JobState, message string) {
	t.Helper()
	if string(got.From) != from || string(got.To) != to || got.Status != status || !strings.Contains(got.Message, message) || (message == "") != (got.Message == "") {
		t.Errorf("run %+v, want %s to %s %s with %q", got, from, to, status, message)
	}
	if got.StartedAt.Before(testNow) || got.FinishedAt.Before(got.StartedAt) || got.StartedAt.Nanosecond() != 0 || got.FinishedAt.Nanosecond() != 0 {
		t.Errorf("times %s and %s, want whole seconds in order", got.StartedAt, got.FinishedAt)
	}
}

func TestCLIRunsAreKeptForTheHistory(t *testing.T) {
	w := cliWorld(newWorld(t))
	w.health = func(context.Context, string) error {
		// Under way: not answered yet.
		if runs := w.answered(); len(runs) != 0 || !UnfinishedCLIRun(w.p) {
			t.Errorf("during the run: %+v, unfinished %v", runs, UnfinishedCLIRun(w.p))
		}
		return errors.New("GET /up: 502")
	}
	if _, err := w.upgrade(); err == nil {
		t.Fatal("the upgrade passed its health check")
	}
	w.health = nil
	w.mustUpgrade()
	w.d.Running = to
	if _, err := w.rollback(); err != nil {
		t.Fatal(err)
	}
	w.d.Running = from
	// No earlier release is left: a rollback to nowhere isn't a run.
	if _, err := w.rollback(); err == nil {
		t.Fatal("a second rollback went ahead")
	}
	runs := w.answered()
	if len(runs) != 3 {
		t.Fatalf("runs %+v, want 3", runs)
	}
	wantRun(t, runs[0], from, to, contract.JobFailed, "upgrade step health: GET /up: 502")
	wantRun(t, runs[1], from, to, contract.JobSucceeded, "")
	wantRun(t, runs[2], to, from, contract.JobSucceeded, "")
	if fi, err := os.Stat(w.p.CLIRuns()); err != nil || fi.Mode().Perm() != 0o600 {
		t.Errorf("cli-runs.json: %v, %v; want 0600", fi, err)
	}
}

// A run that fails in its first step, or in its swap, names both releases.
func TestFailedCLIRunNamesItsReleases(t *testing.T) {
	w := cliWorld(newWorld(t))
	if _, err := Run(context.Background(), w.d, "0.7.9"); err == nil {
		t.Fatal("an unpublished release was installed")
	}
	os.Remove(w.p.AgentBinary())
	if _, err := w.upgrade(); err == nil {
		t.Fatal("the upgrade went ahead without the running agent")
	}
	runs := w.answered()
	if len(runs) != 2 {
		t.Fatalf("runs %+v, want 2", runs)
	}
	wantRun(t, runs[0], from, "0.7.9", contract.JobFailed, "0.7.9 isn't in the signed channel")
	wantRun(t, runs[1], from, to, contract.JobFailed, "upgrade step stage-agent")

	w = cliWorld(upgraded(t))
	os.Remove(w.p.AgentKept(from))
	if _, err := w.rollback(); err == nil {
		t.Fatal("the rollback went ahead without the kept agent")
	}
	if runs = w.answered(); len(runs) != 1 {
		t.Fatalf("runs %+v, want 1", runs)
	}
	wantRun(t, runs[0], to, from, contract.JobFailed, "kept agent")

	// After an interrupted swap, the server goes back to the release from before it.
	w = cliWorld(interrupted(t))
	st := w.state()
	st.Installed, st.Floor = release.Installed{Version: to, Panel: to}, to
	if err := st.Save(w.p); err != nil {
		t.Fatal(err)
	}
	if _, err := w.upgrade(); err == nil {
		t.Fatal("an upgrade went ahead on a pending swap")
	}
	if runs = w.answered(); len(runs) != 1 {
		t.Fatalf("runs %+v, want 1", runs)
	}
	wantRun(t, runs[0], from, to, contract.JobFailed, "was interrupted")
	// A rollback then is refused too, and was to leave the new release.
	st.Previous = &st.Pending.From
	if err := st.Save(w.p); err != nil {
		t.Fatal(err)
	}
	if _, err := w.rollback(); err == nil {
		t.Fatal("a rollback went ahead on a pending swap")
	}
	if runs = w.answered(); len(runs) != 2 {
		t.Fatalf("runs %+v, want 2", runs)
	}
	wantRun(t, runs[1], to, from, contract.JobFailed, "was interrupted")
}

// A job has its own record in the panel, and a refused run never started.
func TestOnlyStartedCLIRunsAreKept(t *testing.T) {
	w := newWorld(t)
	w.mustUpgrade()
	w = cliWorld(w)
	w.d.Running = to
	w.d.Precheck = func() error { return errors.New("a panel restore didn't finish") }
	if _, err := w.rollback(); err == nil {
		t.Fatal("the precheck let the rollback through")
	}
	if _, err := os.Stat(w.p.CLIRuns()); err == nil {
		t.Errorf("cli-runs.json was written: %+v", w.answered())
	}
}

func TestLastTenCLIRunsAreKept(t *testing.T) {
	w := cliWorld(newWorld(t))
	for range 12 {
		Run(context.Background(), w.d, from) // already installed
	}
	runs := w.answered()
	// The clock gives each run a second: the third is the oldest one kept.
	if len(runs) != 10 || !runs[0].StartedAt.Equal(testNow.Add(2*time.Second)) || !runs[9].StartedAt.After(runs[0].StartedAt) {
		t.Errorf("%d runs: %+v; want the last 10, oldest first", len(runs), runs)
	}
}

// The record is only for the history: it never stops an upgrade or the
// Updates page's answer.
func TestUnreadableCLIRunsStopNothing(t *testing.T) {
	w := cliWorld(newWorld(t))
	// A directory can be neither read nor replaced, by root either.
	if err := os.MkdirAll(w.p.CLIRuns()+"/full", 0o700); err != nil {
		t.Fatal(err)
	}
	w.mustUpgrade()
	if runs := w.answered(); len(runs) != 0 || UnfinishedCLIRun(w.p) {
		t.Errorf("runs %+v", runs)
	}
	if !strings.Contains(w.logs.String(), "cli-runs.json") {
		t.Errorf("the log doesn't name the file:\n%s", w.logs)
	}
	if _, err := Recover(context.Background(), w.d); err != nil {
		t.Errorf("Recover: %v", err)
	}

	os.RemoveAll(w.p.CLIRuns())
	writeFile(t, w.p.CLIRuns(), `[{"from":"0.7.0"`, 0o600)
	if runs := w.answered(); len(runs) != 0 {
		t.Errorf("runs from half a file: %+v", runs)
	}
	w.d.Running = to
	if _, err := w.rollback(); err != nil {
		t.Fatal(err)
	}
	if runs := w.answered(); len(runs) != 1 {
		t.Errorf("runs %+v, want the rollback on a new list", runs)
	}
}

// killed runs do until its process dies in the health check; before that,
// change alters release.json.
func (w *world) killed(do func() (contract.UpgradeResult, error), change func(*release.State)) {
	w.t.Helper()
	w.health = func(context.Context, string) error {
		st := w.state()
		change(&st)
		if err := st.Save(w.p); err != nil {
			w.t.Error(err)
		}
		panic("SIGHUP")
	}
	func() {
		defer func() { recover() }()
		do()
	}()
	w.health = nil
	if !UnfinishedCLIRun(w.p) || len(w.answered()) != 0 {
		w.t.Fatalf("after the kill: unfinished %v, answered %+v", UnfinishedCLIRun(w.p), w.answered())
	}
}

// A dropped SSH session kills the process. The next start or maintenance run
// says how the run ended.
func TestKilledCLIRunIsSettled(t *testing.T) {
	for name, tc := range map[string]struct {
		change func(*release.State)
		status contract.JobState
	}{
		"after the repair":    {func(st *release.State) { st.Installed.Version, st.Floor = to, to }, contract.JobFailed},
		"during the download": {func(st *release.State) { st.Pending = nil }, contract.JobFailed},
		"after the record": {func(st *release.State) {
			st.Installed.Version, st.Floor, st.Pending = to, to, nil
		}, contract.JobSucceeded},
	} {
		t.Run(name, func(t *testing.T) {
			w := cliWorld(newWorld(t))
			w.killed(w.upgrade, tc.change)
			if _, err := Recover(context.Background(), w.d); err != nil {
				t.Fatal(err)
			}
			runs := w.answered()
			if len(runs) != 1 || UnfinishedCLIRun(w.p) {
				t.Fatalf("runs %+v, unfinished %v", runs, UnfinishedCLIRun(w.p))
			}
			message := ""
			if tc.status == contract.JobFailed {
				message = "cut short"
			}
			wantRun(t, runs[0], from, to, tc.status, message)
		})
	}
	w := cliWorld(upgraded(t))
	w.killed(w.rollback, func(*release.State) {})
	if _, err := Recover(context.Background(), w.d); err != nil {
		t.Fatal(err)
	}
	if runs := w.answered(); len(runs) != 1 {
		t.Errorf("runs %+v", runs)
	} else {
		wantRun(t, runs[0], to, from, contract.JobFailed, "cut short")
	}
}

// The panel's upgrade right after the kill installs the same release: the
// killed run is settled before that, or it would look like the one that did.
func TestKilledCLIRunIsSettledBeforeTheNextUpgrade(t *testing.T) {
	w := cliWorld(newWorld(t))
	w.killed(w.upgrade, func(st *release.State) { st.Pending = nil })
	w.d.CLI = false
	w.mustUpgrade()
	runs := w.answered()
	if len(runs) != 1 {
		t.Fatalf("runs %+v, want 1", runs)
	}
	wantRun(t, runs[0], from, to, contract.JobFailed, "cut short")
}

// While a run holds the lock it is alive, whoever starts meanwhile.
func TestRecoverLeavesARunningCLIRun(t *testing.T) {
	w := cliWorld(newWorld(t))
	w.health = func(context.Context, string) error {
		if recovered, err := Recover(context.Background(), w.d); err != nil || recovered || !UnfinishedCLIRun(w.p) {
			t.Errorf("Recover during the run = %v, %v, unfinished %v", recovered, err, UnfinishedCLIRun(w.p))
		}
		return nil
	}
	w.mustUpgrade()
	if runs := w.answered(); len(runs) != 1 {
		t.Errorf("runs %+v", runs)
	} else {
		wantRun(t, runs[0], from, to, contract.JobSucceeded, "")
	}
}
