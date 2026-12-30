// Package upgrade moves a server to a newer signed release, and back
// (v0.7.0 plan, R07-D7, D9). It does what an installer repair run does,
// without SSH: verify, download, stage the panel and the agent, swap both,
// let the new agent converge the server, check its health, and swap both
// back if anything after the swap fails.
package upgrade

import (
	"context"
	"errors"
	"fmt"
	"os"
	"time"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/bootstrap"
	"github.com/mjood10tn/zimam/agent/internal/helper"
	"github.com/mjood10tn/zimam/agent/internal/release"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
)

// Deps is what an upgrade needs besides sysexec's: the helper for zimam's
// home, the release keys and base URL this agent was built with, its own
// version, and the health check (nil: Healthy).
type Deps struct {
	sysexec.Deps
	Helper  bootstrap.Helper
	Zimam   helper.Account
	Keys    release.KeySet
	BaseURL string
	Running string // this agent's version, release.Version
	Health  func(ctx context.Context, version string) error
	// MigrateTimeout bounds the panel's migrations (R07 review focus): a
	// migration that outlasts it is stopped before anything is swapped.
	// Zero means defaultMigrateTimeout.
	MigrateTimeout time.Duration
	// Precheck, if set, runs once the upgrade lock is held and before the
	// first step: a refusal changes nothing. The caller's own check before
	// the lock can't see what changed while it waited, such as a panel
	// restore that stopped and left its swap to undo (v0.9.0 D9).
	Precheck func() error
	// CLI marks a run by root from a shell: it submits no job the panel could
	// follow, so cli-runs.json keeps it for the panel's history.
	CLI bool
}

// locked takes the upgrade lock and runs the precheck under it. A run that
// died is settled before this one changes the release it is judged by.
func (d Deps) locked(ctx context.Context) (unlock func(), err error) {
	unlock, err = sysexec.Lock(ctx, d.Paths.UpgradeLock())
	if err != nil {
		return nil, err
	}
	d.settleCLIRuns()
	if d.Precheck != nil {
		if err := d.Precheck(); err != nil {
			unlock()
			return nil, err
		}
	}
	return unlock, nil
}

// defaultMigrateTimeout leaves the 1800 s job room for everything else.
const defaultMigrateTimeout = 15 * time.Minute

// StepError is a step that failed: an upgrade's failure names its step.
type StepError struct {
	Step string
	Err  error
}

func (e *StepError) Error() string { return fmt.Sprintf("upgrade step %s: %v", e.Step, e.Err) }
func (e *StepError) Unwrap() error { return e.Err }

func conflict(format string, args ...any) error {
	return &contract.AgentError{Code: contract.ErrConflict, Message: fmt.Sprintf(format, args...)}
}

// Run upgrades the server to version to. It holds the upgrade lock
// throughout. A failure in verify, download or stage-panel changes nothing
// live; from stage-agent on, both the agent and the panel are swapped back
// to the installed release, which is restarted, also when the job ran out of
// time or was stopped. The job unit keeps running
// this (old) binary after its file is replaced (Task 1's spike).
func Run(ctx context.Context, d Deps, to contract.ReleaseVersion) (contract.UpgradeResult, error) {
	unlock, err := d.locked(ctx)
	if err != nil {
		return contract.UpgradeResult{}, err
	}
	defer unlock()
	ended := d.recordCLIRun(string(to))
	res, err := upgradeSteps(ctx, d, to)
	ended(err)
	return res, err
}

func upgradeSteps(ctx context.Context, d Deps, to contract.ReleaseVersion) (contract.UpgradeResult, error) {
	p := d.Paths
	u := &run{Deps: d, to: string(to)}
	res := contract.UpgradeResult{To: to}
	sctx, cancel := sysexec.EndEarly(ctx, swapBackTime)
	defer cancel()
	step := func(name string, f func(context.Context) error) error {
		d.Logf("== %s", name)
		if err := f(sctx); err != nil {
			return &StepError{Step: name, Err: err}
		}
		return nil
	}
	for _, s := range []struct {
		name string
		f    func(context.Context) error
	}{{"verify", u.verify}, {"download", u.download}, {"stage-panel", u.stagePanel}} {
		if err := step(s.name, s.f); err != nil {
			u.cleanDownloads()
			return res, err
		}
	}
	res.From = contract.ReleaseVersion(u.st.Installed.Version)
	for _, s := range []struct {
		name string
		f    func(context.Context) error
	}{{"stage-agent", u.stageAgent}, {"swap", u.swap}, {"repair", u.repair}, {"health", u.health}, {"record", u.record}} {
		if err := step(s.name, s.f); err != nil {
			if u.swapped {
				bctx, cancel := swapBackContext(ctx)
				defer cancel()
				if berr := u.swapBack(bctx); berr != nil {
					err = fmt.Errorf("%w; swapping back to %s also failed: %v", err, u.st.Installed.Version, berr)
				}
			}
			os.Remove(p.AgentBinary() + ".new")
			u.cleanDownloads()
			return res, err
		}
	}
	u.cleanDownloads()
	return res, nil
}

// run is one upgrade and what its steps learn.
type run struct {
	Deps
	to      string
	st      release.State
	m       *release.Manifest
	sha     string // the manifest's SHA-256
	agent   string // the downloaded agent's path
	panel   string // the downloaded panel tarball's path
	swapped bool   // the agent or the panel was swapped
}

func (u *run) verify(ctx context.Context) error {
	if len(u.Keys) == 0 {
		return errors.New("this agent carries no release keys (a development build), so it can't verify a release")
	}
	st, err := release.LoadState(u.Paths, u.Running)
	if err != nil {
		return err
	}
	if st.Pending != nil {
		return conflict("an earlier upgrade to %s was interrupted; the agent's next start puts %s back", st.Pending.To, st.Pending.From.Version)
	}
	u.st = st
	switch c := release.CompareVersions(u.to, st.Installed.Version); {
	case c == 0:
		return conflict("release %s is already installed", u.to)
	case c < 0:
		return conflict("release %s is older than the installed %s; an upgrade only moves forward", u.to, st.Installed.Version)
	}
	channel, err := u.releaseChannel(ctx)
	if err != nil {
		return err
	}
	follows := u.Config.ReleaseChannel()
	if !channel.For(follows).Lists(u.to) {
		if follows == contract.ChannelStable && release.PreRelease(string(u.to)) {
			return conflict("release %s is a pre-release, and this server follows stable releases; choose the pre-release channel on the Updates page first", u.to)
		}
		return conflict("release %s isn't in the signed channel", u.to)
	}
	m, sha, err := u.fetchManifest(ctx)
	if err != nil {
		return err
	}
	if err := channel.Check(m); err != nil {
		return err
	}
	if err := st.Allows(m); err != nil {
		return conflict("%v", err)
	}
	u.m, u.sha = m, sha
	u.Logf("Release %s verified: signed by %s, listed in the signed channel", m.Version, m.KeyID)
	return nil
}

func (u *run) stagePanel(ctx context.Context) error {
	timeout := u.MigrateTimeout
	if timeout == 0 {
		timeout = defaultMigrateTimeout
	}
	ctx, cancel := context.WithTimeout(ctx, timeout)
	defer cancel()
	err := bootstrap.StagePanel(ctx, u.Deps.Deps, u.Helper, u.Zimam, u.to, u.panel)
	if err != nil && ctx.Err() != nil {
		return fmt.Errorf("the panel's migrations didn't finish within %s: %w", timeout, ctx.Err())
	}
	return err
}

// repair runs the new agent's bootstrap --repair: units, templates and the
// log policy converge to the new release (R07-D7 step 6).
func (u *run) repair(ctx context.Context) error {
	_, err := u.Run.Run(ctx, sysexec.Cmd{Path: u.Paths.AgentBinary(), Args: []string{"bootstrap", "--repair"}})
	return err
}

func (u *run) health(ctx context.Context) error {
	check := u.Health
	if check == nil {
		check = Healthy(u.Deps)
	}
	return check(ctx, u.to)
}

// record makes the new release the installed one, with the old one kept
// for a rollback, and keeps only that one old agent binary (OQ7). u.st
// changes once release.json is saved: until then swapBack needs the old
// release in it.
func (u *run) record(ctx context.Context) error {
	from, st := u.st.Installed.Version, u.st
	st.Record(u.m, u.sha)
	st.Pending = nil
	if err := st.Save(u.Paths); err != nil {
		return err
	}
	u.st = st
	// The same test as rollback.verify: a rollback stays within a minor.
	if release.Minor(from) == release.Minor(string(u.to)) {
		u.Logf("Release %s installed; %s is kept for a rollback", u.to, from)
	} else {
		u.Logf("Release %s installed; %s is kept, but a rollback to it isn't offered because it is from an older minor release", u.to, from)
	}
	pruneKept(u.Deps, from)
	return nil
}

func (u *run) cleanDownloads() {
	if err := os.RemoveAll(downloadDir(u.Paths, u.to)); err != nil && !errors.Is(err, os.ErrNotExist) {
		u.Logf("Couldn't remove the downloads: %v", err)
	}
}

// SystemDeps is a real server's Deps: zimam's account, the helper, and the
// release keys, base URL and version this agent was built with. A
// development build carries no keys, and its upgrades fail to verify.
func SystemDeps(d sysexec.Deps, h *helper.Client) (Deps, error) {
	zimam, err := helper.LookupAccount("zimam")
	if err != nil {
		return Deps{}, err
	}
	keys, _ := release.BuildKeys()
	return Deps{Deps: d, Helper: h, Zimam: zimam, Keys: keys, BaseURL: release.BaseURL, Running: release.Version}, nil
}
