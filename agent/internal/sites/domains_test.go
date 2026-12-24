package sites

import (
	"bytes"
	"context"
	"errors"
	"fmt"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
	"net"
	"os"
	"slices"
	"strings"
	"testing"
	"time"

	"github.com/mjood10tn/zimam/agent/contract"
)

func (e *env) domains(redirect bool, aliases ...contract.Domain) (contract.SiteDomainsResult, error) {
	if aliases == nil {
		aliases = contract.Aliases{}
	}
	return ApplyDomains(context.Background(), e.d, contract.SiteDomainsParams{Name: "shop", Aliases: aliases, Redirect: redirect})
}

// otherSite saves a second site's state, as if it had been provisioned.
func (e *env) otherSite(name contract.SiteName, domain contract.Domain, aliases ...contract.Domain) {
	e.t.Helper()
	st := State{Name: name, Domain: domain, Aliases: aliases, Type: contract.SiteStatic, TemplateVersion: 1, Security: DefaultSecurity()}
	if err := Save(e.p, st); err != nil {
		e.t.Fatal(err)
	}
}

func certbotCall(calls []string) string {
	for _, c := range calls {
		if strings.HasPrefix(c, "/usr/bin/certbot certonly ") {
			return c
		}
	}
	return ""
}

func TestDomainsConflictWithOtherSite(t *testing.T) {
	e := certEnv(t)
	e.otherSite("blog", "blog.example.com", "www.shop.example.com")
	vhost, state := e.read(e.p.NginxSiteAvailable("shop")), e.read(e.p.SiteState("shop"))
	n := len(e.run.Calls())
	err := CheckDomains(e.d, contract.SiteDomainsParams{Name: "shop", Aliases: contract.Aliases{"www.shop.example.com"}})
	wantConflict(t, err, "Site blog already uses www.shop.example.com.")
	// Another site's main domain conflicts too, and so does the job itself.
	wantCode(t, CheckDomains(e.d, contract.SiteDomainsParams{Name: "shop", Aliases: contract.Aliases{"blog.example.com"}}), contract.ErrConflict)
	if _, err := e.domains(true, "www.shop.example.com"); err == nil {
		t.Errorf("ApplyDomains = %v", err)
	}
	if len(e.callsSince(n)) != 0 || !bytes.Equal(e.read(e.p.NginxSiteAvailable("shop")), vhost) || !bytes.Equal(e.read(e.p.SiteState("shop")), state) {
		t.Error("something was written")
	}
}

func TestDomainsConflictWithPanel(t *testing.T) {
	e := certEnv(t)
	wantConflict(t, CheckDomains(e.d, contract.SiteDomainsParams{Name: "shop", Aliases: contract.Aliases{"panel.example.com"}}), "panel.example.com is the panel's own domain.")
}

func TestDomainsChecksSiteAndMainName(t *testing.T) {
	e := certEnv(t)
	wantCode(t, CheckDomains(e.d, contract.SiteDomainsParams{Name: "ghost", Aliases: contract.Aliases{}}), contract.ErrNotFound)
	wantCode(t, CheckDomains(e.d, contract.SiteDomainsParams{Name: "shop", Aliases: contract.Aliases{"shop.example.com"}}), contract.ErrValidationFailed)
	if err := CheckDomains(e.d, contract.SiteDomainsParams{Name: "shop", Aliases: contract.Aliases{"www.shop.example.com"}}); err != nil {
		t.Errorf("a free name: %v", err)
	}
}

func TestDomainsNoHTTPS(t *testing.T) {
	e := certEnv(t)
	n := len(e.run.Calls())
	res, err := e.domains(true, "www.shop.example.com")
	if err != nil {
		t.Fatal(err)
	}
	if res.CertificateExpires != nil || !res.Redirect || len(res.Aliases) != 1 {
		t.Errorf("result = %+v", res)
	}
	if got := e.callsSince(n); !slices.Equal(got, []string{nginxTest, nginxReload}) {
		t.Errorf("ran %q, want nginx -t and a reload only", got)
	}
	st, _ := Load(e.p, "shop")
	if !slices.Equal(st.Aliases, []contract.Domain{"www.shop.example.com"}) || !st.RedirectAliases {
		t.Errorf("state = %+v", st)
	}
	if v := string(e.read(e.p.NginxSiteAvailable("shop"))); !strings.Contains(v, "server_name www.shop.example.com;") || !strings.Contains(v, "return 301 http://shop.example.com$request_uri;") {
		t.Errorf("vhost:\n%s", v)
	}
}

func TestDomainsAddWithHTTPS(t *testing.T) {
	e := certEnv(t)
	if _, err := e.issue(); err != nil {
		t.Fatal(err)
	}
	n := len(e.run.Calls())
	res, err := e.domains(false, "www.shop.example.com", "xx.shop.example.com")
	if err != nil {
		t.Fatal(err)
	}
	got := e.callsSince(n)
	if len(got) != 3 || got[0] != nginxTest || got[1] != nginxReload || !strings.Contains(got[2], "--cert-name zimam-shop -d shop.example.com -d www.shop.example.com -d xx.shop.example.com ") {
		t.Errorf("ran\n%s\nwant the vhost, then certbot with every name", strings.Join(got, "\n"))
	}
	if res.CertificateExpires == nil || !res.CertificateExpires.Equal(certNotAfter) {
		t.Errorf("result = %+v", res)
	}
	v := string(e.read(e.p.NginxSiteAvailable("shop")))
	if !strings.Contains(v, "listen 443 ssl;") || strings.Count(v, "www.shop.example.com") != 2 {
		t.Errorf("vhost:\n%s", v)
	}
	if st, _ := Load(e.p, "shop"); len(st.Aliases) != 2 || st.RedirectAliases {
		t.Errorf("state = %+v", st)
	}
}

func TestDomainsAddCertbotFails(t *testing.T) {
	e := certEnv(t)
	if _, err := e.issue(); err != nil {
		t.Fatal(err)
	}
	vhost, state := e.read(e.p.NginxSiteAvailable("shop")), e.read(e.p.SiteState("shop"))
	e.certbotFails = "Detail: www.shop.example.com: Timeout during connect"
	_, err := e.domains(true, "www.shop.example.com")
	if err == nil || !strings.Contains(err.Error(), "Timeout during connect") {
		t.Fatalf("ApplyDomains = %v, want certbot's lines", err)
	}
	if !bytes.Equal(e.read(e.p.NginxSiteAvailable("shop")), vhost) || !bytes.Equal(e.read(e.p.SiteState("shop")), state) {
		t.Error("the vhost or state differ from before")
	}
}

func TestDomainsRemoveWithHTTPS(t *testing.T) {
	e := certEnv(t)
	if _, err := e.issue(); err != nil {
		t.Fatal(err)
	}
	if _, err := e.domains(true, "a.shop.example.com", "b.shop.example.com"); err != nil {
		t.Fatal(err)
	}
	n := len(e.run.Calls())
	if _, err := e.domains(true, "a.shop.example.com"); err != nil {
		t.Fatal(err)
	}
	got := e.callsSince(n)
	if len(got) != 3 || got[0] != nginxTest || got[1] != nginxReload || !strings.Contains(got[2], "-d shop.example.com -d a.shop.example.com ") || strings.Contains(got[2], "b.shop") {
		t.Errorf("ran\n%s", strings.Join(got, "\n"))
	}
	if st, _ := Load(e.p, "shop"); !slices.Equal(st.Aliases, []contract.Domain{"a.shop.example.com"}) {
		t.Errorf("state = %+v", st)
	}
}

func TestDomainsRemoveCertbotFails(t *testing.T) {
	e := certEnv(t)
	if _, err := e.issue(); err != nil {
		t.Fatal(err)
	}
	if _, err := e.domains(true, "a.shop.example.com", "b.shop.example.com"); err != nil {
		t.Fatal(err)
	}
	e.certbotFails = "rate limited"
	if _, err := e.domains(true, "a.shop.example.com"); err == nil || !strings.Contains(err.Error(), "rate limited") {
		t.Fatalf("ApplyDomains = %v", err)
	}
	if v := string(e.read(e.p.NginxSiteAvailable("shop"))); strings.Contains(v, "b.shop.example.com") {
		t.Errorf("the vhost still has b:\n%s", v)
	}
	if st, _ := Load(e.p, "shop"); len(st.Aliases) != 2 {
		t.Errorf("state = %+v, want the old list", st)
	}
	// Running it again converges.
	e.certbotFails = ""
	if _, err := e.domains(true, "a.shop.example.com"); err != nil {
		t.Fatalf("the re-run: %v", err)
	}
	if st, _ := Load(e.p, "shop"); !slices.Equal(st.Aliases, []contract.Domain{"a.shop.example.com"}) {
		t.Errorf("state = %+v", st)
	}
}

// Sending the list the site already has loads its vhost again, since an
// earlier job may have failed at the reload, and never runs certbot.
func TestDomainsSameListOnlyReloads(t *testing.T) {
	want := []string{nginxTest, nginxReload}
	e := certEnv(t)
	if _, err := e.domains(true, "www.shop.example.com"); err != nil {
		t.Fatal(err)
	}
	n := len(e.run.Calls())
	if _, err := e.domains(true, "www.shop.example.com"); err != nil {
		t.Fatal(err)
	}
	if got := e.callsSince(n); !slices.Equal(got, want) {
		t.Errorf("ran %q, want %q", got, want)
	}
	// The same, with a certificate: no certbot either.
	if _, err := e.issue(); err != nil {
		t.Fatal(err)
	}
	n = len(e.run.Calls())
	res, err := e.domains(true, "www.shop.example.com")
	if err != nil {
		t.Fatal(err)
	}
	if got := e.callsSince(n); !slices.Equal(got, want) {
		t.Errorf("ran %q, want %q", got, want)
	}
	if res.CertificateExpires == nil {
		t.Error("the same list with a certificate lost its expiry")
	}
}

// Only the redirect switch changes: the vhost follows, certbot isn't needed.
func TestDomainsRedirectSwitchSkipsCertbot(t *testing.T) {
	e := certEnv(t)
	if _, err := e.issue(); err != nil {
		t.Fatal(err)
	}
	if _, err := e.domains(true, "www.shop.example.com"); err != nil {
		t.Fatal(err)
	}
	n := len(e.run.Calls())
	if _, err := e.domains(false, "www.shop.example.com"); err != nil {
		t.Fatal(err)
	}
	if got := e.callsSince(n); certbotCall(got) != "" || !slices.Contains(got, nginxReload) {
		t.Errorf("ran %q", got)
	}
}

func TestDomainsClearAll(t *testing.T) {
	e := certEnv(t)
	if _, err := e.domains(true, "www.shop.example.com"); err != nil {
		t.Fatal(err)
	}
	if _, err := e.domains(true); err != nil {
		t.Fatal(err)
	}
	st, _ := Load(e.p, "shop")
	if st.Aliases != nil || st.RedirectAliases {
		t.Errorf("state = %+v", st)
	}
	if b := e.read(e.p.SiteState("shop")); strings.Contains(string(b), "aliases") {
		t.Errorf("state file keeps the keys:\n%s", b)
	}
}

func TestProvisionWithWwwAlias(t *testing.T) {
	e := newEnv(t)
	p := static
	p.Aliases = contract.Aliases{"www.shop.example.com"}
	p.RedirectAliases = true
	if _, err := e.provision(p); err != nil {
		t.Fatal(err)
	}
	st, err := Load(e.p, "shop")
	if err != nil || !slices.Equal(st.Aliases, []contract.Domain{"www.shop.example.com"}) || !st.RedirectAliases {
		t.Errorf("state = %+v, %v", st, err)
	}
	if v := string(e.read(e.p.NginxSiteAvailable("shop"))); !strings.Contains(v, "server_name www.shop.example.com;") {
		t.Errorf("vhost:\n%s", v)
	}
}

func TestProvisionAliasConflicts(t *testing.T) {
	e := newEnv(t)
	e.otherSite("blog", "blog.example.com", "www.shop.example.com")
	p := static
	p.Aliases = contract.Aliases{"www.shop.example.com"}
	wantConflict(t, Check(e.d, p), "Site blog already uses www.shop.example.com.")
	p.Aliases = contract.Aliases{"blog.example.com"}
	wantConflict(t, Check(e.d, p), "Site blog already uses blog.example.com.")
	p.Aliases = contract.Aliases{"panel.example.com"}
	wantConflict(t, Check(e.d, p), "panel.example.com is the panel's own domain.")
	// The new site's main domain against another site's alias.
	p = static
	p.Domain = "www.shop.example.com"
	wantConflict(t, Check(e.d, p), "Site blog already uses www.shop.example.com.")
}

func TestLoadV08StateHasNoAliases(t *testing.T) {
	e := newEnv(t)
	old := `{"name":"shop","domain":"shop.example.com","type":"static","template_version":1,"security":{"force_https":false,"hsts_max_age":0,"hsts_include_subdomains":false,"headers_preset":true,"block_risky_functions":false,"restrict_to_site_folder":false,"ip_allow":[],"ip_deny":[],"password_protection":false}}`
	if err := os.MkdirAll(e.p.SitesStateDir(), 0o700); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(e.p.SiteState("shop"), []byte(old), 0o600); err != nil {
		t.Fatal(err)
	}
	st, err := Load(e.p, "shop")
	if err != nil || st.Aliases != nil || st.RedirectAliases {
		t.Errorf("Load = %+v, %v", st, err)
	}
}

// wantConflict checks err is a conflict with exactly this message.
func wantConflict(t *testing.T, err error, msg string) {
	t.Helper()
	if ae := wantCode(t, err, contract.ErrConflict); ae != nil && ae.Message != msg {
		t.Errorf("message = %q, want %q", ae.Message, msg)
	}
}

// ctxRunner fails every command once ctx has ended, also while the command
// runs, as exec does, and has certbot end ctx while it runs.
type ctxRunner struct {
	sysexec.Runner
	cancel context.CancelFunc
}

func (r ctxRunner) Run(ctx context.Context, c sysexec.Cmd) (sysexec.Result, error) {
	if ctx.Err() != nil {
		return sysexec.Result{}, ctx.Err()
	}
	if c.Path == "/usr/bin/certbot" && r.cancel != nil {
		r.Runner.Run(ctx, c) // recorded like any call
		r.cancel()
		return sysexec.Result{}, ctx.Err()
	}
	res, err := r.Runner.Run(ctx, c)
	if ctx.Err() != nil {
		return sysexec.Result{}, ctx.Err()
	}
	return res, err
}

// When the job's time ends during certbot, the old vhost still goes back.
func TestDomainsAddRollbackWhenJobEnds(t *testing.T) {
	e := certEnv(t)
	if _, err := e.issue(); err != nil {
		t.Fatal(err)
	}
	vhost, state := e.read(e.p.NginxSiteAvailable("shop")), e.read(e.p.SiteState("shop"))
	ctx, cancel := context.WithCancel(context.Background())
	e.d.Run = ctxRunner{Runner: e.d.Run, cancel: cancel}
	_, err := ApplyDomains(ctx, e.d, contract.SiteDomainsParams{Name: "shop", Aliases: contract.Aliases{"www.shop.example.com"}, Redirect: true})
	if err == nil {
		t.Fatal("ApplyDomains passed")
	}
	if !bytes.Equal(e.read(e.p.NginxSiteAvailable("shop")), vhost) || !bytes.Equal(e.read(e.p.SiteState("shop")), state) {
		t.Error("the vhost or state differ from before")
	}
}

// An addition that fails after its vhost is on disk, at a failed or
// cancelled reload or at the state file, puts the old vhost back: the state
// file doesn't hold the new name, so another site may take it.
func TestDomainsAddPutsTheVhostBack(t *testing.T) {
	const www = "www.shop.example.com"
	failures := map[string]func(e *env, cancel func()){
		"the reload fails":        func(e *env, _ func()) { e.failOnce[nginxReload] = "Job for nginx.service failed" },
		"cancelled at the reload": func(e *env, cancel func()) { e.onRun[nginxReload] = cancel },
		"the state file isn't written": func(e *env, _ func()) {
			e.onRun[nginxReload] = func() {
				if err := os.Rename(e.p.SitesStateDir(), e.p.SitesStateDir()+"-aside"); err != nil {
					t.Fatal(err)
				}
				writeFile(t, e.p.SitesStateDir(), "in the way")
			}
		},
	}
	for _, https := range []bool{false, true} {
		for name, fail := range failures {
			t.Run(fmt.Sprintf("%s, https %v", name, https), func(t *testing.T) {
				e := certEnv(t)
				if https {
					if _, err := e.issue(); err != nil {
						t.Fatal(err)
					}
				}
				vhost, state := e.read(e.p.NginxSiteAvailable("shop")), e.read(e.p.SiteState("shop"))
				ctx, cancel := context.WithCancel(context.Background())
				defer cancel()
				fail(e, cancel)
				run := e.d.Run
				e.d.Run = ctxRunner{Runner: run}
				if _, err := ApplyDomains(ctx, e.d, contract.SiteDomainsParams{Name: "shop", Aliases: contract.Aliases{www}, Redirect: true}); err == nil {
					t.Fatal("ApplyDomains passed")
				}
				if aside := e.p.SitesStateDir() + "-aside"; exists(aside) {
					if err := errors.Join(os.Remove(e.p.SitesStateDir()), os.Rename(aside, e.p.SitesStateDir())); err != nil {
						t.Fatal(err)
					}
				}
				if got := e.read(e.p.NginxSiteAvailable("shop")); !bytes.Equal(got, vhost) {
					t.Errorf("the vhost kept the new name:\n%s", got)
				}
				if !bytes.Equal(e.read(e.p.SiteState("shop")), state) {
					t.Error("the state file changed")
				}
				if got := e.calls(); got[len(got)-1] != nginxReload {
					t.Errorf("Nginx wasn't reloaded last: ran %q", got)
				}
			})
		}
	}
}

type failingNames struct{ bad string }

func (r failingNames) LookupIPAddr(ctx context.Context, host string) ([]net.IPAddr, error) {
	if host == r.bad {
		return nil, &net.DNSError{Err: "no such host", Name: host, IsNotFound: true}
	}
	return oneAddress{}.LookupIPAddr(ctx, host)
}

// Every name on the new list resolves before anything changes.
func TestDomainsRemoveChecksDNSFirst(t *testing.T) {
	e := certEnv(t)
	if _, err := e.issue(); err != nil {
		t.Fatal(err)
	}
	if _, err := e.domains(true, "a.shop.example.com", "b.shop.example.com"); err != nil {
		t.Fatal(err)
	}
	vhost, state := e.read(e.p.NginxSiteAvailable("shop")), e.read(e.p.SiteState("shop"))
	e.d.DNS = failingNames{bad: "a.shop.example.com"}
	n := len(e.run.Calls())
	_, err := e.domains(true, "a.shop.example.com")
	if err == nil || !strings.Contains(err.Error(), "a.shop.example.com has no DNS record") {
		t.Fatalf("ApplyDomains = %v", err)
	}
	if len(e.callsSince(n)) != 0 || !bytes.Equal(e.read(e.p.NginxSiteAvailable("shop")), vhost) || !bytes.Equal(e.read(e.p.SiteState("shop")), state) {
		t.Error("something changed or ran")
	}
}

// A run killed after certbot and before the state file leaves the vhost
// ahead of the state; asking for the state's list again puts it right.
func TestDomainsSameListHealsDriftedVhost(t *testing.T) {
	e := certEnv(t)
	if _, err := e.issue(); err != nil {
		t.Fatal(err)
	}
	if _, err := e.domains(true, "a.shop.example.com"); err != nil {
		t.Fatal(err)
	}
	want := e.read(e.p.NginxSiteAvailable("shop"))
	st, _ := Load(e.p, "shop")
	drift := st
	drift.Aliases = []contract.Domain{"a.shop.example.com", "b.shop.example.com"}
	_, vhost, _, _ := siteFiles(e.d, drift)
	if err := os.WriteFile(e.p.NginxSiteAvailable("shop"), vhost, 0o644); err != nil {
		t.Fatal(err)
	}
	n := len(e.run.Calls())
	if _, err := e.domains(true, "a.shop.example.com"); err != nil {
		t.Fatal(err)
	}
	got := e.callsSince(n)
	if !bytes.Equal(e.read(e.p.NginxSiteAvailable("shop")), want) || !strings.Contains(certbotCall(got), "-d shop.example.com -d a.shop.example.com ") {
		t.Errorf("vhost not healed or certbot missing; ran %q", got)
	}
}

// Drift that leaves the certificate right costs no certbot run.
func TestDomainsDriftWithMatchingCertSkipsCertbot(t *testing.T) {
	e := certEnv(t)
	if _, err := e.issue(); err != nil {
		t.Fatal(err)
	}
	if _, err := e.domains(true, "a.shop.example.com"); err != nil {
		t.Fatal(err)
	}
	writeCertNames(t, e.p.LetsEncryptCert("zimam-shop"), "shop.example.com", "a.shop.example.com")
	want := e.read(e.p.NginxSiteAvailable("shop"))
	if err := os.WriteFile(e.p.NginxSiteAvailable("shop"), append(slices.Clone(want), "# hand edit\n"...), 0o644); err != nil {
		t.Fatal(err)
	}
	n := len(e.run.Calls())
	if _, err := e.domains(true, "a.shop.example.com"); err != nil {
		t.Fatal(err)
	}
	if got := e.callsSince(n); certbotCall(got) != "" || !bytes.Equal(e.read(e.p.NginxSiteAvailable("shop")), want) {
		t.Errorf("ran %q, or the vhost wasn't restored", got)
	}
}

type brokenResolver struct{}

func (brokenResolver) LookupIPAddr(context.Context, string) ([]net.IPAddr, error) {
	return nil, errors.New("server misbehaving")
}

// A lookup that fails for another reason than "no such host" stops the job
// before anything changes.
func TestDomainsLookupErrorChangesNothing(t *testing.T) {
	e := certEnv(t)
	if _, err := e.issue(); err != nil {
		t.Fatal(err)
	}
	vhost, state := e.read(e.p.NginxSiteAvailable("shop")), e.read(e.p.SiteState("shop"))
	e.d.DNS = brokenResolver{}
	n := len(e.run.Calls())
	_, err := e.domains(true, "a.shop.example.com")
	if err == nil || err.Error() != "couldn't look up shop.example.com: server misbehaving" {
		t.Fatalf("ApplyDomains = %v", err)
	}
	if len(e.callsSince(n)) != 0 || !bytes.Equal(e.read(e.p.NginxSiteAvailable("shop")), vhost) || !bytes.Equal(e.read(e.p.SiteState("shop")), state) {
		t.Error("something changed or ran")
	}
}

// stuckRunner holds the first command that starts with at until that
// command's context ends, and keeps the context's deadline. A command whose
// context outlasts the test's patience passes.
type stuckRunner struct {
	sysexec.Runner
	at       string
	stuck    bool
	deadline time.Time
}

func (r *stuckRunner) Run(ctx context.Context, c sysexec.Cmd) (sysexec.Result, error) {
	if ctx.Err() != nil {
		return sysexec.Result{}, ctx.Err()
	}
	res, err := r.Runner.Run(ctx, c)
	if !r.stuck && strings.HasPrefix(c.Path+" "+strings.Join(c.Args, " "), r.at) {
		r.stuck = true
		r.deadline, _ = ctx.Deadline()
		select {
		case <-ctx.Done():
			return sysexec.Result{}, ctx.Err()
		case <-time.After(800 * time.Millisecond):
		}
	}
	return res, err
}

// runsOutAt gives a job whose time for steps ends while the command at runs,
// and returns a check that it did: the steps end cleanupTimeout before the
// job, so the undo is over before the job ends, and the log says why.
func (e *env) runsOutAt(at string) (context.Context, func(error)) {
	r := &stuckRunner{Runner: e.d.Run, at: at}
	e.d.Run = r
	var logs strings.Builder
	e.d.Logf = func(format string, args ...any) { fmt.Fprintf(&logs, format+"\n", args...) }
	ctx, cancel := context.WithTimeout(context.Background(), cleanupTimeout+300*time.Millisecond)
	e.t.Cleanup(cancel)
	return ctx, func(err error) {
		e.t.Helper()
		if !errors.Is(err, context.DeadlineExceeded) {
			e.t.Errorf("err = %v, want the deadline", err)
		}
		job, _ := ctx.Deadline()
		if got := job.Sub(r.deadline); got != cleanupTimeout {
			e.t.Errorf("the step ran until %v before the job's end, want %v", got, cleanupTimeout)
		}
		if ctx.Err() != nil {
			e.t.Error("the undo wasn't over before the job's time")
		}
		if !strings.Contains(logs.String(), "Ran out of time") {
			e.t.Errorf("the log doesn't say the job ran out of time:\n%s", &logs)
		}
	}
}

// An addition whose job runs out of time during certbot puts the old vhost
// back within the job's time.
func TestDomainsAddRunsOutOfTime(t *testing.T) {
	e := certEnv(t)
	if _, err := e.issue(); err != nil {
		t.Fatal(err)
	}
	vhost, state := e.read(e.p.NginxSiteAvailable("shop")), e.read(e.p.SiteState("shop"))
	ctx, check := e.runsOutAt("/usr/bin/certbot ")
	_, err := ApplyDomains(ctx, e.d, contract.SiteDomainsParams{Name: "shop", Aliases: contract.Aliases{"www.shop.example.com"}})
	check(err)
	if !bytes.Equal(e.read(e.p.NginxSiteAvailable("shop")), vhost) || !bytes.Equal(e.read(e.p.SiteState("shop")), state) {
		t.Error("the old vhost or state file isn't back")
	}
	if got := e.calls(); got[len(got)-1] != nginxReload {
		t.Errorf("Nginx wasn't reloaded last: ran %q", got)
	}
}
