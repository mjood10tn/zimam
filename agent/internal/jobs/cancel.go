package jobs

import (
	"context"
	"fmt"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/audit"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
)

// Cancel stops a queued or running job's unit, which ends everything in its
// cgroup, and records the job as cancelled (§5.7). A finished job, and one
// that is running apt-get or dpkg, answer conflict. Every outcome is audited
// as job.cancel, with the caller from ctx.
func (m *Manager) Cancel(ctx context.Context, id contract.JobID) (contract.JobCancelResult, error) {
	start := m.now()
	res, err := m.cancel(ctx, id)
	c := audit.CallerFrom(ctx)
	e := audit.Entry{
		TS: start, PeerUID: c.PeerUID, Actor: c.Actor, RequestID: c.RequestID,
		Command: "job.cancel", Params: audit.Redact(contract.JobCancelParams{Job: id}),
		Outcome: "ok", Job: id, DurationMS: m.now().Sub(start).Milliseconds(),
	}
	if err != nil {
		code, _ := codeOf(err)
		e.Outcome = "error:" + string(code)
	}
	m.writeAudit(e)
	return res, err
}

func (m *Manager) cancel(ctx context.Context, id contract.JobID) (contract.JobCancelResult, error) {
	// A unit that died unnoticed fails the job first, so cancelling it
	// answers conflict rather than a failed stop.
	if _, err := m.reconcileJob(ctx, id); err != nil {
		return contract.JobCancelResult{}, err
	}
	st, err := m.readState(id)
	if err != nil {
		return contract.JobCancelResult{}, err
	}
	if st.final() {
		return contract.JobCancelResult{}, finished(id, st.Status)
	}
	// Held until the stop is over, so the job can't start apt-get or dpkg
	// while systemd stops it.
	unlock, free, err := sysexec.TryLock(m.Paths.JobCancelLock(id))
	if err != nil {
		return contract.JobCancelResult{}, err
	}
	if !free {
		return contract.JobCancelResult{}, &contract.AgentError{Code: contract.ErrConflict,
			Message: fmt.Sprintf("Job %s is installing or removing packages, and stopping dpkg midway would leave the package database broken. Try again once that step is over.", id)}
	}
	defer unlock()
	unit := unitName(id)
	// A queued job's unit may not exist yet. Without a stop, the job is
	// cancelled only while it is still queued; if its runner started it
	// after the look, look again and stop the unit it now has (R07-D13).
	for range 2 {
		u, err := m.Systemd.Show(ctx, unit)
		if err != nil {
			return contract.JobCancelResult{}, err
		}
		from := contract.JobQueued
		if u.LoadState != "not-found" {
			// systemctl stop returns once the job's processes have exited;
			// the runner leaves the state alone when stopped.
			if err := m.Systemd.Stop(ctx, unit); err != nil {
				return contract.JobCancelResult{}, fmt.Errorf("stopping %s: %w", unit, err)
			}
			m.Systemd.ResetFailed(ctx, unit) // in case it failed on the way down
			from = ""
		}
		st, _, done, err := m.finishFrom(ctx, id, from, func(st *state) { st.Status = contract.JobCancelled })
		if err != nil {
			return contract.JobCancelResult{}, err
		}
		if done {
			return contract.JobCancelResult{Status: contract.JobCancelled}, nil
		}
		if st.final() {
			return contract.JobCancelResult{}, finished(id, st.Status) // it ended on its own meanwhile
		}
	}
	return contract.JobCancelResult{}, &contract.AgentError{Code: contract.ErrConflict,
		Message: fmt.Sprintf("Job %s started while it was being cancelled, and its unit can't be found. Try again.", id)}
}

func finished(id contract.JobID, s contract.JobState) error {
	return &contract.AgentError{Code: contract.ErrConflict, Message: fmt.Sprintf("Job %s has already %s", id, s)}
}
