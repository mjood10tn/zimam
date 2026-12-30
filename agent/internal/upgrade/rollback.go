package upgrade

import (
	"context"
	"errors"
	"fmt"
	"io/fs"
	"os"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/release"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
)

// Rollback swaps back to the release the last upgrade replaced (R07-D9):
// its kept agent and panel release, restarted, converged by its own agent's
// bootstrap --repair and checked like an upgrade. Only one step back; the
// panel's database stays as it is, so only within a minor (R07-D8). The
// floor stays: this is the one way below it. A failure after the swap puts
// the newer release back.
func Rollback(ctx context.Context, d Deps) (contract.UpgradeResult, error) {
	unlock, err := d.locked(ctx)
	if err != nil {
		return contract.UpgradeResult{}, err
	}
	defer unlock()
	ended := d.recordCLIRun("")
	res, err := rollbackSteps(ctx, d)
	ended(err)
	return res, err
}

func rollbackSteps(ctx context.Context, d Deps) (contract.UpgradeResult, error) {
	r := &rollback{Deps: d}
	var res contract.UpgradeResult
	steps := []struct {
		name string
		f    func(context.Context) error
	}{{"verify", r.verify}, {"stage-agent", r.stageAgent}, {"swap", r.swap}, {"repair", r.repair}, {"health", r.health}, {"record", r.record}}
	sctx, cancel := sysexec.EndEarly(ctx, swapBackTime)
	defer cancel()
	for _, s := range steps {
		d.Logf("== %s", s.name)
		if err := s.f(sctx); err != nil {
			if r.swapped {
				bctx, cancel := swapBackContext(ctx)
				defer cancel()
				if berr := r.putNewerBack(bctx); berr != nil {
					err = fmt.Errorf("%w; putting %s back also failed: %v", err, r.newer.Version, berr)
				}
			}
			return res, &StepError{Step: s.name, Err: err}
		}
		if s.name == "verify" {
			res = contract.UpgradeResult{From: contract.ReleaseVersion(r.newer.Version), To: contract.ReleaseVersion(r.older.Version)}
		}
	}
	return res, nil
}

type rollback struct {
	Deps
	st      release.State
	newer   release.Installed // installed when the rollback started
	older   release.Installed // the kept release it goes back to
	swapped bool
}

func (r *rollback) verify(ctx context.Context) error {
	st, err := release.LoadState(r.Paths, r.Running)
	if err != nil {
		return err
	}
	switch {
	case st.Pending != nil:
		return conflict("an upgrade to %s was interrupted; the agent's next start puts %s back", st.Pending.To, st.Pending.From.Version)
	case st.Previous == nil:
		return conflict("no earlier release is kept to roll back to")
	case release.Minor(st.Previous.Version) != release.Minor(st.Installed.Version):
		return conflict("the kept release %s is from an older minor than %s; its panel can't run on this database, so a rollback isn't offered", st.Previous.Version, st.Installed.Version)
	}
	r.st, r.newer, r.older = st, st.Installed, *st.Previous
	if _, err := os.Stat(r.Paths.AgentKept(r.older.Version)); errors.Is(err, fs.ErrNotExist) {
		return conflict("the kept agent of %s is missing, so there is nothing to roll back to", r.older.Version)
	} else if err != nil {
		return err
	}
	panel := r.older.Panel
	if panel == "" {
		panel = r.older.Version
	}
	if _, err := r.Helper.Stat(ctx, r.Zimam, "panel/releases/"+panel); errors.Is(err, fs.ErrNotExist) {
		return conflict("the panel release %s is missing, so there is nothing to roll back to", panel)
	} else if err != nil {
		return err
	}
	return nil
}

// stageAgent keeps the running agent too, so a failed rollback can put it
// back.
func (r *rollback) stageAgent(ctx context.Context) error {
	return copyFile(r.Paths.AgentBinary(), r.Paths.AgentKept(r.newer.Version), 0o755)
}

// swap records the older release as installed before its agent runs: its
// own repair then finds itself installed (and below the floor, which only
// a rollback allows).
func (r *rollback) swap(ctx context.Context) error {
	r.st.Installed, r.st.Previous = r.older, nil
	r.st.Pending = &release.Pending{From: r.newer, To: r.older.Version}
	if err := r.st.Save(r.Paths); err != nil {
		return err
	}
	r.swapped = true
	r.Logf("Swapping back to %s", r.older.Version)
	if err := putBack(ctx, r.Deps, r.older); err != nil {
		return err
	}
	return restart(ctx, r.Deps)
}

func (r *rollback) repair(ctx context.Context) error {
	_, err := r.Run.Run(ctx, sysexec.Cmd{Path: r.Paths.AgentBinary(), Args: []string{"bootstrap", "--repair"}})
	return err
}

func (r *rollback) health(ctx context.Context) error {
	check := r.Health
	if check == nil {
		check = Healthy(r.Deps)
	}
	return check(ctx, r.older.Version)
}

// record clears the pending swap: the older release stays.
func (r *rollback) record(ctx context.Context) error {
	r.st.Pending = nil
	if err := r.st.Save(r.Paths); err != nil {
		return err
	}
	// Nothing is left to roll back to (one step only), and the release now
	// live is the binary in place: the kept copies go.
	if err := os.RemoveAll(r.Paths.AgentKeepDir()); err != nil {
		r.Logf("Couldn't remove the kept agents: %v", err)
	}
	r.Logf("Rolled back to %s; the next upgrade may go to %s or newer", r.older.Version, r.st.Floor)
	return nil
}

// putNewerBack undoes a failed rollback: the newer release is live and
// installed again, with the older one still kept. If it fails, release.json
// still says pending, and Recover finishes it.
func (r *rollback) putNewerBack(ctx context.Context) error {
	r.Logf("Putting %s back", r.newer.Version)
	if err := putBack(ctx, r.Deps, r.newer); err != nil {
		return err
	}
	if err := restart(ctx, r.Deps); err != nil {
		return err
	}
	older := r.older
	r.st.Installed, r.st.Previous, r.st.Pending = r.newer, &older, nil
	if err := r.st.Save(r.Paths); err != nil {
		return err
	}
	pruneKept(r.Deps, r.older.Version)
	return nil
}
