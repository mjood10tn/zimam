package bootstrap

import (
	"context"

	"github.com/mjood10tn/zimam/agent/internal/cloudflare"
	"github.com/mjood10tn/zimam/agent/internal/fail2ban"
)

// Step: fail2ban's jails. A repair after an upgrade renews them with the
// owner's settings, so a release's changes reach a server whose owner never
// saves the form again. It comes after site-templates, whose vhosts make the
// logs the sites' jail reads. A server without Zimam's jails is done.

func (r *run) fail2banDone(context.Context) (bool, error) {
	ranges, err := cloudflare.InUse(r.Deps.Paths)
	if err != nil {
		return false, nil // the step says why
	}
	ok, err := fail2ban.Current(r.Deps, ranges)
	return ok && err == nil, nil
}

// fail2banApply never fails the run: the earlier jails are back in place and
// running then, and going back to the earlier release would not bring new
// ones. The step's audit entry names them.
func (r *run) fail2banApply(ctx context.Context) error {
	if err := cloudflare.RenewJails(ctx, r.deps()); err != nil {
		r.Deps.Logf("%v", err)
		r.notRendered = append(r.notRendered, "fail2ban's jails")
	}
	return nil
}
