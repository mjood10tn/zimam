package commands

import (
	"context"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/backup"
	"github.com/mjood10tn/zimam/agent/internal/config"
	"github.com/mjood10tn/zimam/agent/internal/jobs"
	"github.com/mjood10tn/zimam/agent/internal/release"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
	"github.com/mjood10tn/zimam/agent/internal/upgrade"
)

// zimam.upgrade (R07-D7) and zimam.rollback (R07-D9): the job unit runs this binary throughout, so
// replacing its file and restarting the agent's service doesn't stop it.
func init() {
	// Neither swaps the panel while a panel restore's record says pending
	// (v0.9.0 D9): recovery puts the database from before back first. The
	// precheck refuses early; Deps.Precheck checks again under the lock.
	for _, name := range []string{"zimam.upgrade", "zimam.rollback"} {
		jobPrechecks[name] = func(d sysexec.Deps) jobs.Precheck {
			return func(context.Context, contract.Params) error { return backup.CheckPanelRestoreFinished(d.Paths) }
		}
	}
	jobHandlers["zimam.upgrade"] = func(ctx context.Context, j *jobs.Context, p contract.Params) (any, error) {
		d, err := upgrade.SystemDeps(j.Deps(), j.Helper)
		if err != nil {
			return nil, err
		}
		d.Precheck = func() error { return backup.CheckPanelRestoreFinished(j.Paths) }
		return upgrade.Run(ctx, d, p.(*contract.ZimamUpgradeParams).Version)
	}
	// zimam.rollback (R07-D9): one step back, to what the last upgrade
	// replaced.
	jobHandlers["zimam.rollback"] = func(ctx context.Context, j *jobs.Context, _ contract.Params) (any, error) {
		d, err := upgrade.SystemDeps(j.Deps(), j.Helper)
		if err != nil {
			return nil, err
		}
		d.Precheck = func() error { return backup.CheckPanelRestoreFinished(j.Paths) }
		return upgrade.Rollback(ctx, d)
	}
	// zimam.refresh_updates (R07-D6): download the signed channel now.
	jobHandlers["zimam.refresh_updates"] = func(ctx context.Context, j *jobs.Context, _ contract.Params) (any, error) {
		d, err := upgrade.SystemDeps(j.Deps(), j.Helper)
		if err != nil {
			return nil, err
		}
		return upgrade.Refresh(ctx, d)
	}
	// zimam.auto_patch (R07-D10): maintenance reads the setting.
	jobHandlers["zimam.auto_patch"] = func(ctx context.Context, j *jobs.Context, p contract.Params) (any, error) {
		return upgrade.SetAutoPatch(ctx, j.Deps(), *p.(*contract.AutoPatch))
	}
	// zimam.channel (R10-D9): follow stable releases or pre-releases too.
	jobHandlers["zimam.channel"] = func(ctx context.Context, j *jobs.Context, p contract.Params) (any, error) {
		d, err := upgrade.SystemDeps(j.Deps(), j.Helper)
		if err != nil {
			return nil, err
		}
		return upgrade.SetChannel(ctx, d, p.(*contract.ZimamChannelParams).Channel)
	}
}

// zimamUpdates answers zimam.updates from the cached channel (R07-D6). It
// reads agent.json on every call, since zimam.auto_patch changes it.
func zimamUpdates(d sysexec.Deps) Handler {
	return func(context.Context, contract.Params) (any, error) {
		cfg, err := config.Load(d.Paths)
		if err != nil {
			return nil, err
		}
		res, err := upgrade.Updates(d.Paths, cfg, release.Version)
		if err != nil {
			return nil, err
		}
		return contract.ZimamUpdatesAnswer(res), nil
	}
}
