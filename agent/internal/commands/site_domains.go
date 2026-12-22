package commands

import (
	"context"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/jobs"
	"github.com/mjood10tn/zimam/agent/internal/sites"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
)

func init() {
	jobPrechecks["site.domains"] = func(d sysexec.Deps) jobs.Precheck {
		return func(_ context.Context, p contract.Params) error {
			return sites.CheckDomains(d, *p.(*contract.SiteDomainsParams))
		}
	}
	jobHandlers["site.domains"] = siteDomains
}

// siteDomains sets a site's extra domains and, when the site has a
// certificate, puts them on it.
func siteDomains(ctx context.Context, j *jobs.Context, p contract.Params) (any, error) {
	return sites.ApplyDomains(ctx, j.Deps(), *p.(*contract.SiteDomainsParams))
}
