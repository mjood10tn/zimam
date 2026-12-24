package commands

import (
	"context"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/helper"
	"github.com/mjood10tn/zimam/agent/internal/jobs"
	"github.com/mjood10tn/zimam/agent/internal/sites"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
)

func init() {
	jobPrechecks["site.provision"] = func(d sysexec.Deps) jobs.Precheck {
		return func(_ context.Context, p contract.Params) error {
			return sites.Check(d, *p.(*contract.SiteProvisionParams))
		}
	}
	jobHandlers["site.provision"] = siteProvision
}

// siteProvision checks again, since another site may have taken the domain
// since the job was accepted, then provisions the site (§9.2). Last it has
// fail2ban watch the site's auth-failures.log, which exists once Nginx has
// loaded the vhost. The site is made either way, so a failure is only in the
// job log.
func siteProvision(ctx context.Context, j *jobs.Context, p contract.Params) (any, error) {
	params := *p.(*contract.SiteProvisionParams)
	d := j.Deps()
	if err := sites.Check(d, params); err != nil {
		return nil, err
	}
	res, err := sites.Provision(ctx, d, j.Helper, helper.LookupAccount, params)
	if err != nil {
		return res, err
	}
	sites.SyncFail2banLogs(ctx, d, "")
	return res, nil
}
