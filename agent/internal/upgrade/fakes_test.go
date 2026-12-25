package upgrade

import (
	"bytes"
	"context"
	"crypto/ed25519"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"io/fs"
	"net/http"
	"os"
	"path/filepath"
	"runtime"
	"slices"
	"strings"
	"sync"
	"testing"
	"time"

	"github.com/mjood10tn/zimam/agent/internal/config"
	"github.com/mjood10tn/zimam/agent/internal/helper"
	"github.com/mjood10tn/zimam/agent/internal/paths"
	"github.com/mjood10tn/zimam/agent/internal/release"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
)

const (
	baseURL = "https://releases.example.com/zimam"
	from    = "0.7.0"
	to      = "0.7.1"
)

var testNow = time.Date(2026, 11, 25, 12, 0, 0, 0, time.UTC)

// world is a server running release 0.7.0 under a temporary root, and a
// release server publishing 0.7.0 and 0.7.1.
type world struct {
	t    *testing.T
	p    paths.Paths
	priv ed25519.PrivateKey
	keys release.KeySet
	// signer and signerID sign what publish publishes, priv and "test"
	// until a test rotates the key; published holds every key that ever
	// signed, so publish can read the channel it extends.
	signer    ed25519.PrivateKey
	signerID  string
	published release.KeySet
	http      *fakeTransport
	run       *fakeRunner
	help      *fakeHelper
	logs      *bytes.Buffer
	health    func(ctx context.Context, version string) error
	d         Deps
}

func newWorld(t *testing.T) *world {
	t.Helper()
	p := paths.Paths{Root: t.TempDir()}
	retryWait = 0 // a reader's retry (retryOnce) doesn't wait in tests
	for _, dir := range []string{"usr/local/sbin", "var/lib/zimam/downloads", "run/zimam/locks", "home/zimam/panel/releases/" + from} {
		if err := os.MkdirAll(filepath.Join(p.Root, dir), 0o700); err != nil {
			t.Fatal(err)
		}
	}
	writeFile(t, p.AgentBinary(), "agent "+from, 0o755)
	if err := os.Symlink("releases/"+from, p.PanelCurrent()); err != nil {
		t.Fatal(err)
	}
	st := release.State{Installed: release.Installed{Version: from, Panel: from, ManifestSHA256: "sha256:00"}, Floor: from}
	if err := st.Save(p); err != nil {
		t.Fatal(err)
	}
	pub, priv, _ := ed25519.GenerateKey(nil)
	w := &world{
		t: t, p: p, priv: priv, keys: release.KeySet{"test": pub},
		signer: priv, signerID: "test", published: release.KeySet{"test": pub},
		http: &fakeTransport{files: map[string][]byte{}},
		run:  &fakeRunner{},
		help: &fakeHelper{root: filepath.Join(p.Root, "home/zimam")},
		logs: &bytes.Buffer{},
	}
	w.publish(from, nil)
	w.publish(to, nil)
	w.d = Deps{
		Deps: sysexec.Deps{
			Paths:  p,
			Run:    w.run,
			Config: config.Agent{PanelDomain: "panel.example.com", PanelPHP: "8.5"},
			Logf:   func(format string, args ...any) { fmt.Fprintf(w.logs, format+"\n", args...) },
			Now:    func() time.Time { return testNow },
			HTTP:   &http.Client{Transport: w.http},
		},
		Helper:  w.help,
		Zimam:   helper.Account{Name: "zimam", UID: 999, GID: 999, Home: "/home/zimam"},
		Keys:    w.keys,
		BaseURL: baseURL,
		Running: from,
		Health: func(ctx context.Context, version string) error {
			if w.health != nil {
				return w.health(ctx, version)
			}
			return nil
		},
	}
	return w
}

func writeFile(t *testing.T, name, content string, mode fs.FileMode) {
	t.Helper()
	if err := os.WriteFile(name, []byte(content), mode); err != nil {
		t.Fatal(err)
	}
}

func readFile(t *testing.T, name string) string {
	t.Helper()
	b, err := os.ReadFile(name)
	if err != nil {
		t.Fatal(err)
	}
	return string(b)
}

func sum(b []byte) string {
	s := sha256.Sum256(b)
	return "sha256:" + hex.EncodeToString(s[:])
}

// publish serves release v, signed, with its artifacts, and rewrites the
// channel to list it. edit changes the manifest before it is signed.
func (w *world) publish(v string, edit func(*release.Manifest)) {
	w.t.Helper()
	agent := []byte("agent " + v)
	panel := []byte("panel " + v)
	agentName := "zimam-agent-linux-" + runtime.GOARCH
	m := release.Manifest{
		ManifestVersion: release.ManifestV2, KeyID: w.signerID, Version: v, Protocol: 1, MinAgentVersion: v,
		PanelPHPMin: "8.3", TemplateVersions: &release.TemplateVersions{Current: 3},
		Expires:   testNow.AddDate(0, 0, 30),
		Artifacts: map[string]string{agentName: sum(agent), "zimam-panel-" + v + ".tar.gz": sum(panel)},
	}
	if edit != nil {
		edit(&m)
	}
	data, _ := json.MarshalIndent(m, "", "  ")
	dir := baseURL + "/download/v" + v + "/"
	w.http.files[dir+"manifest.json"] = data
	w.http.files[dir+"manifest.json.sig"] = ed25519.Sign(w.signer, data)
	w.http.files[dir+agentName] = agent
	w.http.files[dir+"zimam-panel-"+v+".tar.gz"] = panel

	var c *release.Channel
	if prev, ok := w.http.files[baseURL+"/latest/download/channel.json"]; ok {
		c, _ = release.VerifyChannel(prev, w.http.files[baseURL+"/latest/download/channel.json.sig"], w.published)
	}
	generated := testNow
	if w.d.Now != nil {
		generated = w.d.Now()
	}
	c, err := c.Add(&m, w.signerID, generated)
	if err != nil {
		w.t.Fatal(err)
	}
	cdata, _ := release.EncodeChannel(c)
	csig := ed25519.Sign(w.signer, cdata)
	// Each release publishes its channel as one of its own assets too, and
	// at the pre-release address; a pre-release is never the latest (R10-D9).
	at := []string{dir, baseURL + "/download/pre-release/"}
	if !strings.Contains(v, "-") {
		at = append(at, baseURL+"/latest/download/")
	}
	for _, at := range at {
		w.http.files[at+"channel.json"] = cdata
		w.http.files[at+"channel.json.sig"] = csig
	}
}

// rotate makes a new key sign everything published from now on (R07-D4).
func (w *world) rotate(id string) ed25519.PublicKey {
	pub, priv, _ := ed25519.GenerateKey(nil)
	w.signer, w.signerID, w.published[id] = priv, id, pub
	return pub
}

func (w *world) state() release.State {
	w.t.Helper()
	st, err := release.LoadState(w.p, "9.9.9")
	if err != nil {
		w.t.Fatal(err)
	}
	return st
}

func (w *world) current() string {
	w.t.Helper()
	target, err := os.Readlink(w.p.PanelCurrent())
	if err != nil {
		w.t.Fatal(err)
	}
	return target
}

// unchanged checks the server still runs 0.7.0 as before the upgrade.
func (w *world) unchanged() {
	w.t.Helper()
	if got := readFile(w.t, w.p.AgentBinary()); got != "agent "+from {
		w.t.Errorf("the agent binary is %q", got)
	}
	if got := w.current(); got != "releases/"+from {
		w.t.Errorf("current is %q", got)
	}
	if st := w.state(); st.Installed.Version != from || st.Floor != from || st.Pending != nil {
		w.t.Errorf("release.json %+v", st)
	}
	if _, err := os.Stat(w.p.AgentBinary() + ".new"); err == nil {
		w.t.Error("zimam-agent.new was left")
	}
}

type fakeTransport struct {
	mu       sync.Mutex
	files    map[string][]byte
	requests []string
}

func (f *fakeTransport) RoundTrip(r *http.Request) (*http.Response, error) {
	f.mu.Lock()
	defer f.mu.Unlock()
	u := r.URL.String()
	f.requests = append(f.requests, u)
	b, ok := f.files[u]
	if !ok {
		return &http.Response{StatusCode: 404, Status: "404 Not Found", Body: io.NopCloser(strings.NewReader("")), Request: r}, nil
	}
	return &http.Response{StatusCode: 200, Status: "200 OK", Body: io.NopCloser(bytes.NewReader(b)), Request: r}, nil
}

// fakeRunner records each command; fail, when set, may fail one (or block
// until its context ends), and seen runs first, to look at the server as
// the command finds it.
type fakeRunner struct {
	mu    sync.Mutex
	calls []sysexec.Cmd
	fail  func(ctx context.Context, c sysexec.Cmd) error
	seen  func(c sysexec.Cmd)
}

func (f *fakeRunner) Run(ctx context.Context, c sysexec.Cmd) (sysexec.Result, error) {
	f.mu.Lock()
	f.calls = append(f.calls, c)
	fail, seen := f.fail, f.seen
	f.mu.Unlock()
	if seen != nil {
		seen(c)
	}
	if fail != nil {
		if err := fail(ctx, c); err != nil {
			return sysexec.Result{ExitCode: 1}, err
		}
	}
	return sysexec.Result{}, nil
}

func argv(c sysexec.Cmd) string { return strings.Join(append([]string{c.Path}, c.Args...), " ") }

func (f *fakeRunner) commands() []string {
	f.mu.Lock()
	defer f.mu.Unlock()
	var out []string
	for _, c := range f.calls {
		out = append(out, argv(c))
	}
	return out
}

func (f *fakeRunner) ran(prefix string) int {
	n := 0
	for _, c := range f.commands() {
		if strings.HasPrefix(c, prefix) {
			n++
		}
	}
	return n
}

func isMigrate(c sysexec.Cmd) bool {
	return c.Path == "/usr/sbin/runuser" && slices.Contains(c.Args, "migrate")
}

// fakeHelper is the helper on a real directory, zimam's home.
type fakeHelper struct {
	root string
}

func (h *fakeHelper) path(name string) string { return filepath.Join(h.root, name) }

func (h *fakeHelper) Mkdir(_ context.Context, _ helper.Account, name string, mode fs.FileMode) error {
	err := os.Mkdir(h.path(name), mode)
	if errors.Is(err, fs.ErrExist) {
		return nil
	}
	return err
}

func (h *fakeHelper) Write(_ context.Context, _ helper.Account, name string, mode fs.FileMode, content io.Reader) error {
	b, err := io.ReadAll(content)
	if err != nil {
		return err
	}
	return os.WriteFile(h.path(name), b, mode)
}

func (h *fakeHelper) Stat(_ context.Context, _ helper.Account, name string) (helper.FileInfo, error) {
	fi, err := os.Lstat(h.path(name))
	if err != nil {
		return helper.FileInfo{}, err
	}
	info := helper.FileInfo{Name: fi.Name(), Size: fi.Size(), Mode: fi.Mode()}
	if fi.Mode()&fs.ModeSymlink != 0 {
		info.Target, _ = os.Readlink(h.path(name))
	}
	return info, nil
}

func (h *fakeHelper) SymlinkSwap(ctx context.Context, _ helper.Account, link, target string) error {
	if err := ctx.Err(); err != nil {
		return err // the real one's process is never started
	}
	tmp := h.path(link) + ".swap"
	os.Remove(tmp)
	if err := os.Symlink(target, tmp); err != nil {
		return err
	}
	return os.Rename(tmp, h.path(link))
}

func (h *fakeHelper) RemoveTree(_ context.Context, _ helper.Account, name string) error {
	return os.RemoveAll(h.path(name))
}

// ExtractTar "unpacks" a tarball as one file, artisan, holding its bytes.
func (h *fakeHelper) ExtractTar(_ context.Context, _ helper.Account, dest string, tarball io.Reader, _ helper.ExtractLimits) error {
	if err := os.MkdirAll(filepath.Join(h.path(dest), "database"), 0o750); err != nil {
		return err
	}
	b, err := io.ReadAll(tarball)
	if err != nil {
		return err
	}
	return os.WriteFile(filepath.Join(h.path(dest), "artisan"), b, 0o640)
}
