package commands

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io/fs"
	"os"
	"path/filepath"
	"strings"
	"sync/atomic"
	"testing"
	"time"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/helper"
	"github.com/mjood10tn/zimam/agent/internal/paths"
	"github.com/mjood10tn/zimam/agent/internal/siteprocs"
	"github.com/mjood10tn/zimam/agent/internal/sites"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
	"github.com/mjood10tn/zimam/agent/internal/templates"
)

// listScripts serves script files by account and path, as the helper does.
type listScripts map[string][]byte

func (h listScripts) Read(_ context.Context, a helper.Account, name string, _, _ int64) (helper.ReadResult, error) {
	b, ok := h[a.Name+":"+name]
	if !ok {
		return helper.ReadResult{}, fs.ErrNotExist
	}
	return helper.ReadResult{Data: b, Size: int64(len(b))}, nil
}

func (h listScripts) put(t *testing.T, site, name, tmpl string, data any) {
	t.Helper()
	out, err := templates.Render(tmpl, data)
	if err != nil {
		t.Fatal(err)
	}
	h["s_"+site+":"+name] = out
}

func listLookup(name string) (helper.Account, error) { return helper.Account{Name: name}, nil }

func listTestDeps(t *testing.T) sysexec.Deps {
	t.Helper()
	return sysexec.Deps{Paths: paths.Paths{Root: t.TempDir()}, Logf: t.Logf}
}

func saveListSite(t *testing.T, d sysexec.Deps, st sites.State) {
	t.Helper()
	if err := sites.Save(d.Paths, st); err != nil {
		t.Fatal(err)
	}
}

func TestSiteListReturnsEveryState(t *testing.T) {
	d := listTestDeps(t)
	age := 31536000
	saveListSite(t, d, sites.State{
		Name: "shop", Domain: "shop.example.com", Aliases: []contract.Domain{"a.example.com", "b.example.com"}, RedirectAliases: true,
		Type: contract.SiteLaravel, PHPVersion: "8.4", TemplateVersion: 3,
		Security: sites.Security{ForceHTTPS: true, HSTSMaxAge: age, HSTSIncludeSubdomains: true, HeadersPreset: true, PasswordProtection: true,
			IPAllow: contract.IPList{"10.0.0.1"}, IPDeny: contract.IPList{}},
		Repository: "acme/shop", Branch: "main", Github: &contract.GithubRepository{AccountID: 11, RepositoryID: 22},
		Databases: []contract.DatabaseName{"s_shop_db"}, DBUser: true, CacheUserHash: strings.Repeat("a", 64),
		Workers: []sites.WorkerState{
			{ID: "q", Kind: contract.WorkerLaravelQueue, Processes: 2},
			{ID: "ws", Kind: contract.WorkerCustom, Processes: 1},
		},
		Cron: &sites.CronState{Scheduler: true, Jobs: []sites.CronJobState{
			{ID: "on", Schedule: "0 * * * *", Enabled: true},
			{ID: "off", Schedule: "5 * * * *", Enabled: false},
		}},
	})
	saveListSite(t, d, sites.State{Name: "blog", Domain: "blog.example.com", Type: contract.SiteStatic, TemplateVersion: 3, Security: sites.DefaultSecurity()})
	cert := d.Paths.LetsEncryptCert("zimam-shop")
	if err := os.MkdirAll(filepath.Dir(cert), 0o755); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(cert, nil, 0o644); err != nil {
		t.Fatal(err)
	}
	h := listScripts{}
	h.put(t, "shop", ".zimam/workers/ws.sh", "site/worker.sh", templates.WorkerScript{Command: "node server.js --port 3000"})
	h.put(t, "shop", ".zimam/cron/on.sh", "site/cron.sh", templates.CronScript{ID: "on", Command: "php artisan inspire"})

	res, err := listSites(context.Background(), d, h, listLookup)
	if err != nil {
		t.Fatal(err)
	}
	if len(res.Sites) != 2 || res.Sites[0].Name != "blog" || res.Sites[1].Name != "shop" {
		t.Fatalf("sites = %+v, want blog then shop", res.Sites)
	}
	blog := res.Sites[0]
	if blog.HTTPS || blog.Aliases == nil || blog.Databases == nil || blog.Workers == nil || blog.Cron != nil || !blog.Security.HeadersPreset {
		t.Errorf("blog = %+v", blog)
	}
	shop := res.Sites[1]
	if !shop.HTTPS || !shop.RedirectAliases || len(shop.Aliases) != 2 || shop.PHPVersion != "8.4" || !shop.DBUser || shop.Branch != "main" {
		t.Errorf("shop = %+v", shop)
	}
	if shop.Github == nil || *shop.Github != (contract.GithubRepository{AccountID: 11, RepositoryID: 22}) || blog.Github != nil {
		t.Errorf("github = %+v and %+v", shop.Github, blog.Github)
	}
	if s := shop.Security; !s.ForceHTTPS || s.HSTS.MaxAge == nil || *s.HSTS.MaxAge != 31536000 || !s.HSTS.IncludeSubdomains || !s.PasswordProtection || len(s.IPAllow) != 1 {
		t.Errorf("security = %+v", s)
	}
	if blog.Security.HSTS.MaxAge != nil {
		t.Errorf("hsts of a site without it = %v, want null", blog.Security.HSTS.MaxAge)
	}
	if len(shop.Workers) != 2 || shop.Workers[0].Command != "" || shop.Workers[1].Command != "node server.js --port 3000" {
		t.Errorf("workers = %+v", shop.Workers)
	}
	if c := shop.Cron; c == nil || !c.Scheduler || len(c.Jobs) != 2 || c.Jobs[0].Command != "php artisan inspire" || c.Jobs[1].Command != "" {
		t.Errorf("cron = %+v", c)
	}
}

func TestSiteListSkipsUnfinishedProvision(t *testing.T) {
	d := listTestDeps(t)
	saveListSite(t, d, sites.State{Name: "blog", Domain: "blog.example.com", Type: contract.SiteStatic, TemplateVersion: 3, Security: sites.DefaultSecurity()})
	// A provision that stopped before its state file leaves a home and a
	// vhost, and no state.
	if err := os.MkdirAll(filepath.Join(d.Paths.Root, "home", "s_half"), 0o755); err != nil {
		t.Fatal(err)
	}
	res, err := listSites(context.Background(), d, listScripts{}, listLookup)
	if err != nil || len(res.Sites) != 1 || res.Sites[0].Name != "blog" {
		t.Errorf("sites = %+v, %v; want only blog", res.Sites, err)
	}
	empty, err := listSites(context.Background(), listTestDeps(t), listScripts{}, listLookup)
	if err != nil || empty.Sites == nil || len(empty.Sites) != 0 {
		t.Errorf("no sites = %+v, %v; want an empty list", empty, err)
	}
}

func TestSiteListHasNoSecrets(t *testing.T) {
	d := listTestDeps(t)
	saveListSite(t, d, sites.State{
		Name: "shop", Domain: "shop.example.com", Type: contract.SiteLaravel, PHPVersion: "8.4", TemplateVersion: 3,
		Security:   sites.Security{PasswordProtection: true, IPAllow: contract.IPList{}, IPDeny: contract.IPList{}},
		Repository: "acme/shop", Branch: "main", DeployKeyFingerprint: "SHA256:" + strings.Repeat("A", 43),
		CacheUserHash: strings.Repeat("c", 64),
	})
	res, err := listSites(context.Background(), d, listScripts{}, listLookup)
	if err != nil {
		t.Fatal(err)
	}
	out, err := json.Marshal(res)
	if err != nil {
		t.Fatal(err)
	}
	for _, bad := range []string{"password_hash", "deploy_key", "cache_user_hash", strings.Repeat("c", 64), strings.Repeat("A", 43), "\"env\""} {
		if strings.Contains(string(out), bad) {
			t.Errorf("site.list's JSON contains %q: %s", bad, out)
		}
	}
	if !strings.Contains(string(out), `"password_protection":true`) {
		t.Errorf("password_protection missing: %s", out)
	}
}

func TestSiteListKeepsAWorkerWhoseScriptIsGone(t *testing.T) {
	d := listTestDeps(t)
	saveListSite(t, d, sites.State{
		Name: "shop", Domain: "shop.example.com", Type: contract.SiteLaravel, PHPVersion: "8.4", TemplateVersion: 3, Security: sites.DefaultSecurity(),
		Workers: []sites.WorkerState{{ID: "ws", Kind: contract.WorkerCustom, Processes: 1}},
	})
	res, err := listSites(context.Background(), d, listScripts{}, listLookup)
	if err != nil || len(res.Sites) != 1 || len(res.Sites[0].Workers) != 1 {
		t.Fatalf("res = %+v, %v; want the worker listed", res, err)
	}
	if w := res.Sites[0].Workers[0]; w.ID != "ws" || w.Command != "" {
		t.Errorf("worker = %+v, want id ws and an empty command", w)
	}
}

// brokenScripts fails or stalls every read; a stalled read waits for its
// context, as a helper the site user stopped does. reads counts the reads.
type brokenScripts struct {
	listScripts
	fail  error
	stall bool
	reads *atomic.Int32
}

func (h brokenScripts) Read(ctx context.Context, a helper.Account, name string, off, limit int64) (helper.ReadResult, error) {
	if h.reads != nil {
		h.reads.Add(1)
	}
	if h.stall {
		<-ctx.Done()
		return helper.ReadResult{}, ctx.Err()
	}
	if h.fail != nil {
		return helper.ReadResult{}, h.fail
	}
	return h.listScripts.Read(ctx, a, name, off, limit)
}

// setReadBudgets sets the script read budgets for one test.
func setReadBudgets(t *testing.T, site, list time.Duration) {
	oldSite, oldList := siteReadBudget, listReadBudget
	siteReadBudget, listReadBudget = site, list
	t.Cleanup(func() { siteReadBudget, listReadBudget = oldSite, oldList })
}

func TestSiteListBlanksAScriptTheSiteUserBroke(t *testing.T) {
	setReadBudgets(t, 50*time.Millisecond, time.Second)
	rewritten := listScripts{
		"s_shop:.zimam/workers/ws.sh": []byte("#!/bin/sh\nexec sleep 1\n"),
		"s_shop:.zimam/cron/on.sh":    []byte("#!/bin/sh\n(\n" + strings.Repeat("x", 4097) + "\n"),
	}
	for name, h := range map[string]siteprocs.ScriptReader{
		"rewritten":  rewritten,
		"unreadable": brokenScripts{fail: errors.New("as-user read as s_shop: permission denied")},
		"stalled":    brokenScripts{stall: true},
	} {
		t.Run(name, func(t *testing.T) {
			d := listTestDeps(t)
			saveListSite(t, d, sites.State{
				Name: "shop", Domain: "shop.example.com", Type: contract.SiteLaravel, PHPVersion: "8.4", TemplateVersion: 3, Security: sites.DefaultSecurity(),
				Workers: []sites.WorkerState{{ID: "ws", Kind: contract.WorkerCustom, Processes: 1}},
				Cron:    &sites.CronState{Jobs: []sites.CronJobState{{ID: "on", Schedule: "0 * * * *", Enabled: true}}},
			})
			saveListSite(t, d, sites.State{Name: "blog", Domain: "blog.example.com", Type: contract.SiteStatic, TemplateVersion: 3, Security: sites.DefaultSecurity()})
			res, err := listSites(context.Background(), d, h, listLookup)
			if err != nil || len(res.Sites) != 2 {
				t.Fatalf("res = %+v, %v; want both sites listed", res, err)
			}
			shop := res.Sites[1]
			if len(shop.Workers) != 1 || shop.Workers[0].Command != "" || shop.Cron == nil || len(shop.Cron.Jobs) != 1 || shop.Cron.Jobs[0].Command != "" {
				t.Errorf("shop = %+v, want the worker and the job with empty commands", shop)
			}
		})
	}
}

func TestSiteListFailsWhenItsContextEnds(t *testing.T) {
	d := listTestDeps(t)
	saveListSite(t, d, sites.State{
		Name: "shop", Domain: "shop.example.com", Type: contract.SiteLaravel, PHPVersion: "8.4", TemplateVersion: 3, Security: sites.DefaultSecurity(),
		Workers: []sites.WorkerState{{ID: "ws", Kind: contract.WorkerCustom, Processes: 1}},
	})
	ctx, cancel := context.WithCancel(context.Background())
	cancel()
	if _, err := listSites(ctx, d, brokenScripts{stall: true}, listLookup); !errors.Is(err, context.Canceled) {
		t.Errorf("err = %v, want context.Canceled", err)
	}
}

// stalledSite has three custom workers and two enabled cron jobs: five
// scripts a stopped helper could each hold up.
func stalledSite(name contract.SiteName) sites.State {
	return sites.State{
		Name: name, Domain: contract.Domain(name + ".example.com"), Type: contract.SiteLaravel, PHPVersion: "8.4", TemplateVersion: 3, Security: sites.DefaultSecurity(),
		Workers: []sites.WorkerState{{ID: "a", Kind: contract.WorkerCustom, Processes: 1}, {ID: "b", Kind: contract.WorkerCustom, Processes: 1}, {ID: "c", Kind: contract.WorkerCustom, Processes: 1}},
		Cron:    &sites.CronState{Jobs: []sites.CronJobState{{ID: "d", Schedule: "0 * * * *", Enabled: true}, {ID: "e", Schedule: "0 * * * *", Enabled: true}}},
	}
}

// A site whose user stops every helper costs one site budget, not one per
// script: after the first read runs out, the rest aren't read.
func TestSiteListStalledSiteCostsOneBudget(t *testing.T) {
	setReadBudgets(t, 100*time.Millisecond, 10*time.Second)
	d := listTestDeps(t)
	saveListSite(t, d, stalledSite("shop"))
	h := brokenScripts{stall: true, reads: &atomic.Int32{}}
	start := time.Now()
	res, err := listSites(context.Background(), d, h, listLookup)
	if err != nil || len(res.Sites) != 1 {
		t.Fatalf("res = %+v, %v", res, err)
	}
	if took := time.Since(start); took > time.Second {
		t.Errorf("took %s, want about one site budget", took)
	}
	if n := h.reads.Load(); n != 1 {
		t.Errorf("%d reads, want 1", n)
	}
	shop := res.Sites[0]
	if len(shop.Workers) != 3 || len(shop.Cron.Jobs) != 2 {
		t.Fatalf("shop = %+v", shop)
	}
	for _, w := range shop.Workers {
		if w.Command != "" {
			t.Errorf("worker %s = %q, want empty", w.ID, w.Command)
		}
	}
}

// Stalls across several sites stop at the list's budget: the sites after it
// are listed without their commands, and the list still answers.
func TestSiteListStallsAcrossSitesStopAtTheListBudget(t *testing.T) {
	setReadBudgets(t, 100*time.Millisecond, 250*time.Millisecond)
	d := listTestDeps(t)
	for _, n := range []contract.SiteName{"a1", "a2", "a3", "a4", "a5", "a6"} {
		saveListSite(t, d, stalledSite(n))
	}
	h := brokenScripts{stall: true, reads: &atomic.Int32{}}
	start := time.Now()
	res, err := listSites(context.Background(), d, h, listLookup)
	if err != nil || len(res.Sites) != 6 {
		t.Fatalf("res = %+v, %v", res, err)
	}
	if took := time.Since(start); took > 2*time.Second {
		t.Errorf("took %s, want about the list budget", took)
	}
	if n := h.reads.Load(); n > 3 {
		t.Errorf("%d reads, want at most 3: one per site until the list budget ends", n)
	}
}

// fullSite has as many custom workers and enabled cron jobs as a site may
// have, each with the longest command, made of one letter.
func fullSite(t *testing.T, d sysexec.Deps, h listScripts, name contract.SiteName, letter string) {
	t.Helper()
	st := sites.State{
		Name: name, Domain: contract.Domain(name + ".example.com"), Type: contract.SiteLaravel, PHPVersion: "8.4", TemplateVersion: 3, Security: sites.DefaultSecurity(),
		Cron: &sites.CronState{},
	}
	command := contract.OwnerCommand(strings.Repeat(letter, 4096))
	for i := range 10 {
		id := contract.WorkerID(fmt.Sprintf("w%d", i))
		st.Workers = append(st.Workers, sites.WorkerState{ID: id, Kind: contract.WorkerCustom, Processes: 1})
		h.put(t, string(name), ".zimam/workers/"+string(id)+".sh", "site/worker.sh", templates.WorkerScript{Command: command})
	}
	for i := range 50 {
		id := contract.WorkerID(fmt.Sprintf("c%d", i))
		st.Cron.Jobs = append(st.Cron.Jobs, sites.CronJobState{ID: id, Schedule: "0 * * * *", Enabled: true})
		h.put(t, string(name), ".zimam/cron/"+string(id)+".sh", "site/cron.sh", templates.CronScript{ID: id, Command: command})
	}
	saveListSite(t, d, st)
}

func commandBytes(s contract.SiteSummary) (total int) {
	for _, w := range s.Workers {
		total += len(w.Command)
	}
	for _, j := range s.Cron.Jobs {
		total += len(j.Command)
	}
	return total
}

// The panel's client refuses an answer over 1 MiB, and a panel restore needs
// this one, so the commands share a budget of the JSON they take: the ones
// that don't fit are listed empty.
func TestSiteListKeepsItsCommandsWithinABudget(t *testing.T) {
	d := listTestDeps(t)
	var logs strings.Builder
	d.Logf = func(format string, a ...any) { fmt.Fprintf(&logs, format+"\n", a...) }
	h := listScripts{}
	// JSON writes this letter as six bytes.
	for _, name := range []contract.SiteName{"aa", "bb", "cc"} {
		fullSite(t, d, h, name, "\x01")
	}
	res, err := listSites(context.Background(), d, h, listLookup)
	if err != nil {
		t.Fatal(err)
	}
	out, err := json.Marshal(res)
	if err != nil {
		t.Fatal(err)
	}
	if len(out) > 1<<20-64<<10 {
		t.Errorf("an answer of %d bytes", len(out))
	}
	if len(res.Sites) != 3 || len(res.Sites[2].Workers) != 10 || len(res.Sites[2].Cron.Jobs) != 50 || commandBytes(res.Sites[0]) == 0 {
		t.Errorf("not every worker and job is listed, or none has its command")
	}
	if !strings.Contains(logs.String(), "Listing site cc's cron job c49 with no command") {
		t.Error("the log doesn't name a command that was left out")
	}
}

func TestSiteListReturnsAFullSitesCommands(t *testing.T) {
	d := listTestDeps(t)
	h := listScripts{}
	fullSite(t, d, h, "shop", "x")
	res, err := listSites(context.Background(), d, h, listLookup)
	if err != nil {
		t.Fatal(err)
	}
	if got := commandBytes(res.Sites[0]); got != 60*4096 {
		t.Errorf("%d bytes of commands, want %d", got, 60*4096)
	}
}
