package commands

import (
	"context"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/jobs"
)

func jobStatus(m *jobs.Manager) Handler {
	return func(ctx context.Context, p contract.Params) (any, error) {
		return m.Status(ctx, p.(*contract.JobStatusParams).Job)
	}
}
