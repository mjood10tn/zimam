package commands

import (
	"context"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/deploy"
	"github.com/mjood10tn/zimam/agent/internal/helper"
	"github.com/mjood10tn/zimam/agent/internal/jobs"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
)

func init() {
	jobPrechecks["site.repo"] = func(d sysexec.Deps) jobs.Precheck {
		return func(_ context.Context, p contract.Params) error {
			return deploy.CheckRepo(d, *p.(*contract.SiteRepoParams))
		}
	}
	jobHandlers["site.repo"] = siteRepo
}

// siteRepo connects a site to its GitHub repository and branch, with the
// site's own deploy key (R02-D3, R02-D4, R02-D7) or through the owner's
// GitHub App. It checks again first:
// the site may have been destroyed since the job was accepted.
func siteRepo(ctx context.Context, j *jobs.Context, p contract.Params) (any, error) {
	params := *p.(*contract.SiteRepoParams)
	d := j.Deps()
	if err := deploy.CheckRepo(d, params); err != nil {
		return nil, err
	}
	return deploy.Repo(ctx, d, j.Helper, helper.LookupAccount, params)
}
