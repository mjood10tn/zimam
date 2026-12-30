package commands

import (
	"context"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/firewall"
	"github.com/mjood10tn/zimam/agent/internal/jobs"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
)

func init() {
	// These checks need the server's state (sshd -T, UFW's rules), so they run
	// at submit as well as in the job: the panel hears of a conflict at once.
	jobPrechecks["firewall.rules"] = func(d sysexec.Deps) jobs.Precheck {
		return func(ctx context.Context, p contract.Params) error {
			return firewall.Check(ctx, d, p.(*contract.FirewallRulesParams).Rules)
		}
	}
	jobHandlers["firewall.rules"] = firewallRules
}

// firewallRules applies the owner's rules as a guarded change (R06-D1, D3).
func firewallRules(ctx context.Context, j *jobs.Context, p contract.Params) (any, error) {
	id, deadline, err := firewall.Apply(ctx, j.Deps(), p.(*contract.FirewallRulesParams).Rules)
	if err != nil {
		return nil, err
	}
	return contract.FirewallRulesResult{Change: id, Deadline: deadline}, nil
}

func firewallStatus(d sysexec.Deps) Handler {
	return func(ctx context.Context, _ contract.Params) (any, error) { return firewall.Status(ctx, d) }
}
