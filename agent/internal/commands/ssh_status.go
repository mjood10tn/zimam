package commands

import (
	"context"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/sshd"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
)

func sshStatus(d sysexec.Deps) Handler {
	return func(ctx context.Context, _ contract.Params) (any, error) { return sshd.Status(ctx, d) }
}
