package sites

import (
	"context"
	"os"
	"slices"
	"strings"
	"time"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/fail2ban"
	"github.com/mjood10tn/zimam/agent/internal/paths"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
)

// syncWait bounds one SyncFail2banLogs run, so a fail2ban.config holding
// the reload lock never keeps a job waiting for long.
const syncWait = time.Minute

// SyncFail2banLogs makes the zimam-site-auth jail watch the auth-failures.log
// of the sites with a state file, except the site named (a site being
// destroyed; empty for none). The list is read inside fail2ban.SyncSiteLogs'
// reload lock. A failure is only logged: a site is never refused or rolled
// back for it, and maintenance tries again.
func SyncFail2banLogs(ctx context.Context, d sysexec.Deps, except contract.SiteName) {
	ctx, cancel := context.WithTimeout(ctx, syncWait)
	defer cancel()
	err := fail2ban.SyncSiteLogs(ctx, d, func() ([]contract.SiteName, error) {
		names, err := stateNames(d.Paths)
		if err != nil {
			return nil, err
		}
		return slices.DeleteFunc(names, func(n contract.SiteName) bool { return n == except }), nil
	})
	if err != nil {
		d.Logf("fail2ban's zimam-site-auth jail may not watch the right site logs, so failed sign-ins to a site's password protection may not be banned (maintenance tries again): %v", err)
	}
}

// stateNames lists the sites by the names of their state files, without
// opening any: a corrupt file, or one a destroy removes meanwhile, must not
// stop the jail's sync. A name that isn't a valid site name is skipped.
func stateNames(p paths.Paths) ([]contract.SiteName, error) {
	entries, err := os.ReadDir(p.SitesStateDir())
	if err != nil && !os.IsNotExist(err) {
		return nil, err
	}
	var names []contract.SiteName
	for _, e := range entries {
		base, ok := strings.CutSuffix(e.Name(), ".json")
		name := contract.SiteName(base)
		if ok && e.Type().IsRegular() && name.Validate() == nil {
			names = append(names, name)
		}
	}
	return names, nil
}
