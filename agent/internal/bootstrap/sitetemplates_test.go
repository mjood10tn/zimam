package bootstrap

import (
	"context"
	"os"
	"slices"
	"strconv"
	"strings"
	"sync"
	"testing"
	"time"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/sites"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
	"github.com/mjood10tn/zimam/agent/internal/templates"
)

// installedWithSites is an installed server with a static site per name, at
// template version v, whose vhost holds "old".
func installedWithSites(t *testing.T, v int, names ...contract.SiteName) *world {
	t.Helper()
	w := newWorld(t)
	w.mustRun(opts())
	mustWrite(t, w.p.EtcGroup(), "root:x:0:\nwww-data:x:"+strconv.Itoa(os.Getgid())+":\n")
	for _, n := range names {
		st := sites.State{Name: n, Domain: contract.Domain(string(n) + ".example.com"), Type: contract.SiteStatic, TemplateVersion: v, Security: sites.DefaultSecurity()}
		if err := sites.Save(w.p, st); err != nil {
			t.Fatal(err)
		}
		mustWrite(t, w.p.NginxSiteAvailable(n), "old")
	}
	return w
}

func templateVersion(t *testing.T, w *world, name contract.SiteName) int {
	t.Helper()
	st, err := sites.Load(w.p, name)
	if err != nil {
		t.Fatal(err)
	}
	return st.TemplateVersion
}

// R07-D12: a repair re-renders every site below the newest security
// template version, so an upgrade's template fixes reach existing sites.
func TestRepairRerendersSitesBelowSecurityVersion(t *testing.T) {
	w := installedWithSites(t, 1, "shop")
	entries := len(w.auditEntries())
	if _, err := w.b.Run(context.Background(), Options{Repair: true}); err != nil {
		t.Fatal(err)
	}
	if got := w.auditedSteps(entries); !slices.Equal(got, []string{"site-templates"}) {
		t.Fatalf("the repair applied %q, want site-templates", got)
	}
	if v := templateVersion(t, w, "shop"); v != templates.Version {
		t.Errorf("template_version = %d, want %d", v, templates.Version)
	}
	if vhost := mustRead(t, w.p.NginxSiteAvailable("shop")); vhost == "old" {
		t.Error("the vhost wasn't re-rendered")
	}
	if fi, err := os.Stat(w.p.SiteSecurityConf("shop")); err != nil || fi.Mode().Perm() != 0o640 {
		t.Errorf("security.conf: %v, %v; want it written 0640", fi, err)
	}
	if _, err := os.Stat(w.p.SiteLogrotateConf("shop")); err != nil {
		t.Errorf("the site's log rules weren't written: %v", err)
	}
	// Converged: the next repair has nothing to do.
	entries = len(w.auditEntries())
	if _, err := w.b.Run(context.Background(), Options{Repair: true}); err != nil {
		t.Fatal(err)
	}
	if got := w.auditedSteps(entries); len(got) != 0 {
		t.Errorf("a second repair applied %q", got)
	}
}

// A vhost that doesn't name the log fail2ban reads is re-rendered whatever
// the state file says: a release that a rollback brought back writes vhosts of
// its own and leaves template_version as it was.
func TestRepairRerendersAVhostWithoutTheFailuresLog(t *testing.T) {
	w := installedWithSites(t, templates.Version, "shop")
	entries := len(w.auditEntries())
	if _, err := w.b.Run(context.Background(), Options{Repair: true}); err != nil {
		t.Fatal(err)
	}
	if got := w.auditedSteps(entries); !slices.Equal(got, []string{"site-templates"}) {
		t.Errorf("the repair applied %q, want site-templates", got)
	}
	if vhost := mustRead(t, w.p.NginxSiteAvailable("shop")); !strings.Contains(vhost, "/var/log/zimam/sites/shop/auth-failures.log") {
		t.Errorf("the vhost still doesn't name the log:\n%s", vhost)
	}
}

// A template change that isn't security's waits for v1.1's diff and apply
// (OQ1): a site at or above the security version keeps its files, edited by
// hand or not, when its vhost names the log fail2ban reads.
func TestRepairLeavesNonSecurityChanges(t *testing.T) {
	defer func(v int) { securityVersion = v }(securityVersion)
	securityVersion = 2
	w := installedWithSites(t, 3, "shop")
	const edited = "access_log /var/log/zimam/sites/shop/auth-failures.log zimam_auth_failure if=$zimam_auth_failure; # edited"
	mustWrite(t, w.p.NginxSiteAvailable("shop"), edited)
	if _, err := w.b.Run(context.Background(), Options{Repair: true}); err != nil {
		t.Fatal(err)
	}
	if v := templateVersion(t, w, "shop"); v != 3 {
		t.Errorf("template_version = %d, want 3 kept", v)
	}
	if vhost := mustRead(t, w.p.NginxSiteAvailable("shop")); vhost != edited {
		t.Errorf("the vhost was re-rendered for a change that isn't security's:\n%s", vhost)
	}
}

// A site whose new files fail nginx -t gets its old files back and keeps
// its version, for the next repair to try; the other sites and the repair
// go on, so one site can't fail an upgrade.
func TestRerenderFailureRestoresSite(t *testing.T) {
	w := installedWithSites(t, 1, "blog", "shop")
	failed := false
	w.sys.fail = func(c sysexec.Cmd) error {
		if c.Path == "/usr/sbin/nginx" && !failed {
			failed = true // blog's test, the first
			return &sysexec.ExitError{Path: c.Path, Code: 1, Stderr: []byte("emerg")}
		}
		return nil
	}
	if _, err := w.b.Run(context.Background(), Options{Repair: true}); err != nil {
		t.Fatalf("one site's failure failed the repair: %v", err)
	}
	if vhost := mustRead(t, w.p.NginxSiteAvailable("blog")); vhost != "old" || templateVersion(t, w, "blog") != 1 {
		t.Errorf("blog: vhost %q at version %d; want its old vhost back at 1", vhost, templateVersion(t, w, "blog"))
	}
	if templateVersion(t, w, "shop") != templates.Version {
		t.Error("shop wasn't re-rendered after blog failed")
	}
}

// A site with a job running, a long deploy above all, doesn't hold up a
// repair: the other sites go first, and it gets its turn at the end if its job
// has finished by then. If not, it is named, for the next repair.
func TestRepairSkipsABusySite(t *testing.T) {
	defer func(d time.Duration) { siteLockWait = d }(siteLockWait)
	siteLockWait = 10 * time.Millisecond
	for name, finishes := range map[string]bool{"its job goes on": false, "its job finishes meanwhile": true} {
		t.Run(name, func(t *testing.T) {
			w := installedWithSites(t, 1, "blog", "shop")
			unlock, err := sysexec.Lock(context.Background(), w.p.SubjectLock("site_blog"))
			if err != nil {
				t.Fatal(err)
			}
			release := sync.OnceFunc(unlock)
			defer release()
			if finishes {
				w.sys.fail = func(c sysexec.Cmd) error {
					if c.Path == "/usr/sbin/nginx" { // shop's test
						release()
					}
					return nil
				}
			}
			entries := len(w.auditEntries())
			ctx, cancel := context.WithTimeout(context.Background(), 10*time.Second)
			defer cancel()
			if _, err := w.b.Run(ctx, Options{Repair: true}); err != nil {
				t.Fatalf("a busy site failed the repair: %v", err)
			}
			if ctx.Err() != nil {
				t.Fatal("the repair waited for blog's job")
			}
			wantVersion, wantAudit := 1, "site-templates error:internal: not re-rendered: blog"
			if finishes {
				wantVersion, wantAudit = templates.Version, "site-templates"
			}
			if v := templateVersion(t, w, "blog"); v != wantVersion {
				t.Errorf("blog's template_version = %d, want %d", v, wantVersion)
			}
			if v := templateVersion(t, w, "shop"); v != templates.Version {
				t.Errorf("shop's template_version = %d, want %d", v, templates.Version)
			}
			if got := w.auditedSteps(entries); !slices.Equal(got, []string{wantAudit}) {
				t.Errorf("audited %q, want %q", got, wantAudit)
			}
		})
	}
}

// The audit log says which site a repair left on its old files.
func TestFailedRerenderIsAudited(t *testing.T) {
	w := installedWithSites(t, 1, "blog", "shop")
	failed := false
	w.sys.fail = func(c sysexec.Cmd) error {
		if c.Path == "/usr/sbin/nginx" && !failed {
			failed = true // blog's test, the first
			return &sysexec.ExitError{Path: c.Path, Code: 1, Stderr: []byte("emerg")}
		}
		return nil
	}
	entries := len(w.auditEntries())
	if _, err := w.b.Run(context.Background(), Options{Repair: true}); err != nil {
		t.Fatalf("one site's failure failed the repair: %v", err)
	}
	if v := templateVersion(t, w, "shop"); v != templates.Version {
		t.Errorf("shop's template_version = %d, want %d", v, templates.Version)
	}
	if got, want := w.auditedSteps(entries), []string{"site-templates error:internal: not re-rendered: blog"}; !slices.Equal(got, want) {
		t.Errorf("audited %q, want %q", got, want)
	}
}
