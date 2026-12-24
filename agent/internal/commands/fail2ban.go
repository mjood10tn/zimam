package commands

import (
	"context"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/cloudflare"
	"github.com/mjood10tn/zimam/agent/internal/fail2ban"
	"github.com/mjood10tn/zimam/agent/internal/jobs"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
)

func init() {
	jobHandlers["fail2ban.config"] = func(ctx context.Context, j *jobs.Context, p contract.Params) (any, error) {
		d := j.Deps()
		ranges, err := cloudflare.InUse(d.Paths)
		if err != nil {
			return nil, err
		}
		return fail2ban.Configure(ctx, d, *p.(*contract.Fail2banConfigParams), ranges)
	}
	jobPrechecks["fail2ban.unban"] = func(d sysexec.Deps) jobs.Precheck {
		return func(context.Context, contract.Params) error {
			if ok, err := fail2ban.Installed(d); err != nil || ok {
				return err
			}
			return &contract.AgentError{Code: contract.ErrNotFound, Message: "fail2ban isn't installed."}
		}
	}
	jobHandlers["fail2ban.unban"] = func(ctx context.Context, j *jobs.Context, p contract.Params) (any, error) {
		u := p.(*contract.Fail2banUnbanParams)
		ok, err := fail2ban.Unban(ctx, j.Deps(), u.Jail, u.Address)
		if err != nil {
			return nil, err
		}
		return contract.Fail2banUnbanResult{Jail: u.Jail, Address: u.Address, Unbanned: ok}, nil
	}
}

func fail2banStatus(d sysexec.Deps) Handler {
	return func(ctx context.Context, _ contract.Params) (any, error) { return fail2ban.Status(ctx, d) }
}
