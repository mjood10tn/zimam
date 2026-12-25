package maintenance

import (
	"context"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"time"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
)

// perFileBudget is how long logrotate may take over one rules file. A real
// 200 MB log compresses in seconds; a tenant's huge sparse log must not hold
// up the other sites.
var perFileBudget = 3 * time.Minute

// maxRotationState is the largest state file a run starts with. logrotate
// keeps the name of every log it saw for a year, also of deleted ones, so
// whoever makes logs under ever new names makes the file grow. 4 MiB is about
// 15,000 of the longest names. Without its state a log rotates one day later.
const maxRotationState = 4 << 20

// rotationStep is the context of the whole rotation step: the run's, ending
// limits.rotationReserve early, so the steps after it still have time.
func rotationStep(ctx context.Context) (context.Context, context.CancelFunc) {
	if dl, ok := ctx.Deadline(); ok {
		return context.WithDeadline(ctx, dl.Add(-limits.rotationReserve))
	}
	return context.WithCancel(ctx)
}

// rotateEach runs logrotate once per rules file, with Zimam's state files,
// never Ubuntu's (§11.3): zimam-own.conf first, then each site-<name>.conf
// in name order. Each file's rules stand alone, so one run needs nothing
// from the others, and each site has its own state file: a site's user
// chooses the names in it. A run that passes perFile is killed with its children,
// logged and returned in timedOut, and the next file still runs. A file
// whose run fails otherwise doesn't stop the rest; ctx ending does. err
// reports a failure of zimam-own.conf and a cancelled ctx. A site's failure,
// or the sites using up the step's time, is only logged: a site's user can
// make logrotate fail or run long on its own logs, and an upgrade is undone
// when this run fails.
func rotateEach(ctx context.Context, d sysexec.Deps, perFile time.Duration) (timedOut []string, err error) {
	sites, err := filepath.Glob(filepath.Join(d.Paths.LogrotateDir(), "site-*.conf"))
	if err != nil {
		return nil, fmt.Errorf("listing the sites' rotation rules: %w", err)
	}
	slices.Sort(sites)
	own := d.Paths.OwnLogrotateConf()
	var errs []error
	failed := func(file string, err error) {
		if file == own || errors.Is(err, context.Canceled) {
			errs = append(errs, fmt.Errorf("rotating logs over %s: %w", file, err))
			return
		}
		d.Logf("Rotating logs over %s: %v", file, err)
	}
	for _, file := range append([]string{own}, sites...) {
		if err := ctx.Err(); err != nil {
			failed(file, err)
			break
		}
		state := d.Paths.LogrotateState()
		if file != own {
			name := strings.TrimSuffix(strings.TrimPrefix(filepath.Base(file), "site-"), ".conf")
			state = d.Paths.SiteLogrotateState(contract.SiteName(name))
		}
		if fi, err := os.Lstat(state); err == nil && fi.Size() > maxRotationState {
			d.Logf("%s is over %d MiB; it starts again empty", state, maxRotationState>>20)
			if err := os.Remove(state); err != nil {
				failed(file, err)
				continue
			}
		}
		fctx, cancel := context.WithTimeout(ctx, perFile)
		_, err := d.Run.Run(fctx, sysexec.Cmd{
			Path:      logrotate,
			Args:      []string{"--state", state, file},
			KillGroup: true,
		})
		cancel()
		switch {
		case err == nil:
		case ctx.Err() == nil && errors.Is(err, context.DeadlineExceeded):
			d.Logf("Rotating %s took longer than %s; the next file continues", file, perFile)
			timedOut = append(timedOut, file)
		default:
			failed(file, err)
		}
	}
	return timedOut, errors.Join(errs...)
}
