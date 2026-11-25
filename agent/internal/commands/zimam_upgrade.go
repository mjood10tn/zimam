package commands

import (
	"context"

	"zimam/agent/contract"
	"zimam/agent/internal/jobs"
	"zimam/agent/internal/upgrade"
)

// zimam.upgrade (R07-D7) and zimam.rollback (R07-D9): the job unit runs this binary throughout, so
// replacing its file and restarting the agent's service doesn't stop it.
func init() {
	jobHandlers["zimam.upgrade"] = func(ctx context.Context, j *jobs.Context, p contract.Params) (any, error) {
		d, err := upgrade.SystemDeps(j.Deps(), j.Helper)
		if err != nil {
			return nil, err
		}
		return upgrade.Run(ctx, d, p.(*contract.ZimamUpgradeParams).Version)
	}
	// zimam.rollback (R07-D9): one step back, to what the last upgrade
	// replaced.
	jobHandlers["zimam.rollback"] = func(ctx context.Context, j *jobs.Context, _ contract.Params) (any, error) {
		d, err := upgrade.SystemDeps(j.Deps(), j.Helper)
		if err != nil {
			return nil, err
		}
		return upgrade.Rollback(ctx, d)
	}
}
