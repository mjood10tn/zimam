package upgrade

import (
	"context"
	"crypto/sha256"
	"encoding/hex"
	"errors"
	"fmt"
	"io"
	"net/http"
	"os"
	"path/filepath"
	"runtime"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/paths"
	"github.com/mjood10tn/zimam/agent/internal/release"
)

const (
	maxSmallBytes    = 1 << 20   // a manifest, a channel or a signature
	maxArtifactBytes = 256 << 20 // the panel tarball; an agent is about 12 MB
)

// downloadDir holds one release's artifacts while it is installed (R07-D7
// step 2), under the root-only downloads directory.
func downloadDir(p paths.Paths, version string) string {
	return filepath.Join(p.DownloadsDir(), version)
}

// agentArtifact is this server's agent in a release.
func agentArtifact() string { return "zimam-agent-linux-" + runtime.GOARCH }

func (u *run) url(rel string) string { return u.BaseURL + "/" + rel }

func (u *run) get(ctx context.Context, rel string) (*http.Response, error) {
	req, err := http.NewRequestWithContext(ctx, http.MethodGet, u.url(rel), nil)
	if err != nil {
		return nil, err
	}
	resp, err := u.HTTPClient().Do(req)
	if err != nil {
		return nil, err
	}
	if resp.StatusCode != http.StatusOK {
		resp.Body.Close()
		return nil, fmt.Errorf("downloading %s: %s", u.url(rel), resp.Status)
	}
	return resp, nil
}

func (u *run) fetch(ctx context.Context, rel string) ([]byte, error) {
	resp, err := u.get(ctx, rel)
	if err != nil {
		return nil, err
	}
	defer resp.Body.Close()
	b, err := io.ReadAll(io.LimitReader(resp.Body, maxSmallBytes+1))
	if err != nil {
		return nil, fmt.Errorf("downloading %s: %w", u.url(rel), err)
	}
	if len(b) > maxSmallBytes {
		return nil, fmt.Errorf("%s is larger than %d bytes", u.url(rel), maxSmallBytes)
	}
	return b, nil
}

// fetchChannel downloads and verifies the latest channel (R07-D6), and
// tries once more after a failure (retryOnce). A server that follows
// pre-releases reads theirs, which latest/ never holds (R10-D9).
func (u *run) fetchChannel(ctx context.Context) (*release.Channel, error) {
	return retryOnce(ctx, u.Logf, func() (*release.Channel, error) { return u.fetchChannelOnce(ctx) })
}

func (u *run) fetchChannelOnce(ctx context.Context) (*release.Channel, error) {
	if u.Config.ReleaseChannel() == contract.ChannelPreRelease {
		return u.fetchChannelAt(ctx, "download/pre-release/")
	}
	return u.fetchChannelAt(ctx, "latest/download/")
}

// releaseChannel is the channel the upgrade checks its release against: the
// latest one, or, when that is signed by a key this agent doesn't carry
// (the key rotated after the release it upgrades to, R07-D4), the channel
// that release published itself, signed by its own key.
func (u *run) releaseChannel(ctx context.Context) (*release.Channel, error) {
	c, err := u.fetchChannel(ctx)
	if !errors.Is(err, release.ErrBadChannelSignature) {
		return c, err
	}
	u.Logf("The latest channel isn't signed by a key this agent carries; using release %s's own channel", u.to)
	return retryOnce(ctx, u.Logf, func() (*release.Channel, error) { return u.fetchChannelAt(ctx, "download/v"+u.to+"/") })
}

func (u *run) fetchChannelAt(ctx context.Context, dir string) (*release.Channel, error) {
	data, err := u.fetch(ctx, dir+"channel.json")
	if err != nil {
		return nil, err
	}
	sig, err := u.fetch(ctx, dir+"channel.json.sig")
	if err != nil {
		return nil, err
	}
	return release.VerifyChannel(data, sig, u.Keys)
}

// fetchManifest downloads and verifies the release's manifest, and
// returns it with the SHA-256 of its bytes. It tries once more after a
// failure (retryOnce).
func (u *run) fetchManifest(ctx context.Context) (*release.Manifest, string, error) {
	type signed struct {
		m   *release.Manifest
		sha string
	}
	s, err := retryOnce(ctx, u.Logf, func() (signed, error) {
		m, sha, err := u.fetchManifestOnce(ctx)
		return signed{m, sha}, err
	})
	return s.m, s.sha, err
}

func (u *run) fetchManifestOnce(ctx context.Context) (*release.Manifest, string, error) {
	dir := "download/v" + u.to + "/"
	data, err := u.fetch(ctx, dir+"manifest.json")
	if err != nil {
		return nil, "", err
	}
	sig, err := u.fetch(ctx, dir+"manifest.json.sig")
	if err != nil {
		return nil, "", err
	}
	m, err := release.Verify(data, sig, u.Keys, u.Now())
	if err != nil {
		return nil, "", err
	}
	// A validly signed manifest of another release must not stand in.
	if m.Version != u.to {
		return nil, "", fmt.Errorf("the manifest served for release %s is release %s's", u.to, m.Version)
	}
	sum := sha256.Sum256(data)
	return m, "sha256:" + hex.EncodeToString(sum[:]), nil
}

// download saves the release's agent and panel tarball (root 0600) and
// checks each against the verified manifest.
func (u *run) download(ctx context.Context) error {
	dir := downloadDir(u.Paths, u.to)
	if err := os.RemoveAll(dir); err != nil {
		return err
	}
	if err := os.Mkdir(dir, 0o700); err != nil {
		return err
	}
	var err error
	if u.agent, err = u.artifact(ctx, dir, agentArtifact()); err != nil {
		return err
	}
	u.panel, err = u.artifact(ctx, dir, "zimam-panel-"+u.to+".tar.gz")
	return err
}

func (u *run) artifact(ctx context.Context, dir, name string) (string, error) {
	if _, ok := u.m.Artifacts[name]; !ok {
		return "", fmt.Errorf("artifact %s is not in the manifest", name)
	}
	u.Logf("Downloading %s", name)
	resp, err := u.get(ctx, "download/v"+u.to+"/"+name)
	if err != nil {
		return "", err
	}
	defer resp.Body.Close()
	path := filepath.Join(dir, name)
	f, err := os.OpenFile(path, os.O_RDWR|os.O_CREATE|os.O_EXCL, 0o600)
	if err != nil {
		return "", err
	}
	defer f.Close()
	n, err := io.Copy(f, io.LimitReader(resp.Body, maxArtifactBytes+1))
	if err == nil && n > maxArtifactBytes {
		err = fmt.Errorf("%s is larger than %d bytes", name, maxArtifactBytes)
	}
	if err == nil {
		_, err = f.Seek(0, io.SeekStart)
	}
	if err == nil {
		err = u.m.CheckArtifact(name, f)
	}
	return path, err
}
