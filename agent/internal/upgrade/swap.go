package upgrade

import (
	"context"
	"errors"
	"fmt"
	"io"
	"os"
	"path/filepath"

	"github.com/mjood10tn/zimam/agent/internal/paths"
	"github.com/mjood10tn/zimam/agent/internal/release"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
)

const systemctl = "/usr/bin/systemctl"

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
	return restart(ctx, u.Deps, false)
}

// swapBack puts the installed release's agent and panel back, restarts
// them, and clears the pending swap.
func (u *run) swapBack(ctx context.Context) error {
	u.Logf("Swapping back to %s", u.st.Installed.Version)
	if err := putBack(ctx, u.Deps, u.st.Installed, false); err != nil {
		return err
	}
	u.st.Pending = nil
	return u.st.Save(u.Paths)
}

// putBack makes in the live release again: its kept agent binary, its
// panel release, then a restart. noBlock is for the agent's own start,
// which can't wait for its own restart.
func putBack(ctx context.Context, d Deps, in release.Installed, noBlock bool) error {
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
	if err := d.Helper.SymlinkSwap(ctx, d.Zimam, "panel/current", "releases/"+panel); err != nil {
		return err
	}
	return restart(ctx, d, noBlock)
}

// restart restarts the agent and the panel's queue worker, and reloads the
// panel's PHP pool so it runs the release current points at.
func restart(ctx context.Context, d Deps, noBlock bool) error {
	args := []string{"restart"}
	if noBlock {
		args = append(args, "--no-block")
	}
	args = append(args, "zimam-agent.service", "zimam-panel-queue.service")
	if _, err := d.Run.Run(ctx, sysexec.Cmd{Path: systemctl, Args: args}); err != nil {
		return err
	}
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
	if err := putBack(ctx, d, st.Pending.From, true); err != nil {
		return false, fmt.Errorf("putting %s back after an interrupted upgrade: %w", st.Pending.From.Version, err)
	}
	// A rollback records the older release as installed before it swaps:
	// putting the newer one back keeps the older one for the rollback.
	if st.Installed.Version == st.Pending.To {
		older := st.Installed
		st.Previous = &older
	}
	st.Installed, st.Pending = st.Pending.From, nil
	return true, st.Save(p)
}

// pruneKept keeps the agent binary of version alone (OQ7: one previous
// version).
func pruneKept(p paths.Paths, version string) error {
	entries, err := os.ReadDir(p.AgentKeepDir())
	if err != nil {
		return err
	}
	keep := filepath.Base(p.AgentKept(version))
	for _, e := range entries {
		if e.Name() != keep {
			if err := os.Remove(filepath.Join(p.AgentKeepDir(), e.Name())); err != nil && !errors.Is(err, os.ErrNotExist) {
				return err
			}
		}
	}
	return nil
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
