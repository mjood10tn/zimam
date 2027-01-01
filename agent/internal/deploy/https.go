package deploy

import (
	"bytes"
	"context"
	"encoding/base64"
	"errors"
	"fmt"
	"io"
	"net/http"
	"slices"
	"strings"
	"sync"
	"time"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/helper"
	"github.com/mjood10tn/zimam/agent/internal/siteexec"
	"github.com/mjood10tn/zimam/agent/internal/sites"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
)

// A site connected through the owner's GitHub App is fetched over HTTPS with
// an installation token made for one deploy. The token goes to git in its
// environment and to api.github.com, which revokes it as soon as the fetch
// is over: nothing the site controls runs before that.

// revokeURL is where GitHub revokes the token that the request carries.
const revokeURL = "https://api.github.com/installation/token"

// apiVersion is the version of GitHub's REST API the revocation asks for,
// the same as the panel's (GithubApi.php).
const apiVersion = "2026-03-10"

// revokeTimeout bounds the revocation, which runs even when the job was
// cancelled or ran out of time.
const revokeTimeout = 10 * time.Second

// HTTPSRemoteURL is the URL git fetches a GitHub-connected site from.
func HTTPSRemoteURL(r contract.Repository) string {
	return "https://github.com/" + string(r) + ".git"
}

// remoteURL is the site's origin, by how it is connected.
func remoteURL(st sites.State) string {
	if st.Github != nil {
		return HTTPSRemoteURL(st.Repository)
	}
	return RemoteURL(st.Repository)
}

// checkAccess says whether the deploy's access fits the site: a
// GitHub-connected site needs one for its own repository, and a site with a
// deploy key takes none.
func checkAccess(st sites.State, a *contract.DeployAccess) error {
	conflict := func(format string, args ...any) error {
		return &contract.AgentError{Code: contract.ErrConflict, Message: fmt.Sprintf(format, args...)}
	}
	switch {
	case st.Github == nil && a != nil:
		return conflict("Site %s deploys with its deploy key, so it takes no access token.", st.Name)
	case st.Github != nil && a == nil:
		return conflict("Site %s deploys through the GitHub connection, so it needs an access token.", st.Name)
	case st.Github != nil && a.RepositoryID != st.Github.RepositoryID:
		return conflict("Site %s is connected to GitHub repository %d, but the access token is for %d. Connect the repository again.",
			st.Name, st.Github.RepositoryID, a.RepositoryID)
	}
	return nil
}

// basicAuth is the token as HTTP Basic credentials, the form GitHub takes
// for Git over HTTPS.
func basicAuth(token contract.AccessToken) string {
	return base64.StdEncoding.EncodeToString([]byte("x-access-token:" + string(token)))
}

// mirrorKeys are the settings that git init and ensureRepo write to the
// mirror, sorted, each once.
var mirrorKeys = []string{"core.bare", "core.filemode", "core.repositoryformatversion", "remote.origin.fetch", "remote.origin.url"}

// maxMirrorKeys caps the list of the mirror's settings.
const maxMirrorKeys = 4 << 10

// dropPlanted removes the mirror when git would read other settings there than
// the ones Zimam writes, or can't read them, and reports whether it did. The
// site user owns the mirror, and a setting can send the token elsewhere in
// more ways than the fetch's own arguments can win against: an insteadOf may
// turn the URL into a longer one of github.com, whose http settings match
// better. git lists what the fetch would read, included files, commondir and a
// worktree's settings too.
func (b *build) dropPlanted() (bool, error) {
	var out bytes.Buffer
	err := b.git(b.d, MirrorDir, &out, maxMirrorKeys, "config", "--list", "--name-only", "-z")
	keys := strings.Split(strings.TrimSuffix(out.String(), "\x00"), "\x00")
	slices.Sort(keys)
	if err == nil && slices.Equal(keys, mirrorKeys) {
		return false, nil
	}
	b.d.Logf("Removing ~/%s: its Git settings aren't the ones Zimam wrote, or they can't be read", MirrorDir)
	return true, b.h.RemoveTree(b.ctx, b.a, MirrorDir)
}

// httpsConfig is the settings for a fetch of url with the token, as git's
// arguments. They hold no secret: --config-env only names the variable. The
// mirror has no settings of its own by now (dropPlanted).
func httpsConfig(url string) []string {
	return []string{
		"--config-env=http." + url + ".extraHeader=" + helper.GitSecretEnv,
		"-c", "http.proxy=",
		"-c", "http.sslVerify=true",
		"-c", "http.followRedirects=false", // GitHub redirects a renamed repository; the panel sends its name of now
		"-c", "credential.helper=",
		"-c", "core.hooksPath=/dev/null", // a hook needs no setting
		"-c", "maintenance.auto=false", // fetchHTTPS runs it afterwards, without the token
	}
}

// httpsEnv is the environment of every git command of a deploy with a token.
// It keeps every other config file out (a template folder named in the site
// user's own would put settings into a new mirror), lets git ask nobody for a
// password, and refuses any other transport, such as an insteadOf that turns
// the URL into a command (ext::).
var httpsEnv = map[string]string{
	"GIT_TERMINAL_PROMPT": "0",
	"GIT_CONFIG_NOSYSTEM": "1",
	"GIT_CONFIG_GLOBAL":   "/dev/null",
	"GIT_ALLOW_PROTOCOL":  "https",
}

// refusedTexts is what git says when GitHub answers 401 (it then asks for a
// username, and may not), 403 or 404 (GitHub's answer for a repository the
// token can't see).
func refusedTexts(url string) []string {
	return []string{
		"could not read Username for 'https://github.com",
		"Authentication failed for '" + url,
		"The requested URL returned error: 403",
		"repository '" + url + "/' not found",
	}
}

// fetchHTTPS runs the fetch with the token, revokes it whatever happened,
// and only then lets git tidy the mirror.
func (b *build) fetchHTTPS(d sysexec.Deps, fetchArgs []string) error {
	url := HTTPSRemoteURL(b.st.Repository)
	d, refused := watching(d, refusedTexts(url)...)
	_, err := siteexec.Run(b.ctx, d, b.h, b.a, siteexec.Request{
		Program:   siteexec.Git,
		Args:      slices.Concat(httpsConfig(url), fetchArgs),
		Dir:       MirrorDir,
		Env:       httpsEnv,
		Secret:    "Authorization: Basic " + basicAuth(b.p.Access.Token),
		LogPrefix: "git: ",
	})
	b.revoke()
	var exit *sysexec.ExitError
	switch {
	case err == nil:
		// As in git's own fetch, a failure here changes nothing.
		if err := b.git(b.d, MirrorDir, nil, 0, "maintenance", "run", "--auto", "--quiet"); err != nil {
			b.d.Logf("Tidying ~/%s failed: %v", MirrorDir, err)
		}
	case *refused && errors.As(err, &exit):
		return &contract.AgentError{Code: contract.ErrConflict, Message: "GitHub refused access to the repository. Deploy again."}
	}
	return err
}

// revoker returns the function that revokes the token. It does so once,
// however often it is called: straight after the fetch, and at the end of a
// deploy that never reached it. A failure is
// one line in the job log; the token then ends by itself within the hour.
func revoker(ctx context.Context, d sysexec.Deps, token contract.AccessToken) func() {
	return sync.OnceFunc(func() {
		if err := revokeToken(ctx, d, token); err != nil {
			d.Logf("GitHub didn't revoke the access token, so it stays valid for at most an hour: %v", err)
		}
	})
}

func revokeToken(ctx context.Context, d sysexec.Deps, token contract.AccessToken) error {
	ctx, cancel := context.WithTimeout(context.WithoutCancel(ctx), revokeTimeout)
	defer cancel()
	req, err := http.NewRequestWithContext(ctx, http.MethodDelete, revokeURL, nil)
	if err != nil {
		return err
	}
	req.Header.Set("Authorization", "Bearer "+string(token))
	req.Header.Set("Accept", "application/vnd.github+json")
	req.Header.Set("X-GitHub-Api-Version", apiVersion)
	req.Header.Set("User-Agent", "zimam-agent") // GitHub refuses a request without one
	c := d.HTTPClient()                         // a copy
	c.CheckRedirect = func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse }
	resp, err := c.Do(req)
	if err != nil {
		return err
	}
	defer resp.Body.Close()
	io.Copy(io.Discard, io.LimitReader(resp.Body, 64<<10))
	// 401: GitHub doesn't accept the token any more, as when the owner
	// disconnected the account during the deploy.
	if resp.StatusCode != http.StatusNoContent && resp.StatusCode != http.StatusUnauthorized {
		return fmt.Errorf("it answered %s", resp.Status)
	}
	return nil
}

// scrubber takes a deploy's token out of what goes to the job log and to
// the job's error. Nothing should put it there: this is a second line of
// defence. It sees whole lines, since the helper puts them together first.
type scrubber struct{ r *strings.Replacer }

func newScrubber(token contract.AccessToken) scrubber {
	return scrubber{strings.NewReplacer(string(token), "[removed]", basicAuth(token), "[removed]")}
}

func (s scrubber) logf(next func(string, ...any)) func(string, ...any) {
	return func(format string, args ...any) { next("%s", s.r.Replace(fmt.Sprintf(format, args...))) }
}

// err returns e unless its text holds the token; then it returns the
// cleaned text alone, so that nothing can unwrap the rest.
func (s scrubber) err(e error) error {
	if e == nil {
		return nil
	}
	if clean := s.r.Replace(e.Error()); clean != e.Error() {
		return errors.New(clean)
	}
	return e
}
