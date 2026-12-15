package upgrade

import (
	"context"
	"errors"
	"net/http"
	"net/http/httptest"
	"os"
	"slices"
	"strings"
	"testing"
	"time"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/release"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
)

func (w *world) upgrade() (contract.UpgradeResult, error) {
	return Run(context.Background(), w.d, to)
}

func (w *world) mustUpgrade() contract.UpgradeResult {
	w.t.Helper()
	res, err := w.upgrade()
	if err != nil {
		w.t.Fatalf("upgrade: %v\n%s", err, w.logs)
	}
	return res
}

// steps are the "== <step>" lines in the log, in order.
func (w *world) steps() []string {
	var steps []string
	for _, line := range strings.Split(w.logs.String(), "\n") {
		if s, ok := strings.CutPrefix(line, "== "); ok {
			steps = append(steps, s)
		}
	}
	return steps
}

func wantStep(t *testing.T, err error, step string) {
	t.Helper()
	var se *StepError
	if !errors.As(err, &se) || se.Step != step {
		t.Fatalf("err = %v, want a failure of step %s", err, step)
	}
}

func TestUpgradeStepsInOrder(t *testing.T) {
	w := newWorld(t)
	res := w.mustUpgrade()
	if res != (contract.UpgradeResult{From: from, To: to}) {
		t.Fatalf("result %+v", res)
	}
	want := []string{"verify", "download", "stage-panel", "stage-agent", "swap", "repair", "health", "record"}
	if got := w.steps(); !slices.Equal(got, want) {
		t.Fatalf("steps %q, want %q", got, want)
	}
	if got := readFile(t, w.p.AgentBinary()); got != "agent "+to {
		t.Errorf("the agent binary is %q", got)
	}
	if got := w.current(); got != "releases/"+to {
		t.Errorf("current is %q", got)
	}
	st := w.state()
	if st.Installed.Version != to || st.Installed.Panel != to || st.Floor != to || st.Pending != nil ||
		st.Previous == nil || st.Previous.Version != from || st.Installed.ManifestSHA256 == "" {
		t.Errorf("release.json %+v", st)
	}
	cmds := w.run.commands()
	migrate := slices.IndexFunc(cmds, func(c string) bool { return strings.Contains(c, "artisan migrate --force") })
	restart := slices.Index(cmds, "/usr/bin/systemctl restart zimam-agent.service zimam-panel-queue.service")
	repair := slices.Index(cmds, w.p.AgentBinary()+" bootstrap --repair")
	if migrate < 0 || restart < migrate || repair < restart {
		t.Errorf("commands out of order: %q", cmds)
	}
	if !slices.Contains(cmds, "/usr/bin/systemctl reload php8.5-fpm") {
		t.Errorf("the panel's pool wasn't reloaded: %q", cmds)
	}
	// What was downloaded is gone once the upgrade is recorded.
	if _, err := os.Stat(w.p.DownloadsDir() + "/" + to); !errors.Is(err, os.ErrNotExist) {
		t.Errorf("downloads left: %v", err)
	}
}

func TestHashMismatchChangesNothing(t *testing.T) {
	for _, artifact := range []string{"zimam-panel-" + to + ".tar.gz", "zimam-agent-linux-"} {
		w := newWorld(t)
		for url := range w.http.files {
			if strings.Contains(url, "/v"+to+"/"+artifact) {
				w.http.files[url] = append(w.http.files[url], 'x')
			}
		}
		_, err := w.upgrade()
		wantStep(t, err, "download")
		if !strings.Contains(err.Error(), "does not match") {
			t.Errorf("%s: %v", artifact, err)
		}
		w.unchanged()
		if n := len(w.run.commands()); n != 0 {
			t.Errorf("%s: ran %q", artifact, w.run.commands())
		}
	}
}

func TestMigrateFailureLeavesOldPanel(t *testing.T) {
	w := newWorld(t)
	w.run.fail = func(_ context.Context, c sysexec.Cmd) error {
		if isMigrate(c) {
			return &sysexec.ExitError{Path: c.Path, Code: 1, Stderr: []byte("SQLSTATE: no such table")}
		}
		return nil
	}
	_, err := w.upgrade()
	wantStep(t, err, "stage-panel")
	w.unchanged()
	if n := w.run.ran("/usr/bin/systemctl"); n != 0 {
		t.Errorf("something was restarted: %q", w.run.commands())
	}
}

// A release whose migration outlasts its time (a big metric_samples table)
// is stopped, and the old panel stays live.
func TestMigrateTimeoutLeavesOldPanel(t *testing.T) {
	w := newWorld(t)
	w.d.MigrateTimeout = 50 * time.Millisecond
	w.run.fail = func(ctx context.Context, c sysexec.Cmd) error {
		if isMigrate(c) {
			<-ctx.Done()
			return ctx.Err()
		}
		return nil
	}
	_, err := w.upgrade()
	wantStep(t, err, "stage-panel")
	if !errors.Is(err, context.DeadlineExceeded) {
		t.Errorf("err = %v, want the timeout", err)
	}
	w.unchanged()
}

func TestHealthFailureSwapsBothBack(t *testing.T) {
	w := newWorld(t)
	w.health = func(context.Context, string) error { return errors.New("GET /up: 500") }
	_, err := w.upgrade()
	wantStep(t, err, "health")
	if !strings.Contains(err.Error(), "GET /up: 500") {
		t.Errorf("the reason is lost: %v", err)
	}
	w.unchanged()
	if n := w.run.ran("/usr/bin/systemctl restart zimam-agent.service zimam-panel-queue.service"); n != 2 {
		t.Errorf("restarted %d times, want after the swap and after the swap back", n)
	}
	if !strings.Contains(w.logs.String(), "Swapping back to "+from) {
		t.Errorf("the log doesn't say it swapped back:\n%s", w.logs)
	}
}

// The new agent converges the server: the repair runs the binary now at
// /usr/local/sbin/zimam-agent, which is the new one.
func TestRepairRunsWithNewBinary(t *testing.T) {
	w := newWorld(t)
	var binary string
	w.run.seen = func(c sysexec.Cmd) {
		if c.Path == w.p.AgentBinary() {
			binary = readFile(t, w.p.AgentBinary())
		}
	}
	w.mustUpgrade()
	if binary != "agent "+to {
		t.Fatalf("the repair ran %q", binary)
	}
}

func TestOldBinaryKept(t *testing.T) {
	w := newWorld(t)
	w.mustUpgrade()
	kept := w.p.AgentKept(from)
	if got := readFile(t, kept); got != "agent "+from {
		t.Fatalf("kept %q", got)
	}
	fi, _ := os.Stat(kept)
	dir, _ := os.Stat(w.p.AgentKeepDir())
	if fi.Mode().Perm() != 0o755 || dir.Mode().Perm() != 0o700 {
		t.Errorf("kept binary %v in %v", fi.Mode(), dir.Mode())
	}
	// One previous version only (OQ7): the next upgrade keeps 0.7.1 alone.
	w.publish("0.7.2", nil)
	w.d.Running = to
	if _, err := Run(context.Background(), w.d, "0.7.2"); err != nil {
		t.Fatal(err)
	}
	entries, _ := os.ReadDir(w.p.AgentKeepDir())
	if len(entries) != 1 || entries[0].Name() != "zimam-agent-"+to {
		t.Errorf("kept %v, want zimam-agent-%s alone", entries, to)
	}
}

func TestUpgradeRefusals(t *testing.T) {
	for name, tc := range map[string]struct {
		setup func(w *world)
		to    contract.ReleaseVersion
		want  string
	}{
		"same version": {nil, from, "already"},
		"older":        {func(w *world) {}, "0.6.0", "older"},
		"unlisted":     {nil, "0.7.9", "isn't in the signed channel"},
		"floor": {func(w *world) {
			st := w.state()
			st.Floor = "0.7.2"
			st.Save(w.p)
		}, to, "older than 0.7.2"},
		"min_upgrade_from": {func(w *world) {
			w.publish("0.8.0", func(m *release.Manifest) { m.MinUpgradeFrom = "0.7.1" })
		}, "0.8.0", "needs 0.7.1"},
		"expired": {func(w *world) {
			w.publish("0.8.0", func(m *release.Manifest) { m.Expires = testNow.Add(-time.Hour) })
		}, "0.8.0", "expired"},
	} {
		t.Run(name, func(t *testing.T) {
			w := newWorld(t)
			if tc.setup != nil {
				tc.setup(w)
			}
			_, err := Run(context.Background(), w.d, tc.to)
			wantStep(t, err, "verify")
			if !strings.Contains(err.Error(), tc.want) {
				t.Fatalf("err = %v, want %q", err, tc.want)
			}
			if name != "floor" {
				w.unchanged()
			}
			if n := len(w.run.commands()); n != 0 {
				t.Errorf("ran %q", w.run.commands())
			}
		})
	}
}

func TestBadChannelSignatureRefused(t *testing.T) {
	w := newWorld(t)
	// The latest channel, and the release's own one the upgrade falls back to.
	for _, sig := range []string{baseURL + "/latest/download/channel.json.sig", baseURL + "/download/v" + to + "/channel.json.sig"} {
		w.http.files[sig] = append([]byte{}, w.http.files[sig]...)
		w.http.files[sig][0] ^= 1
	}
	_, err := w.upgrade()
	wantStep(t, err, "verify")
	if !errors.Is(err, release.ErrBadChannelSignature) {
		t.Fatalf("err = %v", err)
	}
	w.unchanged()
}

// Power was lost after the agent was swapped and before the panel was:
// release.json still says pending. The next start puts 0.7.0 back.
func TestInterruptedSwapRecoveredOnStart(t *testing.T) {
	w := newWorld(t)
	if err := os.MkdirAll(w.p.AgentKeepDir(), 0o700); err != nil {
		t.Fatal(err)
	}
	writeFile(t, w.p.AgentKept(from), "agent "+from, 0o755)
	writeFile(t, w.p.AgentBinary(), "agent "+to, 0o755)
	st := w.state()
	st.Pending = &release.Pending{From: st.Installed, To: to}
	if err := st.Save(w.p); err != nil {
		t.Fatal(err)
	}
	recovered, err := Recover(context.Background(), w.d)
	if err != nil || !recovered {
		t.Fatalf("Recover = %v, %v", recovered, err)
	}
	w.unchanged()
	if n := w.run.ran("/usr/bin/systemctl restart --no-block zimam-agent.service zimam-panel-queue.service"); n != 1 {
		t.Errorf("commands %q", w.run.commands())
	}
	// Nothing pending: nothing to do.
	if recovered, err := Recover(context.Background(), w.d); err != nil || recovered {
		t.Fatalf("second Recover = %v, %v", recovered, err)
	}
}

// While an upgrade runs (it holds the upgrade lock), its own restart of the
// agent must not undo it.
func TestRecoverLeavesARunningUpgrade(t *testing.T) {
	w := newWorld(t)
	st := w.state()
	st.Pending = &release.Pending{From: st.Installed, To: to}
	st.Save(w.p)
	unlock, err := sysexec.Lock(context.Background(), w.p.UpgradeLock())
	if err != nil {
		t.Fatal(err)
	}
	defer unlock()
	if recovered, err := Recover(context.Background(), w.d); err != nil || recovered {
		t.Fatalf("Recover during an upgrade = %v, %v", recovered, err)
	}
	if w.state().Pending == nil {
		t.Fatal("Recover cleared the pending swap of a running upgrade")
	}
}

// R07-D4: once a release signed by a new key is out, a server that carries
// only the old key can't read the newest channel; it still reaches the
// bridge release, signed by the old key, through that release's own channel,
// and refuses the one signed by the new key.
func TestUpgradeAcrossKeyRotation(t *testing.T) {
	w := newWorld(t)
	w.rotate("next")
	w.publish("0.7.2", func(m *release.Manifest) { m.MinUpgradeFrom = to })

	if _, err := Run(context.Background(), w.d, "0.7.2"); err == nil {
		t.Fatal("an agent without the new key upgraded to a release it signed")
	}
	w.unchanged()
	res, err := Run(context.Background(), w.d, to)
	if err != nil {
		t.Fatalf("the bridge release: %v\n%s", err, w.logs)
	}
	if res.From != from || res.To != to {
		t.Errorf("result %+v", res)
	}
}

// A release server may not send the agent on to plain http.
func TestDownloadRefusesHTTPRedirect(t *testing.T) {
	w := newWorld(t)
	plainHits := 0
	plain := httptest.NewServer(http.HandlerFunc(func(rw http.ResponseWriter, r *http.Request) { plainHits++ }))
	t.Cleanup(plain.Close)
	srv := httptest.NewTLSServer(http.RedirectHandler(plain.URL, http.StatusFound))
	t.Cleanup(srv.Close)
	w.d.HTTP = srv.Client()
	w.d.BaseURL = srv.URL
	_, err := w.upgrade()
	if err == nil || !strings.Contains(err.Error(), "not https") {
		t.Fatalf("err = %v, want a refused redirect", err)
	}
	if plainHits != 0 {
		t.Errorf("the http server was asked %d times", plainHits)
	}
	w.unchanged()
}
