package commands

import (
	"context"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/jobs"
	"github.com/mjood10tn/zimam/agent/internal/sshd"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
)

func init() {
	// A port UFW closes is refused at submit too, as in firewall.rules.
	jobPrechecks["ssh.settings"] = func(d sysexec.Deps) jobs.Precheck {
		return func(ctx context.Context, p contract.Params) error {
			_, err := sshd.CheckPorts(ctx, d, p.(*contract.SSHSettingsParams).Ports)
			return err
		}
	}
	jobHandlers["ssh.settings"] = sshSettings
}

// sshSettings writes the SSH settings as a guarded change (R06-D1, D4).
func sshSettings(ctx context.Context, j *jobs.Context, p contract.Params) (any, error) {
	id, deadline, err := sshd.Apply(ctx, j.Deps(), *p.(*contract.SSHSettingsParams))
	if err != nil {
		return nil, err
	}
	return contract.SSHSettingsResult{Change: id, Deadline: deadline}, nil
}
