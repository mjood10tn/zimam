package upgrade

import (
	"context"
	"errors"
	"fmt"
	"io"
	"os"
	"path/filepath"
	"time"

	"github.com/mjood10tn/zimam/agent/internal/release"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
)

const systemctl = "/usr/bin/systemctl"

// recoverTimeout bounds each systemctl Recover runs, so one that hangs
// can't keep the agent from starting or maintenance from ending.
const recoverTimeout = 30 * time.Second

// swapBackTime is how long swapping back may take. The steps end that long
// before the job does, and systemd gives a job it stops 90 seconds.
const swapBackTime = time.Minute

// stepsContext is the context an upgrade's or a rollback's steps run with: it
// ends early enough to swap back within the job's time.
func stepsContext(ctx context.Context) (context.Context, context.CancelFunc) {
	deadline, ok := ctx.Deadline()
	if !ok {
		return context.WithCancel(ctx)
	}
	return context.WithDeadline(ctx, deadline.Add(-swapBackTime))
}

// swapBackContext is the context to swap back with after a step failed. The
// end of the job may be why it failed, so it doesn't end with the job's.
func swapBackContext(ctx context.Context) (context.Context, context.CancelFunc) {
	return context.WithTimeout(context.WithoutCancel(ctx), swapBackTime)
}

// stageAgent writes the new agent beside the running one, and keeps a copy
// of the running one for a rollback (R07-D7 step 4).
func (u *run) stageAgent(ctx context.Context) error {
	p := u.Paths
	if err := copyFile(u.agent, p.AgentBinary()+".new", 0o755); err != nil {
		return err
	}
	if err := os.MkdirAll(p.AgentKeepDir(), 0o700); err != nil {
		return err
	}
	if err := os.Chmod(p.AgentKeepDir(), 0o700); err != nil {
		return err
	}
	return copyFile(p.AgentBinary(), p.AgentKept(u.st.Installed.Version), 0o755)
}

// swap puts the new agent and panel live and restarts them (R07-D7 step
// 5). release.json says pending first: a swap cut short by a crash is
// found and undone by Recover.
func (u *run) swap(ctx context.Context) error {
	p := u.Paths
	u.st.Pending = &release.Pending{From: u.st.Installed, To: u.to}
	if err := u.st.Save(p); err != nil {
		return err
	}
	u.swapped = true
	if err := os.Rename(p.AgentBinary()+".new", p.AgentBinary()); err != nil {
		return err
	}
	if err := u.Helper.SymlinkSwap(ctx, u.Zimam, "panel/current", "releases/"+u.to); err != nil {
		return err
	}
	u.Logf("Restarting the agent and the panel on %s", u.to)
	return restart(ctx, u.Deps)
}

// swapBack puts the installed release's agent and panel back, restarts
// them, and clears the pending swap. If it fails, release.json still says
// pending, and Recover finishes it.
func (u *run) swapBack(ctx context.Context) error {
	u.Logf("Swapping back to %s", u.st.Installed.Version)
	if err := putBack(ctx, u.Deps, u.st.Installed); err != nil {
		return err
	}
	if err := restart(ctx, u.Deps); err != nil {
		return err
	}
	u.st.Pending = nil
	return u.st.Save(u.Paths)
}

// putBack makes in the live release on disk again: its kept agent binary
// and its panel release. The caller restarts them.
func putBack(ctx context.Context, d Deps, in release.Installed) error {
	p := d.Paths
	if err := copyFile(p.AgentKept(in.Version), p.AgentBinary()+".new", 0o755); err != nil {
		return err
	}
	if err := os.Rename(p.AgentBinary()+".new", p.AgentBinary()); err != nil {
		return err
	}
	panel := in.Panel
	if panel == "" {
		panel = in.Version
	}
	return d.Helper.SymlinkSwap(ctx, d.Zimam, "panel/current", "releases/"+panel)
}

// restart restarts the agent and the panel's queue worker, and reloads the
// panel's PHP pool so it runs the release current points at.
func restart(ctx context.Context, d Deps) error {
	if _, err := d.Run.Run(ctx, sysexec.Cmd{Path: systemctl, Args: []string{"restart", "zimam-agent.service", "zimam-panel-queue.service"}}); err != nil {
		return err
	}
	return reloadPanel(ctx, d)
}

func reloadPanel(ctx context.Context, d Deps) error {
	_, err := d.Run.Run(ctx, sysexec.Cmd{Path: systemctl, Args: []string{"reload", "php" + string(d.Config.PanelPHP) + "-fpm"}})
	return err
}

// Recover undoes a swap a crash interrupted: release.json says pending and
// no upgrade holds the lock (R07 review focus). It puts the installed
// release back, which is known to work, and says whether it did anything.
// The agent runs it as it starts, and maintenance runs it too.
func Recover(ctx context.Context, d Deps) (bool, error) {
	p := d.Paths
	unlock, ok, err := sysexec.TryLock(p.UpgradeLock())
	if err != nil || !ok {
		return false, err
	}
	defer unlock()
	st, err := release.LoadState(p, d.Running)
	if err != nil || st.Pending == nil {
		return false, err
	}
	d.Logf("An upgrade from %s to %s was interrupted; putting %s back", st.Pending.From.Version, st.Pending.To, st.Pending.From.Version)
	failed := func(err error) (bool, error) {
		return false, fmt.Errorf("putting %s back after an interrupted upgrade: %w", st.Installed.Version, err)
	}
	found := st
	st.Installed, st.Pending = st.Pending.From, nil
	if found.Installed.Version == found.Pending.To {
		if release.CompareVersions(found.Pending.To, st.Installed.Version) < 0 {
			// A rollback records the older release as installed before it swaps:
			// putting the newer one back keeps the older one for the rollback.
			st.Previous = &found.Installed
		} else {
			// The new agent's repair recorded the upgrade, so previous is the
			// release put back now, and the one before it isn't known any more.
			st.Previous = nil
		}
	}
	if err := putBack(ctx, d, st.Installed); err != nil {
		return failed(err)
	}
	rctx, cancel := context.WithTimeout(ctx, recoverTimeout)
	defer cancel()
	if err := reloadPanel(rctx, d); err != nil {
		d.Logf("Reloading the panel's PHP failed: %v", err)
	}
	if err := ctx.Err(); err != nil {
		return failed(err)
	}
	// Saved before the restarts, which stop the agent that runs this: one
	// that found the swap still pending would restart itself again and again.
	if err := st.Save(p); err != nil {
		return failed(err)
	}
	// Only the restarts are left, and a stop of this process must not skip
	// them: whoever runs this may not be the agent they restart. A unit that
	// can't be restarted still runs the newer release, so the swap goes back
	// to pending. The agent comes last, as its restart ends this process.
	for _, unit := range []string{"zimam-panel-queue.service", "zimam-agent.service"} {
		if err := queueRestart(context.WithoutCancel(ctx), d, unit); err != nil {
			return failed(errors.Join(err, found.Save(p)))
		}
	}
	return true, nil
}

// queueRestart queues a unit's restart without waiting for it: the agent
// can't wait for its own. A stop of the calling unit kills its systemctl too,
// perhaps before anything was queued, so a failure is tried once more; a
// second restart does no harm.
func queueRestart(ctx context.Context, d Deps, unit string) error {
	try := func() error {
		ctx, cancel := context.WithTimeout(ctx, recoverTimeout)
		defer cancel()
		_, err := d.Run.Run(ctx, sysexec.Cmd{Path: systemctl, Args: []string{"restart", "--no-block", unit}})
		return err
	}
	if try() == nil {
		return nil
	}
	return try()
}

// pruneKept keeps the agent binary of version alone (OQ7: one previous
// version). A file it can't delete is only logged: the release is already
// installed and recorded, and the next upgrade tries again.
func pruneKept(d Deps, version string) {
	dir := d.Paths.AgentKeepDir()
	entries, err := os.ReadDir(dir)
	if err != nil {
		d.Logf("Couldn't list the kept agents: %v", err)
	}
	keep := filepath.Base(d.Paths.AgentKept(version))
	for _, e := range entries {
		if e.Name() != keep {
			if err := os.Remove(filepath.Join(dir, e.Name())); err != nil && !errors.Is(err, os.ErrNotExist) {
				d.Logf("Couldn't remove an old kept agent: %v", err)
			}
		}
	}
}

// copyFile copies src to dst through a temporary file beside dst, so dst
// is either the old file or the whole new one.
func copyFile(src, dst string, mode os.FileMode) error {
	in, err := os.Open(src)
	if err != nil {
		return err
	}
	defer in.Close()
	tmp, err := os.CreateTemp(filepath.Dir(dst), "."+filepath.Base(dst)+".*")
	if err != nil {
		return err
	}
	defer os.Remove(tmp.Name()) // fails harmlessly once renamed
	if _, err := io.Copy(tmp, in); err != nil {
		tmp.Close()
		return err
	}
	if err := tmp.Chmod(mode); err != nil {
		tmp.Close()
		return err
	}
	if err := tmp.Sync(); err != nil {
		tmp.Close()
		return err
	}
	if err := tmp.Close(); err != nil {
		return err
	}
	return os.Rename(tmp.Name(), dst)
}
