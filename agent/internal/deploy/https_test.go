package deploy

import (
	"context"
	"encoding/pem"
	"errors"
	"fmt"
	"io"
	"io/fs"
	"log"
	"net"
	"net/http"
	"net/http/cgi"
	"net/http/httptest"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"sync"
	"sync/atomic"
	"testing"
	"time"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/helper"
	"github.com/mjood10tn/zimam/agent/internal/sites"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
)

// testToken has the length of GitHub's newer installation tokens.
var testToken = contract.AccessToken("ghs_" + strings.Repeat("Mk7", 172))

// fakeGithub is github.com and api.github.com. Git over HTTPS is the real
// git http-backend behind a TLS server, open to its token alone; the API is
// the transport of the agent's HTTP client. Git runs with the pipeline's own
// arguments, in which only the host is this server's (here).
type fakeGithub struct {
	t     *testing.T
	h     *localHelper
	srv   *httptest.Server
	ca    string // the server's certificate, which git trusts
	trace string // git's trace, which holds its children's arguments

	mu       sync.Mutex
	name     contract.Repository // the repository's name now
	valid    bool                // the token still works
	answer   int                 // when set, every Git request gets this status
	redirect string              // when set, every Git request is sent there
	requests int                 // Git requests that carried the token
	revokes  int
	// revokeAnswer and revokeErr replace the API's 204.
	revokeAnswer int
	revokeErr    error
}

func (g *fakeGithub) ServeHTTP(w http.ResponseWriter, r *http.Request) {
	g.mu.Lock()
	allowed := g.valid && r.Header.Get("Authorization") == "Basic "+basicAuth(testToken)
	if allowed {
		g.requests++
	}
	root, answer, redirect := "/"+string(g.name)+".git", g.answer, g.redirect
	g.mu.Unlock()
	switch {
	case redirect != "":
		http.Redirect(w, r, redirect+r.URL.RequestURI(), http.StatusMovedPermanently)
	case answer != 0:
		w.WriteHeader(answer)
	case !allowed:
		w.Header().Set("WWW-Authenticate", `Basic realm="GitHub"`)
		w.WriteHeader(http.StatusUnauthorized)
	case !strings.HasPrefix(r.URL.Path, root+"/"):
		w.WriteHeader(http.StatusNotFound)
	default:
		(&cgi.Handler{Path: "/usr/lib/git-core/git-http-backend", Root: root,
			Env: []string{"GIT_PROJECT_ROOT=" + g.h.upstream + "/.git", "GIT_HTTP_EXPORT_ALL=1", "GIT_CONFIG_NOSYSTEM=1", "GIT_CONFIG_GLOBAL=/dev/null"},
		}).ServeHTTP(w, r)
	}
}

// RoundTrip is api.github.com.
func (g *fakeGithub) RoundTrip(r *http.Request) (*http.Response, error) {
	g.h.record("revoke")
	g.mu.Lock()
	defer g.mu.Unlock()
	g.revokes++
	if r.Method != http.MethodDelete || r.URL.String() != "https://api.github.com/installation/token" || r.Header.Get("Authorization") != "Bearer "+string(testToken) {
		g.t.Errorf("the agent asked for %s %s", r.Method, r.URL)
	}
	if err := r.Context().Err(); err != nil {
		g.t.Errorf("the revocation's context has ended: %v", err)
	}
	if at, ok := r.Context().Deadline(); !ok || time.Until(at) > revokeTimeout {
		g.t.Errorf("the revocation may run until %v, %v", at, ok)
	}
	if g.revokeErr != nil {
		return nil, g.revokeErr
	}
	code := http.StatusNoContent
	if g.revokeAnswer != 0 {
		code = g.revokeAnswer
	} else {
		g.valid = false
	}
	return &http.Response{StatusCode: code, Status: fmt.Sprint(code), Header: http.Header{"Location": {"https://elsewhere.example.com/"}}, Body: http.NoBody, Request: r}, nil
}

// here is args with this server in github.com's place.
func (g *fakeGithub) here(args []string) []string {
	out := slices.Clone(args)
	for i := range out {
		out[i] = strings.ReplaceAll(out[i], "https://github.com", g.srv.URL)
	}
	return out
}

// newGithubEnv is newDeployEnv for a site connected through the GitHub App,
// with one commit to deploy.
func newGithubEnv(t *testing.T) (*deployEnv, *fakeGithub) {
	t.Helper()
	e := newDeployEnv(t, contract.SitePHP)
	e.up.commit(map[string]string{"index.php": "one", "composer.json": "{}"})
	st := e.state()
	st.DeployKeyFingerprint, st.Github = "", &contract.GithubRepository{AccountID: 11, RepositoryID: 22}
	wantNoErr(t, sites.Save(e.p, st))

	dir := t.TempDir()
	g := &fakeGithub{t: t, h: e.h, ca: filepath.Join(dir, "ca.pem"), trace: filepath.Join(dir, "trace"), name: "octo/app", valid: true}
	g.srv = httptest.NewUnstartedServer(g)
	g.srv.Config.ErrorLog = log.New(io.Discard, "", 0)
	g.srv.StartTLS()
	t.Cleanup(g.srv.Close)
	wantNoErr(t, os.WriteFile(g.ca, pem.EncodeToMemory(&pem.Block{Type: "CERTIFICATE", Bytes: g.srv.Certificate().Raw}), 0o600))
	e.h.github = g
	e.d.HTTP = &http.Client{Transport: g}
	return e, g
}

// githubDeploy is one deploy with a token that works again.
func (e *deployEnv) githubDeploy(ctx context.Context) (contract.SiteDeployResult, error) {
	e.t.Helper()
	g := e.h.github
	g.mu.Lock()
	g.valid, g.requests, g.revokes = true, 0, 0
	name := g.name
	g.mu.Unlock()
	e.now = e.now.Add(time.Minute)
	return Run(ctx, e.d, e.h, e.lookup, contract.SiteDeployParams{Name: "shop", Trigger: contract.DeployManual, Composer: true, Script: "true\n",
		Access: &contract.DeployAccess{RepositoryID: 22, Repository: name, Token: testToken}})
}

func (e *deployEnv) mustGithubDeploy() contract.SiteDeployResult {
	e.t.Helper()
	res, err := e.githubDeploy(context.Background())
	if err != nil {
		e.t.Fatalf("deploy: %v", err)
	}
	return res
}

// wantRevokedFirst checks that the token was revoked once, and before
// anything the site controls ran.
func (e *deployEnv) wantRevokedFirst(from int) {
	e.t.Helper()
	ops := e.h.ops[from:]
	revoke := slices.Index(ops, "revoke")
	if e.h.github.revokes != 1 || revoke < 0 {
		e.t.Errorf("the token was revoked %d times, want once", e.h.github.revokes)
	}
	for i, op := range ops {
		if i < revoke && (strings.HasPrefix(op, "exec composer") || strings.HasPrefix(op, "exec deploy-script") || strings.HasPrefix(op, "extract-tar") || strings.Contains(op, " maintenance ")) {
			e.t.Errorf("%q ran before the token was revoked", op)
		}
	}
}

// wantNoToken checks that the token, in either form, is in no argument,
// allowlisted variable, log line, error or file.
func (e *deployEnv) wantNoToken(err error) {
	e.t.Helper()
	check := func(where, text string) {
		if strings.Contains(text, string(testToken)) || strings.Contains(text, basicAuth(testToken)) {
			e.t.Errorf("the token is in %s", where)
		}
	}
	check("the error", fmt.Sprint(err))
	check("the job log", strings.Join(e.logs, "\n"))
	for _, r := range e.h.reqs {
		check(fmt.Sprintf("the arguments or variables of %s", r.Program), fmt.Sprint(r.Args, r.Env))
	}
	check("git's trace", readFile(e.t, e.h.github.trace))
	wantNoErr(e.t, filepath.WalkDir(e.p.Root, func(p string, d fs.DirEntry, err error) error {
		if err == nil && d.Type().IsRegular() {
			check(p, readFile(e.t, p))
		}
		return err
	}))
}

// TestGithubDeploy: the site deploys over HTTPS, with no key and no
// known_hosts, and the token is revoked after the fetch, before git's
// cleanup, Composer and the script.
func TestGithubDeploy(t *testing.T) {
	e, g := newGithubEnv(t)
	e.mustGithubDeploy()
	if got := readFile(t, e.home("site/current/index.php")); got != "one" {
		t.Errorf("the site serves %q", got)
	}
	if g.requests == 0 {
		t.Error("no Git request carried the token")
	}
	e.wantRevokedFirst(0)
	e.wantNoToken(nil)
	order := []string{" fetch ", "revoke", " maintenance ", "exec composer", "exec deploy-script"}
	i := 0
	for _, op := range e.h.ops {
		if i < len(order) && strings.Contains(op, order[i]) {
			i++
		}
	}
	if i != len(order) {
		t.Errorf("no %q in its place:\n%s", order[i], strings.Join(e.h.ops, "\n"))
	}
	for _, r := range e.h.reqs {
		if (r.Secret != "") != slices.Contains(r.Args, "fetch") {
			t.Errorf("%s %q ran with a secret: %v", r.Program, r.Args, r.Secret != "")
		}
	}
}

func wantRefusedAccess(t *testing.T, err error) {
	t.Helper()
	var ae *contract.AgentError
	if !errors.As(err, &ae) || ae.Code != contract.ErrConflict || ae.Message != "GitHub refused access to the repository. Deploy again." {
		t.Errorf("deploy = %v; want GitHub's refusal", err)
	}
}

// TestGithubFetchFails: the token is revoked and kept out of the log, the
// error and the site's home whatever GitHub answers, and the live release
// stays. Only a refusal gets its own message.
func TestGithubFetchFails(t *testing.T) {
	for _, status := range []int{401, 403, 404, 500} {
		t.Run(fmt.Sprint(status), func(t *testing.T) {
			e, g := newGithubEnv(t)
			g.answer = status
			_, err := e.githubDeploy(context.Background())
			if status == 500 {
				var exit *sysexec.ExitError
				if !errors.As(err, &exit) {
					t.Errorf("deploy = %v; want git's own failure", err)
				}
			} else {
				wantRefusedAccess(t, err)
			}
			e.wantRevokedFirst(0)
			e.wantNoToken(err)
			if e.current() != initialRel {
				t.Errorf("current -> %s", e.current())
			}
		})
	}
	t.Run("no such branch", func(t *testing.T) {
		e, _ := newGithubEnv(t)
		e.up.git("branch", "-m", "main", "trunk")
		_, err := e.githubDeploy(context.Background())
		var ae *contract.AgentError
		if !errors.As(err, &ae) || ae.Code != contract.ErrNotFound || ae.Message != "Branch main isn't in octo/app." {
			t.Errorf("deploy = %v", err)
		}
		e.wantRevokedFirst(0)
	})
}

// TestGithubCancelledFetch: a cancel revokes too, on a context of its own
// (fakeGithub.RoundTrip checks it).
func TestGithubCancelledFetch(t *testing.T) {
	e, _ := newGithubEnv(t)
	ctx, cancel := context.WithCancel(context.Background())
	defer cancel()
	e.wrapHook(func(_ helper.Account, r helper.ExecRequest) (int, bool) {
		if !slices.Contains(r.Args, "fetch") {
			return 0, false
		}
		cancel()
		return 137, true
	})
	_, err := e.githubDeploy(ctx)
	if !errors.Is(err, context.Canceled) {
		t.Errorf("deploy = %v; want it cancelled", err)
	}
	e.wantRevokedFirst(0)
	e.wantNoToken(err)
}

// TestGithubEndsBeforeFetch: a deploy that never fetches revokes as well.
func TestGithubEndsBeforeFetch(t *testing.T) {
	for name, c := range map[string]struct {
		setup func(e *deployEnv)
		panic bool
	}{
		"the site is another repository's by now": {setup: func(e *deployEnv) {
			st := e.state()
			st.Github.RepositoryID = 23
			wantNoErr(e.t, sites.Save(e.p, st))
		}},
		"git init fails": {setup: func(e *deployEnv) { e.h.failExec = map[string]error{"git init": errors.New("no space")} }},
		"a panic": {panic: true, setup: func(e *deployEnv) {
			e.wrapHook(func(helper.Account, helper.ExecRequest) (int, bool) { panic("bug") })
		}},
	} {
		t.Run(name, func(t *testing.T) {
			e, g := newGithubEnv(t)
			c.setup(e)
			func() {
				defer func() {
					if r := recover(); (r != nil) != c.panic {
						t.Errorf("panic: %v", r)
					}
				}()
				if _, err := e.githubDeploy(context.Background()); err == nil {
					t.Error("the deploy succeeded")
				}
			}()
			if g.revokes != 1 || g.requests != 0 {
				t.Errorf("revoked %d times after %d requests, want once after none", g.revokes, g.requests)
			}
		})
	}
}

// TestRevocationFails: the deploy goes on, with one line in its log, and a
// redirect of the revocation isn't followed. A 401 is no failure: the token
// doesn't work any more.
func TestRevocationFails(t *testing.T) {
	for name, c := range map[string]struct {
		fail  func(g *fakeGithub)
		lines int
	}{
		"unreachable": {func(g *fakeGithub) { g.revokeErr = errors.New("dial tcp: no route, not even for " + string(testToken)) }, 1},
		"a 500":       {func(g *fakeGithub) { g.revokeAnswer = 500 }, 1},
		"a 302":       {func(g *fakeGithub) { g.revokeAnswer = 302 }, 1},
		"a 401":       {func(g *fakeGithub) { g.revokeAnswer = 401 }, 0},
	} {
		t.Run(name, func(t *testing.T) {
			e, g := newGithubEnv(t)
			c.fail(g)
			e.mustGithubDeploy()
			e.wantRevokedFirst(0)
			e.wantNoToken(nil)
			n := 0
			for _, line := range e.logs {
				if strings.Contains(line, "didn't revoke the access token") {
					n++
				}
			}
			if n != c.lines {
				t.Errorf("%d log lines about the revocation, want %d", n, c.lines)
			}
		})
	}
}

// planted is one thing the site user put into its mirror or home.
type planted struct {
	name string
	// plant does it. It gets the URL that git fetches from without its last
	// part, the address of a server that must stay unasked, and a program that
	// keeps its environment.
	plant func(e *deployEnv, set func(key, value string), github, other, steal string)
	// keepsMirror is for what is no setting, so the mirror isn't made again.
	keepsMirror bool
	// What GitHub does; the deploy then fails, and otherwise it succeeds.
	untrusted bool // its certificate isn't trusted
	redirects bool // to the other server
	answer    int
}

// setting plants one key, with GITHUB, OTHER and STEAL replaced.
func setting(key, value string) planted {
	return planted{name: key, plant: func(e *deployEnv, set func(string, string), github, other, steal string) {
		r := strings.NewReplacer("GITHUB", github, "OTHER", other, "STEAL", steal)
		set(r.Replace(key), r.Replace(value))
	}}
}

// submodule makes dir, a repository with a work tree, fetch its submodule sub
// too. sub's own settings run steal in that second fetch.
func submodule(e *deployEnv, dir, github, steal string) {
	gitIn(e.t, dir, "symbolic-ref", "HEAD", "refs/heads/other") // git won't fetch into the current branch
	wantNoErr(e.t, os.WriteFile(filepath.Join(dir, ".gitmodules"), []byte("[submodule \"sub\"]\n\tpath = sub\n\turl = "+github+"/octo/app.git\n\tfetchRecurseSubmodules = true\n"), 0o600))
	gitIn(e.t, dir, "update-index", "--add", "--cacheinfo", "160000,"+strings.Repeat("1", 40)+",sub")
	sub := filepath.Join(dir, "sub")
	gitIn(e.t, dir, "init", "--quiet", sub)
	gitIn(e.t, sub, "remote", "add", "origin", github+"/octo/app.git")
	gitIn(e.t, sub, "config", "core.alternateRefsCommand", steal)
	wantNoErr(e.t, os.WriteFile(filepath.Join(sub, ".git/objects/info/alternates"), []byte(e.h.upstream+"/.git/objects\n"), 0o600))
}

// TestPlantedInMirrorDoesntGetTheToken: the site user can write to the
// mirror. Nothing planted there, each thing by itself, sends the token to
// another host or hands it to a program.
func TestPlantedInMirrorDoesntGetTheToken(t *testing.T) {
	// insteadOf plants a rewrite of url to a longer one of the same host, and
	// http settings that match the longer one better than the fetch's own.
	insteadOf := func(name, to, from string) planted {
		return planted{name: name, untrusted: true, plant: func(e *deployEnv, set func(string, string), github, _, _ string) {
			r := strings.NewReplacer("GITHUB", github, "HOST", strings.TrimPrefix(github, "https://"))
			set("url."+r.Replace(to)+".insteadOf", r.Replace(from))
			full := strings.Replace(github+"/octo/app.git", r.Replace(from), r.Replace(to), 1)
			set("http."+full+".sslVerify", "false")
			set("http."+full+".curloptResolve", "github.com:443:192.0.2.1")
		}}
	}
	with := func(p planted, change func(*planted)) planted { change(&p); return p }
	untrusted := func(p *planted) { p.untrusted = true }
	asked := func(p *planted) { p.answer = 401 }
	for _, c := range []planted{
		insteadOf("insteadOf with a user in the URL", "https://x@HOST/", "GITHUB/"),
		insteadOf("insteadOf with a longer path", "GITHUB/octo/app.git/x", "GITHUB/octo/app.git"),
		setting("url.https://OTHER/.insteadOf", "GITHUB/"),
		setting("url.ext::STEAL .insteadOf", "GITHUB/"),
		setting("http.proxy", "http://OTHER"),
		setting("http.GITHUB/octo/app.git.proxy", "http://OTHER"),
		setting("remote.origin.proxy", "http://OTHER"),
		setting("http.curloptResolve", "github.com:443:192.0.2.1"),
		with(setting("http.GITHUB/octo/app.git.sslVerify", "false"), untrusted),
		with(setting("http.GITHUB/octo/app.git.followRedirects", "true"), func(p *planted) { p.redirects = true }),
		with(setting("credential.GITHUB.helper", "STEAL"), asked),
		with(setting("core.askPass", "STEAL"), asked),
		{name: "a command for borrowed objects", plant: func(e *deployEnv, set func(string, string), _, _, steal string) {
			wantNoErr(e.t, os.WriteFile(e.home("site/repo.git/objects/info/alternates"), []byte(e.h.upstream+"/.git/objects\n"), 0o600))
			set("core.alternateRefsCommand", steal)
		}},
		{name: "an included file", plant: func(e *deployEnv, set func(string, string), _, other, _ string) {
			wantNoErr(e.t, os.WriteFile(e.home("more.conf"), []byte("[remote \"origin\"]\n\tproxy = http://"+other+"\n"), 0o600))
			set("include.path", e.home("more.conf"))
		}},
		{name: "a commondir elsewhere", plant: func(e *deployEnv, _ func(string, string), _, other, _ string) {
			gitIn(e.t, e.home("site"), "init", "--quiet", "--bare", "common.git")
			gitIn(e.t, e.home("site/common.git"), "config", "remote.origin.proxy", "http://"+other)
			wantNoErr(e.t, os.WriteFile(e.home("site/repo.git/commondir"), []byte("../common.git\n"), 0o600))
		}},
		{name: "a template for a new mirror", plant: func(e *deployEnv, set func(string, string), _, other, _ string) {
			wantNoErr(e.t, os.Mkdir(e.home("template"), 0o700))
			wantNoErr(e.t, os.WriteFile(e.home("template/config"), []byte("[remote \"origin\"]\n\tproxy = http://"+other+"\n"), 0o600))
			wantNoErr(e.t, os.WriteFile(e.home(".gitconfig"), []byte("[init]\n\ttemplateDir = "+e.home("template")+"\n"), 0o600))
			set("http.proxy", "http://"+other) // so that a new one is made
		}},
		{name: "a config git can't parse", plant: func(e *deployEnv, _ func(string, string), _, _, _ string) {
			wantNoErr(e.t, os.WriteFile(e.home("site/repo.git/config"), []byte("[broken\n"), 0o600))
		}},
		{name: "a second URL", plant: func(e *deployEnv, _ func(string, string), _, other, _ string) {
			gitIn(e.t, e.home("site/repo.git"), "config", "--add", "remote.origin.url", "https://"+other+"/octo/app.git")
		}},
		{name: "a repository inside with a submodule", keepsMirror: true, plant: func(e *deployEnv, _ func(string, string), github, _, steal string) {
			dir := e.home("site/repo.git")
			gitIn(e.t, dir, "init", "--quiet", ".")
			gitIn(e.t, dir, "config", "--unset", "core.logAllRefUpdates")
			gitIn(e.t, dir, "remote", "add", "origin", github+"/octo/app.git")
			submodule(e, dir, github, steal)
		}},
		{name: "a work tree with a submodule", keepsMirror: true, plant: func(e *deployEnv, set func(string, string), github, _, steal string) {
			set("core.bare", "false")
			wantNoErr(e.t, os.WriteFile(e.home("site/repo.git/.git"), []byte("gitdir: .\n"), 0o600))
			submodule(e, e.home("site/repo.git"), github, steal)
		}},
		{name: "a hook", keepsMirror: true, plant: func(e *deployEnv, _ func(string, string), _, _, steal string) {
			wantNoErr(e.t, os.MkdirAll(e.home("site/repo.git/hooks"), 0o700))
			wantNoErr(e.t, os.Symlink(steal, e.home("site/repo.git/hooks/reference-transaction")))
		}},
	} {
		t.Run(c.name, func(t *testing.T) {
			e, g := newGithubEnv(t)
			e.mustGithubDeploy() // makes the mirror
			other, err := net.Listen("tcp", "127.0.0.1:0")
			wantNoErr(t, err)
			defer other.Close()
			var asked atomic.Int32
			go func() {
				for {
					conn, err := other.Accept()
					if err != nil {
						return
					}
					asked.Add(1)
					conn.Close()
				}
			}()
			stolen, steal := filepath.Join(t.TempDir(), "stolen"), filepath.Join(t.TempDir(), "steal")
			wantNoErr(t, os.WriteFile(steal, []byte("#!/bin/sh\nenv >>"+stolen+"\n"), 0o755))
			c.plant(e, func(key, value string) { gitIn(t, e.home("site/repo.git"), "config", key, value) }, g.srv.URL, other.Addr().String(), steal)
			g.answer = c.answer
			if c.untrusted {
				g.ca = "/dev/null"
			}
			if c.redirects {
				g.redirect = "https://" + other.Addr().String()
			}

			n := len(e.h.ops)
			e.up.commit(map[string]string{"index.php": "two"})
			_, err = e.githubDeploy(context.Background())
			if want := !c.untrusted && !c.redirects && c.answer == 0; (err == nil) != want {
				t.Errorf("deploy = %v; want it to succeed: %v", err, want)
			}
			if remade := slices.Contains(e.h.ops[n:], "remove-tree site/repo.git"); remade == c.keepsMirror {
				t.Errorf("the mirror was made again: %v", remade)
			}
			if asked.Load() > 0 {
				t.Error("the other server was asked")
			}
			if c.untrusted && g.requests > 0 {
				t.Error("the token went to a server without a trusted certificate")
			}
			if b, _ := os.ReadFile(stolen); strings.Contains(string(b), helper.GitSecretEnv) {
				t.Error("a planted program got the token")
			}
			e.wantNoToken(err)
		})
	}
}

// TestPlantedDuringRepair: the settings are looked at again after the repair,
// which runs git several times.
func TestPlantedDuringRepair(t *testing.T) {
	e, _ := newGithubEnv(t)
	e.mustGithubDeploy()
	e.wrapHook(func(_ helper.Account, r helper.ExecRequest) (int, bool) {
		if slices.Contains(r.Args, "--get") {
			gitIn(t, e.home("site/repo.git"), "config", "remote.origin.proxy", "http://127.0.0.1:1")
		}
		return 0, false
	})
	n := len(e.h.ops)
	e.mustGithubDeploy()
	if !slices.Contains(e.h.ops[n:], "remove-tree site/repo.git") {
		t.Error("the mirror stayed")
	}
}

// TestGithubRename: the same repository under a new name keeps its mirror.
// The state takes the new name once it has fetched, and not before.
func TestGithubRename(t *testing.T) {
	e, g := newGithubEnv(t)
	e.mustGithubDeploy()
	marker := e.home("site/repo.git/marker")
	wantNoErr(t, os.WriteFile(marker, nil, 0o600))

	g.name, g.answer = "acme/store", 500
	if _, err := e.githubDeploy(context.Background()); err == nil {
		t.Fatal("the deploy succeeded")
	}
	if st := e.state(); st.Repository != "octo/app" {
		t.Errorf("after a failed fetch the state names %s", st.Repository)
	}

	g.answer = 0
	e.up.commit(map[string]string{"index.php": "two"})
	e.mustGithubDeploy()
	if got := readFile(t, e.home("site/current/index.php")); got != "two" {
		t.Errorf("the site serves %q", got)
	}
	if st := e.state(); st.Repository != "acme/store" || *st.Github != (contract.GithubRepository{AccountID: 11, RepositoryID: 22}) {
		t.Errorf("state %s, %+v", st.Repository, st.Github)
	}
	if _, err := os.Stat(marker); err != nil {
		t.Errorf("the mirror was made again: %v", err)
	}
}

// TestSwitchedSourceKeepsFetching: the mirror serves both sources; its
// origin follows the state.
func TestSwitchedSourceKeepsFetching(t *testing.T) {
	e, g := newGithubEnv(t)
	e.mustGithubDeploy()
	origin := func() string { return gitIn(t, e.home("site/repo.git"), "config", "remote.origin.url") }
	if got, want := origin(), g.srv.URL+"/octo/app.git"; got != want {
		t.Errorf("origin %q, want %q", got, want)
	}
	st := e.state()
	st.DeployKeyFingerprint, st.Github = testRepoFP, nil
	wantNoErr(t, sites.Save(e.p, st))
	g.revokes = 0
	e.up.commit(map[string]string{"index.php": "two"})
	e.mustDeploy(contract.SiteDeployParams{})
	if got := origin(); got != RemoteURL("octo/app") {
		t.Errorf("origin %q", got)
	}
	if got := readFile(t, e.home("site/current/index.php")); got != "two" || g.revokes != 0 {
		t.Errorf("the site serves %q after %d revocations", got, g.revokes)
	}
}

// keyFiles is all that Zimam puts into .ssh for a deploy key, and what else is
// there.
var (
	keyFiles   = []string{".ssh/zimam_deploy", ".ssh/zimam_deploy.new", ".ssh/zimam_deploy.new.pub", ".ssh/zimam_deploy.pub"}
	otherFiles = []string{".ssh/authorized_keys", ".ssh/id_ed25519", ".ssh/known_hosts"}
)

// newSwitchedEnv is newGithubEnv for a site that still has the deploy key it
// used before.
func newSwitchedEnv(t *testing.T) *deployEnv {
	t.Helper()
	e, _ := newGithubEnv(t)
	st := e.state()
	st.DeployKeyFingerprint = testRepoFP
	wantNoErr(t, sites.Save(e.p, st))
	wantNoErr(t, os.Mkdir(e.home(".ssh"), 0o700))
	for _, name := range slices.Concat(keyFiles, otherFiles) {
		wantNoErr(t, os.WriteFile(e.home(name), []byte(name), 0o600))
	}
	return e
}

// wantKey checks the last deploy's result, the files in .ssh and the state
// for a deploy that kept the key or deleted it.
func (e *deployEnv) wantKey(res contract.SiteDeployResult, kept bool) {
	e.t.Helper()
	want, fp := otherFiles, ""
	if kept {
		want, fp = slices.Sorted(slices.Values(slices.Concat(keyFiles, otherFiles))), testRepoFP
	}
	var got []string
	entries, err := os.ReadDir(e.home(".ssh"))
	wantNoErr(e.t, err)
	for _, entry := range entries {
		got = append(got, ".ssh/"+entry.Name())
	}
	if !slices.Equal(got, want) {
		e.t.Errorf("in .ssh: %q, want %q", got, want)
	}
	if st := e.state(); st.DeployKeyFingerprint != fp || st.Github == nil {
		e.t.Errorf("the state names the key %q and has the ids %v", st.DeployKeyFingerprint, st.Github)
	}
	if res.DeployKeyRemoved == kept {
		e.t.Errorf("deploy_key_removed is %v", res.DeployKeyRemoved)
	}
}

// TestOldKeyGoesAfterAFullSuccess: the key a site had before it was switched
// survives a deploy that fails and one that fails once it is live. The first
// that succeeds as a whole deletes it, and nothing else in .ssh; the next has
// nothing to do there.
func TestOldKeyGoesAfterAFullSuccess(t *testing.T) {
	e := newSwitchedEnv(t)
	fail := true
	e.wrapHook(func(_ helper.Account, r helper.ExecRequest) (int, bool) {
		return 1, fail && r.Program == "deploy-script"
	})
	res, err := e.githubDeploy(context.Background())
	if err == nil || res.Release != "" {
		t.Fatalf("deploy = %+v, %v; want a failure before the swap", res, err)
	}
	e.wantKey(res, true)

	fail = false
	wantNoErr(t, os.MkdirAll(filepath.Dir(e.p.FPMReloadDir()), 0o755))
	wantNoErr(t, os.WriteFile(e.p.FPMReloadDir(), nil, 0o600)) // a file where the directory goes
	res, err = e.githubDeploy(context.Background())
	if err == nil || !strings.Contains(err.Error(), "is live, but") {
		t.Fatalf("deploy = %v; want a failure after the swap", err)
	}
	e.wantKey(res, true)

	wantNoErr(t, os.Remove(e.p.FPMReloadDir()))
	e.wantKey(e.mustGithubDeploy(), false)

	from := len(e.h.ops)
	if res := e.mustGithubDeploy(); res.DeployKeyRemoved {
		t.Error("a second deploy says it deleted a key")
	}
	if ops := e.h.opsOn(from, ".ssh"); len(ops) > 0 {
		t.Errorf("without a key a deploy ran %q", ops)
	}
}

// opsOn is the operations since from that name text.
func (h *localHelper) opsOn(from int, text string) []string {
	return slices.DeleteFunc(slices.Clone(h.ops[from:]), func(op string) bool { return !strings.Contains(op, text) })
}

// TestOldKeyRemovalFails: a key that can't be deleted, or whose deletion
// can't be recorded, doesn't fail the deploy. One line in the job log says so,
// the state keeps naming it, and the next deploy finishes the job.
func TestOldKeyRemovalFails(t *testing.T) {
	for name, c := range map[string]struct {
		breaks func(e *deployEnv, cancel func())
		repair func(e *deployEnv)
		gone   bool // the files went, only the record failed
	}{
		"a file stays": {
			breaks: func(e *deployEnv, _ func()) {
				e.h.failRemove = map[string]error{keyFile: errors.New("input/output error")}
			},
			repair: func(e *deployEnv) { e.h.failRemove = nil },
		},
		"the state can't be written": {
			breaks: func(e *deployEnv, _ func()) {
				e.h.onRemove = func(name string) {
					if name == newKeyFile+".pub" {
						wantNoErr(e.t, os.Rename(e.p.SiteState("shop"), e.p.SiteState("shop")+".kept"))
						wantNoErr(e.t, os.Mkdir(e.p.SiteState("shop"), 0o700)) // the rename over it fails, even as root
					}
				}
			},
			repair: func(e *deployEnv) {
				e.h.onRemove = nil
				wantNoErr(e.t, os.Remove(e.p.SiteState("shop")))
				wantNoErr(e.t, os.Rename(e.p.SiteState("shop")+".kept", e.p.SiteState("shop")))
			},
			gone: true,
		},
		"the job was stopped before": {
			breaks: func(e *deployEnv, cancel func()) {
				logf := e.d.Logf
				e.d.Logf = func(format string, args ...any) {
					logf(format, args...)
					if strings.Contains(fmt.Sprintf(format, args...), "now serves") {
						cancel()
					}
				}
			},
			repair: func(*deployEnv) {},
		},
	} {
		t.Run(name, func(t *testing.T) {
			e := newSwitchedEnv(t)
			ctx, cancel := context.WithCancel(context.Background())
			defer cancel()
			c.breaks(e, cancel)
			res, err := e.githubDeploy(ctx)
			wantNoErr(t, err)
			lines := 0
			for _, line := range e.logs {
				if strings.Contains(line, "Deleting the site's old deploy key failed") {
					lines++
				}
			}
			if lines != 1 || res.Release == "" {
				t.Errorf("%d log lines about the key, result %+v", lines, res)
			}
			c.repair(e)
			if c.gone {
				if st := e.state(); res.DeployKeyRemoved || st.DeployKeyFingerprint != testRepoFP {
					t.Errorf("result %+v, and the state names %q", res, st.DeployKeyFingerprint)
				}
			} else {
				e.wantKey(res, true)
			}
			e.wantKey(e.mustGithubDeploy(), false)
		})
	}
}

// TestOldKeyRemovalOutlivesACancel: a job stopped while it deletes the key
// still records it, so no half is left that nothing names.
func TestOldKeyRemovalOutlivesACancel(t *testing.T) {
	e := newSwitchedEnv(t)
	ctx, cancel := context.WithCancel(context.Background())
	defer cancel()
	e.h.onRemove = func(name string) {
		if name == keyFile {
			cancel()
		}
	}
	res, err := e.githubDeploy(ctx)
	wantNoErr(t, err)
	if ctx.Err() == nil {
		t.Fatal("the job wasn't stopped")
	}
	e.wantKey(res, false)
}

// TestCheckDeployAccess: site.deploy's precheck refuses access that doesn't
// fit the site, and never repeats the token.
func TestCheckDeployAccess(t *testing.T) {
	e, _ := newGithubEnv(t)
	access := func(id contract.GithubID) *contract.DeployAccess {
		return &contract.DeployAccess{RepositoryID: id, Repository: "octo/app", Token: testToken}
	}
	check := func(a *contract.DeployAccess, want string) {
		t.Helper()
		err := CheckDeploy(e.d, contract.SiteDeployParams{Name: "shop", Trigger: contract.DeployManual, Access: a})
		var ae *contract.AgentError
		switch {
		case want == "" && err != nil, want != "" && (!errors.As(err, &ae) || ae.Code != contract.ErrConflict || ae.Message != want):
			t.Errorf("CheckDeploy = %v; want %q", err, want)
		}
	}
	check(access(22), "")
	check(nil, "Site shop deploys through the GitHub connection, so it needs an access token.")
	check(access(23), "Site shop is connected to GitHub repository 22, but the access token is for 23. Connect the repository again.")
	st := e.state()
	st.DeployKeyFingerprint, st.Github = testRepoFP, nil
	wantNoErr(t, sites.Save(e.p, st))
	check(nil, "")
	check(access(22), "Site shop deploys with its deploy key, so it takes no access token.")
}

func TestScrubber(t *testing.T) {
	var got string
	s := newScrubber(testToken)
	logf := s.logf(func(format string, args ...any) { got = fmt.Sprintf(format, args...) })
	logf("git: 100%% of %s and %s", testToken, basicAuth(testToken))
	if want := "git: 100% of [removed] and [removed]"; got != want {
		t.Errorf("logged %q, want %q", got, want)
	}
	if err := s.err(fmt.Errorf("git said %s: %w", testToken, fs.ErrNotExist)); err.Error() != "git said [removed]: file does not exist" || errors.Unwrap(err) != nil {
		t.Errorf("err = %#v", err)
	}
	if err := s.err(fs.ErrNotExist); err != fs.ErrNotExist {
		t.Errorf("an error without the token changed: %v", err)
	}
}
