package commands

import (
	"context"
	"errors"
	"io/fs"
	"os"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/helper"
	"github.com/mjood10tn/zimam/agent/internal/siteprocs"
	"github.com/mjood10tn/zimam/agent/internal/sites"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
)

// siteList answers site.list: every site the agent has a state file for, so
// the panel can bring its records in line with the server after a restore
// (v0.9.0, D10). A site whose provision didn't finish has no state file and
// isn't listed. Worker and cron commands live only in the scripts in each
// site's home, which the helper reads as the site user.
func siteList(d sysexec.Deps) Handler {
	return func(ctx context.Context, _ contract.Params) (any, error) {
		h := &helper.Client{AgentBinary: d.Paths.AgentBinary()}
		return listSites(ctx, d, h, helper.LookupAccount)
	}
}

func listSites(ctx context.Context, d sysexec.Deps, h siteprocs.ScriptReader, lookup sites.Lookup) (contract.SiteListResult, error) {
	all, err := sites.All(d.Paths)
	if err != nil {
		return contract.SiteListResult{}, err
	}
	res := contract.SiteListResult{Sites: make([]contract.SiteSummary, 0, len(all))}
	for _, st := range all {
		s, err := siteSummary(ctx, d, h, lookup, st)
		if err != nil {
			return contract.SiteListResult{}, err
		}
		res.Sites = append(res.Sites, s)
	}
	return res, nil
}

func siteSummary(ctx context.Context, d sysexec.Deps, h siteprocs.ScriptReader, lookup sites.Lookup, st sites.State) (contract.SiteSummary, error) {
	sec := st.Security
	hsts := contract.HSTS{IncludeSubdomains: sec.HSTSIncludeSubdomains}
	if sec.HSTSMaxAge != 0 {
		age := contract.HSTSMaxAge(sec.HSTSMaxAge)
		hsts.MaxAge = &age
	}
	_, certErr := os.Stat(d.Paths.LetsEncryptCert("zimam-" + string(st.Name)))
	s := contract.SiteSummary{
		Name: st.Name, Domain: st.Domain,
		Aliases:         contract.Aliases(append([]contract.Domain{}, st.Aliases...)),
		RedirectAliases: st.RedirectAliases,
		Type:            st.Type, PHPVersion: st.PHPVersion,
		HTTPS: certErr == nil,
		Security: contract.SiteSummarySecurity{
			ForceHTTPS: sec.ForceHTTPS, HSTS: hsts, HeadersPreset: sec.HeadersPreset,
			BlockRiskyFunctions: sec.BlockRiskyFunctions, RestrictToSiteFolder: sec.RestrictToSiteFolder,
			IPAllow: nonNilIPs(sec.IPAllow), IPDeny: nonNilIPs(sec.IPDeny), PasswordProtection: sec.PasswordProtection,
		},
		Databases:  append([]contract.DatabaseName{}, st.Databases...),
		DBUser:     st.DBUser,
		Repository: st.Repository, Branch: st.Branch,
		Workers: []contract.SiteSummaryWorker{},
	}
	if len(st.Workers) == 0 && st.Cron == nil {
		return s, nil
	}
	a, err := lookup("s_" + string(st.Name))
	if err != nil {
		return s, err
	}
	for _, w := range st.Workers {
		spec := w.Spec()
		if w.Kind == contract.WorkerCustom {
			// A script that's gone leaves the command empty: the listing
			// still tells the panel the worker exists.
			cmd, err := siteprocs.ReadWorkerCommand(ctx, h, a, w.ID)
			if err != nil && !errors.Is(err, fs.ErrNotExist) {
				return s, err
			}
			spec.Command = cmd
		}
		s.Workers = append(s.Workers, contract.SiteSummaryWorker(spec))
	}
	if c := st.Cron; c != nil {
		s.Cron = &contract.SiteSummaryCron{Scheduler: c.Scheduler, Jobs: contract.SiteSummaryCronJobList{}}
		for _, j := range c.Jobs {
			spec := contract.CronJobSpec{ID: j.ID, Schedule: j.Schedule, Enabled: j.Enabled}
			// Only an enabled job has a script; a disabled one's command
			// isn't kept on the server.
			if j.Enabled {
				cmd, err := siteprocs.ReadCronCommand(ctx, h, a, j.ID)
				if err != nil && !errors.Is(err, fs.ErrNotExist) {
					return s, err
				}
				spec.Command = cmd
			}
			s.Cron.Jobs = append(s.Cron.Jobs, contract.SiteSummaryCronJob(spec))
		}
	}
	return s, nil
}

func nonNilIPs(l contract.IPList) contract.IPList {
	if l == nil {
		return contract.IPList{}
	}
	return l
}
