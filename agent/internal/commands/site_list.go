package commands

import (
	"context"
	"encoding/json"
	"errors"
	"io/fs"
	"os"
	"time"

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
	reads, cancel := context.WithTimeout(ctx, listReadBudget)
	defer cancel()
	room := commandRoom
	for _, st := range all {
		s, err := siteSummary(ctx, reads, &room, d, h, lookup, st)
		if err != nil {
			return contract.SiteListResult{}, err
		}
		res.Sites = append(res.Sites, s)
	}
	return res, nil
}

// siteSummary is one site's entry. Its script reads share one budget,
// taken from reads, the whole list's. Its commands take their size from
// room, the whole list's too.
func siteSummary(ctx, reads context.Context, room *int, d sysexec.Deps, h siteprocs.ScriptReader, lookup sites.Lookup, st sites.State) (contract.SiteSummary, error) {
	sec := st.Security
	hsts := contract.HSTS{IncludeSubdomains: sec.HSTSIncludeSubdomains}
	if sec.HSTSMaxAge != 0 {
		age := contract.HSTSMaxAge(sec.HSTSMaxAge)
		hsts.MaxAge = &age
	}
	_, certErr := os.Stat(d.Paths.LetsEncryptCert(sites.CertName(st.Name)))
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
		Repository: st.Repository, Branch: st.Branch, Github: st.Github,
		Workers: []contract.SiteSummaryWorker{},
	}
	if len(st.Workers) == 0 && st.Cron == nil {
		return s, nil
	}
	a, err := lookup("s_" + string(st.Name))
	if err != nil {
		return s, err
	}
	budget, cancel := context.WithTimeout(reads, siteReadBudget)
	defer cancel()
	for _, w := range st.Workers {
		spec := w.Spec()
		if w.Kind == contract.WorkerCustom {
			cmd, err := scriptCommand(ctx, budget, room, d, st.Name, "worker "+string(w.ID), func(ctx context.Context) (contract.OwnerCommand, error) {
				return siteprocs.ReadWorkerCommand(ctx, h, a, w.ID)
			})
			if err != nil {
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
				cmd, err := scriptCommand(ctx, budget, room, d, st.Name, "cron job "+string(j.ID), func(ctx context.Context) (contract.OwnerCommand, error) {
					return siteprocs.ReadCronCommand(ctx, h, a, j.ID)
				})
				if err != nil {
					return s, err
				}
				spec.Command = cmd
			}
			s.Cron.Jobs = append(s.Cron.Jobs, contract.SiteSummaryCronJob(spec))
		}
	}
	return s, nil
}

// The script reads' budgets. The helper runs as the site user, who can stop
// each one it starts, so a read may last until its budget ends. One site's
// reads share siteReadBudget, and all sites' share listReadBudget, well
// inside the 30 s a direct command has (Server.DirectTimeout, §5.2): a stalled
// site costs at most its own budget, and the list still answers.
var (
	siteReadBudget = 5 * time.Second
	listReadBudget = 15 * time.Second
)

// commandRoom is how much of the answer the commands may take together, as
// JSON, which can write one byte as six. The panel refuses an answer over
// 1 MiB. One site with every worker and cron job it may have needs about
// 250 KB.
const commandRoom = 512 << 10

// scriptCommand is one command line read back for the listing. The script
// lives in the site's home, so the site user can remove it, chmod it or
// rewrite it: anything wrong with it lists the job or worker with an empty
// command and a line in the log, never a failed site.list. Otherwise one
// site could fail every panel restore, whose after-restore step needs the
// list (D10). A line that reads back is checked as an OwnerCommand too,
// because the panel sends it back in site.workers or site.cron. Once the
// site's budget is spent, its other scripts aren't read at all. A command
// that doesn't fit in what is left of room is listed empty too. Only ctx,
// the command's own context, ending fails the list.
func scriptCommand(ctx, budget context.Context, room *int, d sysexec.Deps, site contract.SiteName, what string, read func(context.Context) (contract.OwnerCommand, error)) (contract.OwnerCommand, error) {
	if err := ctx.Err(); err != nil {
		return "", err
	}
	if budget.Err() != nil {
		d.Logf("Listing site %s's %s with no command: the time for reading its scripts ran out", site, what)
		return "", nil
	}
	cmd, err := read(budget)
	if err == nil {
		err = cmd.Validate()
	}
	if err == nil {
		b, _ := json.Marshal(cmd) // a string: this can't fail
		if len(b) > *room {
			d.Logf("Listing site %s's %s with no command: the commands of all sites don't fit in one answer", site, what)
			return "", nil
		}
		*room -= len(b)
		return cmd, nil
	}
	if ctx.Err() != nil {
		return "", ctx.Err()
	}
	if !errors.Is(err, fs.ErrNotExist) {
		d.Logf("Listing site %s's %s with no command: its script can't be read back: %v", site, what, err)
	}
	return "", nil
}

func nonNilIPs(l contract.IPList) contract.IPList {
	if l == nil {
		return contract.IPList{}
	}
	return l
}
