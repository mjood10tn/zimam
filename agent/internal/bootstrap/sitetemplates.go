package bootstrap

import (
	"context"

	"github.com/mjood10tn/zimam/agent/internal/sites"
	"github.com/mjood10tn/zimam/agent/internal/templates"
)

// securityVersion is templates.SecurityVersion; a variable, so a test can
// put a non-security version above it.
var securityVersion = templates.SecurityVersion

// Step: site templates (R07-D12). A repair after an upgrade re-renders every
// site whose template_version is below the newest security version, so a
// release's template fixes reach existing sites; other changes wait for
// v1.1's diff and apply (OQ1).

func (r *run) siteTemplatesDone(context.Context) (bool, error) {
	all, err := sites.All(r.Deps.Paths)
	if err != nil {
		return false, err
	}
	for _, st := range all {
		if st.TemplateVersion < securityVersion {
			return false, nil
		}
	}
	return true, nil
}

// siteTemplatesApply re-renders each site below the security version. A
// site whose new files fail their test keeps its old ones and its version,
// and the next repair tries again: one site can't fail an upgrade. The step's
// audit entry names it.
func (r *run) siteTemplatesApply(ctx context.Context) error {
	all, err := sites.All(r.Deps.Paths)
	if err != nil {
		return err
	}
	for _, st := range all {
		if st.TemplateVersion >= securityVersion {
			continue
		}
		if err := sites.Rerender(ctx, r.deps(), st.Name); err != nil {
			r.Deps.Logf("Re-rendering %s failed, so it keeps its files and template version %d until the next repair: %v", st.Name, st.TemplateVersion, err)
			r.notRendered = append(r.notRendered, string(st.Name))
		}
	}
	return nil
}
