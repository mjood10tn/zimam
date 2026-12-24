package bootstrap

import (
	"bytes"
	"context"
	"errors"
	"os"
	"slices"
	"time"

	"github.com/mjood10tn/zimam/agent/internal/paths"
	"github.com/mjood10tn/zimam/agent/internal/sites"
	"github.com/mjood10tn/zimam/agent/internal/templates"
)

// securityVersion is templates.SecurityVersion; a variable, so a test can
// put a non-security version above it.
var securityVersion = templates.SecurityVersion

// siteLockWait is how long a site's re-render waits for the site's running
// job. Most jobs end within it; a deploy may take half an hour, longer than an
// upgrade has. A variable, so tests can shorten it.
var siteLockWait = 10 * time.Second

// Step: site templates (R07-D12). A repair after an upgrade re-renders every
// outdated site, so a release's template fixes reach existing sites; other
// changes wait for v1.1's diff and apply (OQ1).

// outdated reports whether a site's files are from before the newest security
// version. template_version alone can't tell: a release that a rollback brought
// back writes vhosts of its own and leaves that number as it was. So a vhost
// that doesn't name the log fail2ban reads is outdated too. The path is the
// server's own, as the template has it.
func (r *run) outdated(st sites.State) bool {
	if st.TemplateVersion < securityVersion {
		return true
	}
	vhost, err := os.ReadFile(r.Deps.Paths.NginxSiteAvailable(st.Name))
	return err == nil && !bytes.Contains(vhost, []byte(paths.Paths{}.SiteAuthFailuresLog(st.Name)))
}

func (r *run) siteTemplatesDone(context.Context) (bool, error) {
	all, err := sites.All(r.Deps.Paths)
	if err != nil {
		return false, err
	}
	return !slices.ContainsFunc(all, r.outdated), nil
}

// siteTemplatesApply re-renders each outdated site. A site with a job running
// is left for last, and tried once more when the others are done. A site whose
// job still runs then, or whose new files fail their test, keeps its old files
// and its version, and the next repair tries again: one site can't fail an
// upgrade. The step's audit entry names it.
func (r *run) siteTemplatesApply(ctx context.Context) error {
	all, err := sites.All(r.Deps.Paths)
	if err != nil {
		return err
	}
	todo := slices.DeleteFunc(all, func(st sites.State) bool { return !r.outdated(st) })
	for _, last := range []bool{false, true} {
		var busy []sites.State
		for _, st := range todo {
			err := sites.Rerender(ctx, r.deps(), st.Name, siteLockWait)
			switch {
			case errors.Is(err, sites.ErrBusy) && !last:
				r.Deps.Logf("%s has a job running, so its files wait until the other sites are done", st.Name)
				busy = append(busy, st)
			case err != nil:
				r.Deps.Logf("Re-rendering %s failed, so it keeps its files and template version %d until the next repair: %v", st.Name, st.TemplateVersion, err)
				r.notRendered = append(r.notRendered, string(st.Name))
			}
		}
		todo = busy
	}
	return nil
}
