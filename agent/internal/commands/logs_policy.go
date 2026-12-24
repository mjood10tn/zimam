package commands

import (
	"context"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/config"
	"github.com/mjood10tn/zimam/agent/internal/jobs"
	"github.com/mjood10tn/zimam/agent/internal/logpolicy"
	"github.com/mjood10tn/zimam/agent/internal/sites"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
)

func init() {
	jobHandlers["logs.policy"] = logsPolicy
}

// logsPolicy re-renders every rotation rule and the journald drop-in and
// restarts journald, then stores the retention periods and the per-site cap in
// agent.json (§11.4): stored first, a failed job would leave values the rules
// don't have. Maintenance reads the cap and the job retention from agent.json
// on its next run.
func logsPolicy(ctx context.Context, j *jobs.Context, p contract.Params) (any, error) {
	params := *p.(*contract.LogsPolicyParams)
	d := j.Deps()
	// Everything the rules are rendered from is read inside the lock: the
	// site list and agent.json may have changed while this job waited.
	err := logpolicy.WithLock(ctx, d.Paths, func() error {
		// agent.json has other writers (zimam.auto_patch, maintenance);
		// the config lock keeps their changes and this one apart.
		unlock, err := sysexec.Lock(ctx, d.Paths.ConfigLock())
		if err != nil {
			return err
		}
		defer unlock()
		cfg, err := config.Load(d.Paths)
		if err != nil {
			return err
		}
		cfg.LogRetentionDays, cfg.AuditRetentionDays, cfg.SiteLogCapBytes = params.RetentionDays, params.AuditRetentionDays, params.SiteCapBytes
		all, err := sites.All(d.Paths)
		if err != nil {
			return err
		}
		list := make([]logpolicy.Site, 0, len(all))
		for _, st := range all {
			list = append(list, logpolicy.Site{Name: st.Name, Type: st.Type})
		}
		d.Logf("Keeping logs %d days, the audit log %d days, and at most %d bytes of logs per site", params.RetentionDays, params.AuditRetentionDays, params.SiteCapBytes)
		if err := logpolicy.Apply(ctx, d, logpolicy.Policy{RetentionDays: params.RetentionDays, AuditRetentionDays: params.AuditRetentionDays, SiteCapBytes: params.SiteCapBytes}, list); err != nil {
			return err
		}
		return config.Save(d.Paths, cfg)
	})
	if err != nil {
		return nil, err
	}
	return contract.LogsPolicyResult(params), nil
}
