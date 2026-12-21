package commands

import (
	"context"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/backup"
	"github.com/mjood10tn/zimam/agent/internal/helper"
	"github.com/mjood10tn/zimam/agent/internal/jobs"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
)

// panel.restore (v0.9.0 D9): the panel's database from a backup, or with
// undo the one the last restore kept. The precheck refuses what needs no
// download; the job checks it again under its locks.
func init() {
	jobPrechecks["panel.restore"] = func(d sysexec.Deps) jobs.Precheck {
		return func(_ context.Context, p contract.Params) error {
			_, err := backup.CheckPanelRestore(d, p.(*contract.PanelRestoreParams))
			return err
		}
	}
	jobHandlers["panel.restore"] = func(ctx context.Context, j *jobs.Context, p contract.Params) (any, error) {
		env := backup.RestoreEnv{Helper: j.Helper, Lookup: helper.LookupAccount, Job: j.ID}
		return backup.RestorePanel(ctx, j.Deps(), env, *p.(*contract.PanelRestoreParams))
	}
}
