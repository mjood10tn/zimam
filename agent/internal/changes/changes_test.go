package changes

import (
	"context"
	"errors"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"testing"
	"time"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/paths"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
)

const id1 = contract.ChangeID("01JD5Z3W4X6Y7Z8A9B0C1D2E3F")

var now = time.Date(2026, 11, 24, 12, 0, 0, 0, time.UTC)

// testKind records what its hooks were called with.
type testKind struct {
	reverted, confirmed   [][]byte
	revertErr, confirmErr error
	onRevert              func()
}

func setup(t *testing.T, scripts ...func(paths.Paths) sysexec.Script) (sysexec.Deps, *sysexec.FakeRunner, *testKind) {
	t.Helper()
	p := paths.Paths{Root: t.TempDir()}
	if err := os.MkdirAll(p.LocksDir(), 0o700); err != nil {
		t.Fatal(err)
	}
	run := sysexec.NewFakeRunner()
	for _, s := range scripts {
		run.Add(s(p))
	}
	k := &testKind{}
	old := kinds
	kinds = map[Kind]Hooks{"test": {
		Revert: func(_ context.Context, _ sysexec.Deps, prev []byte) error {
			k.reverted = append(k.reverted, prev)
			if k.onRevert != nil {
				k.onRevert()
			}
			return k.revertErr
		},
		Confirm: func(_ context.Context, _ sysexec.Deps, prev []byte) error {
			k.confirmed = append(k.confirmed, prev)
			return k.confirmErr
		},
	}}
	oldID := newID
	newID = func(time.Time) contract.ChangeID { return id1 }
	t.Cleanup(func() { kinds, newID = old, oldID })
	return sysexec.Deps{Paths: p, Run: run, Now: func() time.Time { return now }, Logf: t.Logf}, run, k
}

func firstTimer(p paths.Paths) sysexec.Script { return timerAfter(p, "120s") }

// restartTimer is the timer of a change whose own one is gone.
func restartTimer(p paths.Paths) sysexec.Script { return timerAfter(p, "60s") }

func timerAfter(p paths.Paths, first string) sysexec.Script {
	return sysexec.Script{Path: "/usr/bin/systemd-run", Args: []string{
		"--unit=zimam-revert-" + string(id1), "--on-active=" + first, "--on-unit-inactive=60s",
		"--timer-property=AccuracySec=1s", "--collect", "--quiet", "--",
		p.AgentBinary(), "change", "revert", string(id1),
	}}
}

func systemctl(args ...string) sysexec.Script {
	return sysexec.Script{Path: "/usr/bin/systemctl", Args: args}
}

func timerStop(paths.Paths) sysexec.Script {
	return systemctl("stop", "zimam-revert-"+string(id1)+".timer")
}

// timerLoaded answers whether the change's timer is there.
func timerLoaded(loaded bool) func(paths.Paths) sysexec.Script {
	return func(paths.Paths) sysexec.Script {
		s := systemctl("is-active", "--quiet", "zimam-revert-"+string(id1)+".timer")
		if !loaded {
			s.Result.ExitCode = 4
		}
		return s
	}
}

func resetFailed(paths.Paths) sysexec.Script {
	return systemctl("reset-failed", "zimam-revert-"+string(id1)+".service")
}

// ran counts the calls that s answers.
func ran(run *sysexec.FakeRunner, s sysexec.Script) int {
	n := 0
	for _, c := range run.Calls() {
		if c.Path == s.Path && slices.Equal(c.Args, s.Args) {
			n++
		}
	}
	return n
}

// stopWatcher notes whether the record was still there each time the timer
// was stopped.
type stopWatcher struct {
	sysexec.Runner
	p          paths.Paths
	withRecord []bool
}

func (w *stopWatcher) Run(ctx context.Context, c sysexec.Cmd) (sysexec.Result, error) {
	if len(c.Args) > 0 && c.Args[0] == "stop" {
		_, err := os.Stat(w.p.ChangeRecord(id1))
		w.withRecord = append(w.withRecord, err == nil)
	}
	return w.Runner.Run(ctx, c)
}

// ctxRunner runs nothing once its context ended, as the real one.
type ctxRunner struct{ sysexec.Runner }

func (r ctxRunner) Run(ctx context.Context, c sysexec.Cmd) (sysexec.Result, error) {
	if err := ctx.Err(); err != nil {
		return sysexec.Result{}, err
	}
	return r.Runner.Run(ctx, c)
}

// hangingRunner's programs run until their context ends.
type hangingRunner struct{}

func (hangingRunner) Run(ctx context.Context, _ sysexec.Cmd) (sysexec.Result, error) {
	<-ctx.Done()
	return sysexec.Result{}, ctx.Err()
}

// lockRecords makes deleting a record fail.
func lockRecords(t *testing.T, p paths.Paths) {
	t.Helper()
	if os.Geteuid() == 0 {
		t.Skip("root deletes from a read-only directory")
	}
	if err := os.Chmod(p.ChangesDir(), 0o500); err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { os.Chmod(p.ChangesDir(), 0o700) })
}

func TestBeginWritesRecordAndStartsTimer(t *testing.T) {
	d, run, _ := setup(t, firstTimer)
	id, deadline, err := Begin(context.Background(), d, "test", []byte("before"), 120*time.Second)
	if err != nil {
		t.Fatal(err)
	}
	if id != id1 || !deadline.Equal(now.Add(120*time.Second)) {
		t.Errorf("Begin = %s, %v", id, deadline)
	}
	fi, err := os.Stat(d.Paths.ChangeRecord(id1))
	if err != nil || fi.Mode().Perm() != 0o600 {
		t.Fatalf("record: %v, %v", fi, err)
	}
	r, err := read(d.Paths, id1)
	if err != nil || r.Kind != "test" || string(r.Previous) != "before" || !r.Deadline.Equal(deadline) {
		t.Errorf("record = %+v, %v", r, err)
	}
	if calls := run.Calls(); len(calls) != 1 {
		t.Errorf("calls = %v", calls)
	}
}

func TestBeginWithoutTimerLeavesNoRecord(t *testing.T) {
	failing := func(p paths.Paths) sysexec.Script { s := firstTimer(p); s.Result.ExitCode = 1; return s }
	d, _, _ := setup(t, failing)
	if _, _, err := Begin(context.Background(), d, "test", nil, 120*time.Second); err == nil {
		t.Fatal("Begin succeeded without its revert timer")
	}
	if ids, _ := pending(d.Paths); len(ids) != 0 {
		t.Errorf("left records %v", ids)
	}
}

func TestSecondPendingChangeIsBusy(t *testing.T) {
	d, _, _ := setup(t, firstTimer)
	if _, _, err := Begin(context.Background(), d, "test", nil, 120*time.Second); err != nil {
		t.Fatal(err)
	}
	_, _, err := Begin(context.Background(), d, "test", nil, 120*time.Second)
	var ae *contract.AgentError
	if !errors.As(err, &ae) || ae.Code != contract.ErrBusy {
		t.Errorf("second Begin = %v, want busy", err)
	}
}

func TestUnknownKindRefused(t *testing.T) {
	d, _, _ := setup(t)
	if _, _, err := Begin(context.Background(), d, "nope", nil, time.Minute); err == nil {
		t.Error("Begin accepted a kind without hooks")
	}
}

func TestConfirmStopsTimerAndDeletesRecord(t *testing.T) {
	d, run, k := setup(t, firstTimer, timerStop)
	if _, _, err := Begin(context.Background(), d, "test", []byte("before"), 120*time.Second); err != nil {
		t.Fatal(err)
	}
	if err := Confirm(context.Background(), d, id1); err != nil {
		t.Fatal(err)
	}
	if _, err := os.Stat(d.Paths.ChangeRecord(id1)); !errors.Is(err, os.ErrNotExist) {
		t.Errorf("record still there: %v", err)
	}
	if len(k.confirmed) != 1 || string(k.confirmed[0]) != "before" || len(k.reverted) != 0 {
		t.Errorf("hooks: confirmed %q, reverted %q", k.confirmed, k.reverted)
	}
	if n := ran(run, timerStop(d.Paths)); n != 1 {
		t.Errorf("stopped the timer %d times, want once", n)
	}
}

// The change is kept from the moment its record is gone, so the timer must
// outlive a record that can't be deleted, and may outlive one that was.
func TestConfirmDeletesTheRecordBeforeItStopsTheTimer(t *testing.T) {
	failing := func(p paths.Paths) sysexec.Script { s := timerStop(p); s.Result.ExitCode = 1; return s }
	d, run, k := setup(t, firstTimer, failing)
	if _, _, err := Begin(context.Background(), d, "test", nil, 120*time.Second); err != nil {
		t.Fatal(err)
	}
	w := &stopWatcher{Runner: run, p: d.Paths}
	d.Run = w
	if err := Confirm(context.Background(), d, id1); err != nil {
		t.Errorf("Confirm = %v, want the change kept though its timer couldn't be stopped", err)
	}
	if !slices.Equal(w.withRecord, []bool{false}) {
		t.Errorf("record there when the timer was stopped: %v, want one stop without it", w.withRecord)
	}
	if len(k.confirmed) != 1 {
		t.Errorf("the confirm hook ran %d times, want once", len(k.confirmed))
	}
}

func TestConfirmThatCannotDeleteTheRecordKeepsTheTimer(t *testing.T) {
	d, run, k := setup(t, firstTimer, timerStop)
	if _, _, err := Begin(context.Background(), d, "test", nil, 120*time.Second); err != nil {
		t.Fatal(err)
	}
	lockRecords(t, d.Paths)
	err := Confirm(context.Background(), d, id1)
	var ae *contract.AgentError
	if err == nil || errors.As(err, &ae) {
		t.Errorf("Confirm = %v, want a plain error: conflict would say the change is kept", err)
	}
	if n := ran(run, timerStop(d.Paths)); n != 0 || len(k.confirmed) != 0 {
		t.Errorf("stopped the timer %d times and ran the hook %d times, want neither", n, len(k.confirmed))
	}
}

// A hook's own code must not reach the panel: only conflict says that the
// change is kept.
func TestFailedConfirmHookIsAConflictAndTheChangeIsKept(t *testing.T) {
	d, run, k := setup(t, firstTimer, timerStop)
	k.confirmErr = &contract.AgentError{Code: contract.ErrNotFound, Message: "ufw failed"}
	if _, _, err := Begin(context.Background(), d, "test", nil, 120*time.Second); err != nil {
		t.Fatal(err)
	}
	var ae *contract.AgentError
	if err := Confirm(context.Background(), d, id1); !errors.As(err, &ae) || ae.Code != contract.ErrConflict ||
		!strings.HasPrefix(ae.Message, "The change is kept, but ") || !strings.Contains(ae.Message, "ufw failed") {
		t.Errorf("Confirm = %v, want a conflict that says the change is kept and why it isn't finished", err)
	}
	if ids, _ := pending(d.Paths); len(ids) != 0 {
		t.Errorf("records left: %v", ids)
	}
	if n := ran(run, timerStop(d.Paths)); n != 1 {
		t.Errorf("stopped the timer %d times, want once", n)
	}
}

// The server stops waiting at the command's deadline and answers internal,
// which doesn't say that the change is kept. So a stop and a hook that hang
// must end before it, also when hardly any time is left.
func TestConfirmAnswersBeforeTheCommandsDeadline(t *testing.T) {
	for _, left := range []time.Duration{confirmMargin + 200*time.Millisecond, confirmMargin / 2} {
		d, _, k := setup(t, firstTimer)
		if _, _, err := Begin(context.Background(), d, "test", nil, 120*time.Second); err != nil {
			t.Fatal(err)
		}
		d.Run = hangingRunner{}
		kinds["test"] = Hooks{Confirm: func(ctx context.Context, _ sysexec.Deps, _ []byte) error {
			k.confirmed = append(k.confirmed, nil)
			<-ctx.Done()
			return ctx.Err()
		}}
		ctx, cancel := context.WithTimeout(context.Background(), left)
		err := Confirm(ctx, d, id1)
		late := ctx.Err() != nil
		cancel()
		var ae *contract.AgentError
		if !errors.As(err, &ae) || ae.Code != contract.ErrConflict || late {
			t.Errorf("%s left: Confirm = %v, past the deadline %v; want conflict before it", left, err, late)
		}
		if ids, _ := pending(d.Paths); len(ids) != 0 || len(k.confirmed) != 1 {
			t.Errorf("%s left: records %v, hook ran %d times; want the change kept", left, ids, len(k.confirmed))
		}
	}
}

func TestConfirmAfterDeadlineIsNotFound(t *testing.T) {
	d, _, k := setup(t, firstTimer)
	if _, _, err := Begin(context.Background(), d, "test", nil, 120*time.Second); err != nil {
		t.Fatal(err)
	}
	d.Now = func() time.Time { return now.Add(121 * time.Second) }
	var ae *contract.AgentError
	if err := Confirm(context.Background(), d, id1); !errors.As(err, &ae) || ae.Code != contract.ErrNotFound {
		t.Errorf("late Confirm = %v, want not_found", err)
	}
	if len(k.confirmed) != 0 {
		t.Error("a late confirm ran the confirm hook")
	}
}

func TestRevertRestoresAndDeletesRecord(t *testing.T) {
	d, run, k := setup(t, firstTimer, timerStop)
	if _, _, err := Begin(context.Background(), d, "test", []byte("before"), 120*time.Second); err != nil {
		t.Fatal(err)
	}
	w := &stopWatcher{Runner: run, p: d.Paths}
	d.Run = w
	if err := Revert(context.Background(), d, id1); err != nil {
		t.Fatal(err)
	}
	if len(k.reverted) != 1 || string(k.reverted[0]) != "before" {
		t.Errorf("reverted %q", k.reverted)
	}
	if !slices.Equal(w.withRecord, []bool{false}) {
		t.Errorf("record there when the timer was stopped: %v, want one stop without it", w.withRecord)
	}
	if ids, _ := pending(d.Paths); len(ids) != 0 {
		t.Errorf("records left: %v", ids)
	}
}

// Revert now and a failed apply revert before the timer fires: it must then
// still fire, or the next try waits for maintenance.
func TestFailedRevertKeepsRecordAndTimer(t *testing.T) {
	d, run, k := setup(t, firstTimer, timerStop)
	k.revertErr = errors.New("ufw failed")
	if _, _, err := Begin(context.Background(), d, "test", nil, 120*time.Second); err != nil {
		t.Fatal(err)
	}
	if err := Revert(context.Background(), d, id1); err == nil {
		t.Fatal("Revert hid the hook's failure")
	}
	if ids, _ := pending(d.Paths); !slices.Equal(ids, []contract.ChangeID{id1}) {
		t.Errorf("records = %v, want the change kept for another try", ids)
	}
	if n := ran(run, timerStop(d.Paths)); n != 0 {
		t.Errorf("stopped the timer %d times after a failed revert", n)
	}
}

func TestRevertThatCannotDeleteTheRecordKeepsTheTimer(t *testing.T) {
	d, run, _ := setup(t, firstTimer, timerStop)
	if _, _, err := Begin(context.Background(), d, "test", nil, 120*time.Second); err != nil {
		t.Fatal(err)
	}
	lockRecords(t, d.Paths)
	if err := Revert(context.Background(), d, id1); err == nil {
		t.Error("Revert hid that the record is still there")
	}
	if n := ran(run, timerStop(d.Paths)); n != 0 {
		t.Errorf("stopped the timer %d times with the record still there", n)
	}
}

// Keep's stop is best effort: the timer it left behind stops itself.
func TestRevertWithoutARecordStopsTheTimer(t *testing.T) {
	d, run, k := setup(t, timerStop)
	if err := Revert(context.Background(), d, id1); err != nil {
		t.Fatal(err)
	}
	if n := ran(run, timerStop(d.Paths)); n != 1 || len(k.reverted) != 0 {
		t.Errorf("stopped the timer %d times and reverted %d, want one stop", n, len(k.reverted))
	}
}

func TestConfirmAfterRevertIsNotFound(t *testing.T) {
	d, _, _ := setup(t, firstTimer, timerStop)
	if _, _, err := Begin(context.Background(), d, "test", nil, 120*time.Second); err != nil {
		t.Fatal(err)
	}
	if err := Revert(context.Background(), d, id1); err != nil {
		t.Fatal(err)
	}
	var ae *contract.AgentError
	if err := Confirm(context.Background(), d, id1); !errors.As(err, &ae) || ae.Code != contract.ErrNotFound {
		t.Errorf("Confirm after revert = %v, want not_found", err)
	}
	// The timer that already fired finds nothing left to do.
	if err := Revert(context.Background(), d, id1); err != nil {
		t.Errorf("second Revert = %v, want nil", err)
	}
}

func TestRevertOverdueOnlyPastDeadline(t *testing.T) {
	d, _, k := setup(t, firstTimer, timerStop)
	if _, _, err := Begin(context.Background(), d, "test", nil, 120*time.Second); err != nil {
		t.Fatal(err)
	}
	if ids, err := RevertOverdue(context.Background(), d); err != nil || len(ids) != 0 {
		t.Fatalf("before the deadline: %v, %v", ids, err)
	}
	// A reboot dropped the transient timer; maintenance finds the record.
	d.Now = func() time.Time { return now.Add(10 * time.Minute) }
	ids, err := RevertOverdue(context.Background(), d)
	if err != nil || !slices.Equal(ids, []contract.ChangeID{id1}) || len(k.reverted) != 1 {
		t.Errorf("RevertOverdue = %v, %v; reverted %d", ids, err, len(k.reverted))
	}
}

// overdue is a change whose revert fails, past its deadline.
func overdue(t *testing.T, scripts ...func(paths.Paths) sysexec.Script) (sysexec.Deps, *sysexec.FakeRunner, *testKind) {
	t.Helper()
	d, run, k := setup(t, append(scripts, firstTimer)...)
	k.revertErr = errors.New("ufw failed")
	if _, _, err := Begin(context.Background(), d, "test", nil, 120*time.Second); err != nil {
		t.Fatal(err)
	}
	d.Now = func() time.Time { return now.Add(10 * time.Minute) }
	return d, run, k
}

// A reboot dropped the timer, so a failed revert needs a new one. The unit
// an older agent's failed revert left would keep the name.
func TestRevertOverdueStartsATimerAfterAFailure(t *testing.T) {
	d, run, k := overdue(t, timerLoaded(false), resetFailed, restartTimer)
	// A revert that hangs uses up maintenance's time: the timer starts all the same.
	ctx, cancel := context.WithCancel(context.Background())
	k.onRevert = cancel
	d.Run = ctxRunner{run}
	ids, err := RevertOverdue(ctx, d)
	if err == nil || !strings.Contains(err.Error(), "ufw failed") || len(ids) != 0 {
		t.Errorf("RevertOverdue = %v, %v; want the revert's failure", ids, err)
	}
	if ran(run, resetFailed(d.Paths)) != 1 || ran(run, restartTimer(d.Paths)) != 1 {
		t.Errorf("calls = %v, want the failed unit reset and one new timer", run.Calls())
	}
}

func TestRevertOverdueLeavesALoadedTimer(t *testing.T) {
	d, run, _ := overdue(t, timerLoaded(true), restartTimer)
	if ids, err := RevertOverdue(context.Background(), d); err == nil || len(ids) != 0 {
		t.Errorf("RevertOverdue = %v, %v; want the failure", ids, err)
	}
	if ran(run, restartTimer(d.Paths)) != 0 || ran(run, timerStop(d.Paths)) != 0 {
		t.Errorf("calls = %v, want the timer left alone", run.Calls())
	}
}

func TestRevertOverdueReportsATimerThatDoesNotStart(t *testing.T) {
	failing := func(p paths.Paths) sysexec.Script { s := restartTimer(p); s.Result.ExitCode = 1; return s }
	d, _, _ := overdue(t, timerLoaded(false), resetFailed, failing)
	_, err := RevertOverdue(context.Background(), d)
	if err == nil || !strings.Contains(err.Error(), "ufw failed") || !strings.Contains(err.Error(), "starting the revert timer") {
		t.Errorf("err = %v, want both failures", err)
	}
	if ids, _ := pending(d.Paths); !slices.Equal(ids, []contract.ChangeID{id1}) {
		t.Errorf("records = %v, want the change kept for another try", ids)
	}
}

func TestRecordsIgnoreStrayFiles(t *testing.T) {
	d, _, _ := setup(t)
	if err := os.MkdirAll(d.Paths.ChangesDir(), 0o700); err != nil {
		t.Fatal(err)
	}
	for _, name := range []string{"notes.txt", "x.json", "01JD5Z3W4X6Y7Z8A9B0C1D2E3F.json.tmp"} {
		if err := os.WriteFile(filepath.Join(d.Paths.ChangesDir(), name), nil, 0o600); err != nil {
			t.Fatal(err)
		}
	}
	if ids, err := pending(d.Paths); err != nil || len(ids) != 0 {
		t.Errorf("pending = %v, %v", ids, err)
	}
}
