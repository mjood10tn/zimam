package jobs

import (
	"context"
	"slices"
	"testing"
	"time"

	"github.com/mjood10tn/zimam/agent/contract"
)

func TestReconcileOOM(t *testing.T)     { reconcileFailedUnit(t, "oom-kill") }
func TestReconcileTimeout(t *testing.T) { reconcileFailedUnit(t, "timeout") }

// reconcileFailedUnit checks a running job whose unit failed with result.
func reconcileFailedUnit(t *testing.T, result string) {
	f := newFixture(t)
	id := f.submit(t, "php.default", &testParams{})
	f.setStatus(t, id, contract.JobRunning)
	f.sd.setUnit(unitName(id), UnitState{LoadState: "loaded", ActiveState: "failed", Result: result})
	if n, err := f.m.Reconcile(context.Background()); n != 1 || err != nil {
		t.Fatalf("Reconcile = %d, %v; want 1", n, err)
	}
	st := f.state(t, id)
	if st.Status != contract.JobFailed || st.Message != result || st.ErrorCode == nil || *st.ErrorCode != contract.ErrInternal || st.FinishedAt == nil {
		t.Errorf("state = %+v, want failed with %s", st, result)
	}
	if !slices.Equal(f.sd.reset, []string{unitName(id)}) {
		t.Errorf("reset-failed %q, want the job's unit", f.sd.reset)
	}
	if exists(f.m.Paths.JobSpec(id)) {
		t.Error("spec.json, with its secrets, outlived the job")
	}
	if e := f.audit.last(t); e.Outcome != "error:internal" || e.Job != id || e.Actor != "user:1" {
		t.Errorf("entry = %+v, want the job's outcome with its submitter", e)
	}
	if n, err := f.m.Reconcile(context.Background()); n != 0 || err != nil {
		t.Errorf("a second Reconcile = %d, %v; want 0", n, err)
	}
}

func TestReconcileUnitGone(t *testing.T) {
	f := newFixture(t)
	running := f.submit(t, "site.provision", &testParams{Name: "shop"})
	f.setStatus(t, running, contract.JobRunning)
	f.sd.setUnit(unitName(running), UnitState{})
	young := f.submit(t, "site.provision", &testParams{Name: "blog"}) // its unit may still be on its way
	f.sd.setUnit(unitName(young), UnitState{})
	if n, err := f.m.Reconcile(context.Background()); n != 1 || err != nil {
		t.Fatalf("Reconcile = %d, %v; want 1", n, err)
	}
	if st := f.state(t, running); st.Status != contract.JobFailed || st.Message != "unit gone" {
		t.Errorf("running job: %+v, want failed with unit gone", st)
	}
	if st := f.state(t, young); st.Status != contract.JobQueued {
		t.Errorf("young queued job: %s, want queued", st.Status)
	}
	if len(f.sd.reset) != 0 {
		t.Errorf("reset-failed %q; no unit failed", f.sd.reset)
	}
}

func TestReconcileNeverStarted(t *testing.T) {
	f := newFixture(t)
	id := f.submit(t, "php.default", &testParams{})
	f.sd.setUnit(unitName(id), UnitState{})
	f.advance(59 * time.Second)
	if n, err := f.m.Reconcile(context.Background()); n != 0 || err != nil {
		t.Fatalf("at 59 s: Reconcile = %d, %v; want 0", n, err)
	}
	f.advance(2 * time.Second)
	if n, err := f.m.Reconcile(context.Background()); n != 1 || err != nil {
		t.Fatalf("at 61 s: Reconcile = %d, %v; want 1", n, err)
	}
	if st := f.state(t, id); st.Status != contract.JobFailed || st.Message != "never started" {
		t.Errorf("state = %+v, want failed with never started", st)
	}
	if exists(f.m.Paths.JobSpec(id)) {
		t.Error("spec.json, with its secrets, outlived the job")
	}
}

// Cancel and reconcile decide on a not-found unit while the job is queued.
// If the runner starts it between that look and the record, neither may
// record an outcome the job didn't have (R07-D13): Cancel stops the unit it
// now finds, and reconcile leaves the running job alone.
func TestReconcileNeverMarksUncancelledJobCancelled(t *testing.T) {
	t.Run("cancel", func(t *testing.T) {
		f := newFixture(t)
		id := f.submit(t, "php.default", &testParams{})
		f.sd.setUnit(unitName(id), UnitState{})
		shows := 0
		f.sd.onShow = func(unit string) {
			// The first look is cancel's reconcile, the second its own.
			if shows++; shows == 2 {
				f.setStatus(t, id, contract.JobRunning)
				f.sd.setUnit(unit, UnitState{LoadState: "loaded", ActiveState: "active", Result: "success"})
			}
		}
		res, err := f.m.Cancel(callerCtx, id)
		if err != nil || res.Status != contract.JobCancelled {
			t.Fatalf("Cancel = %+v, %v; want cancelled after stopping the unit", res, err)
		}
		if !slices.Equal(f.sd.stopped, []string{unitName(id)}) {
			t.Errorf("stopped %q; the job started, so its unit must be stopped before it is called cancelled", f.sd.stopped)
		}
	})
	t.Run("never started", func(t *testing.T) {
		f := newFixture(t)
		id := f.submit(t, "php.default", &testParams{})
		f.sd.setUnit(unitName(id), UnitState{})
		f.advance(61 * time.Second)
		f.sd.onShow = func(string) {
			f.sd.onShow = nil
			f.setStatus(t, id, contract.JobRunning)
		}
		if n, err := f.m.Reconcile(context.Background()); n != 0 || err != nil {
			t.Fatalf("Reconcile = %d, %v; want 0", n, err)
		}
		if st := f.state(t, id); st.Status != contract.JobRunning {
			t.Errorf("state = %s, want running: the job started after the look", st.Status)
		}
	})
}
