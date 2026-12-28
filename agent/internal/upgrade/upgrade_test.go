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

// endsInRepair is the context of a job that ends while the repair waits, as
// one does for a busy site: it is stopped then, or its time runs out. As with
// a real process, no command runs once its own context has ended.
func (w *world) endsInRepair(stopped bool) (context.Context, context.CancelFunc) {
	ctx, cancel := context.WithTimeout(context.Background(), swapBackTime+time.Second)
	w.run.fail = func(ctx context.Context, c sysexec.Cmd) error {
		if c.Path == w.p.AgentBinary() {
			if stopped {
				cancel()
			}
			<-ctx.Done()
		}
		return ctx.Err()
	}
	return ctx, cancel
}

// A job that ends during the repair still swaps back completely: the steps
// end early enough, and the swap back doesn't stop with the job.
func TestUpgradeSwapsBackWhenItsJobEnds(t *testing.T) {
	for _, stopped := range []bool{false, true} {
		w := newWorld(t)
		ctx, cancel := w.endsInRepair(stopped)
		defer cancel()
		_, err := Run(ctx, w.d, to)
		wantStep(t, err, "repair")
		if strings.Contains(err.Error(), "swapping back") {
			t.Errorf("stopped %v: %v", stopped, err)
		}
		w.unchanged()
		if got := w.run.commands(); !strings.HasPrefix(got[len(got)-1], "/usr/bin/systemctl reload php") {
			t.Errorf("stopped %v: the panel wasn't reloaded last: %q", stopped, got)
		}
	}
}

// unsavable makes release.json impossible to save once the release is
// healthy, as root too: its directory is gone until back is called. Before
// that, the repair records the new release, as bootstrap's release-state
// step does.
func (w *world) unsavable() (back func()) {
	w.t.Helper()
	dir := w.p.StateDir()
	w.run.seen = func(c sysexec.Cmd) {
		if c.Path == w.p.AgentBinary() {
			st := w.state()
			st.Record(&release.Manifest{Version: to}, "sha256:01")
			if err := st.Save(w.p); err != nil {
				w.t.Error(err)
			}
		}
	}
	w.health = func(context.Context, string) error { return os.Rename(dir, dir+".gone") }
	return func() {
		if err := os.Rename(dir+".gone", dir); err != nil {
			w.t.Error(err)
		}
	}
}

func TestRecordFailureSwapsBack(t *testing.T) {
	w := newWorld(t)
	back := w.unsavable()
	repair, restarts := w.run.seen, 0
	w.run.seen = func(c sysexec.Cmd) {
		repair(c)
		if c.Args[0] == "restart" {
			if restarts++; restarts == 2 {
				back() // the swap back can save again
			}
		}
	}
	_, err := w.upgrade()
	wantStep(t, err, "record")
	w.unchanged()
	if st := w.state(); st.Previous != nil {
		t.Errorf("previous is %+v after a failed upgrade", st.Previous)
	}
	if !strings.Contains(w.logs.String(), "Swapping back to "+from) {
		t.Errorf("the log doesn't say it swapped back to %s:\n%s", from, w.logs)
	}
}

// Neither record nor the swap back could save: the old release is live, and
// release.json still says pending, so the next start finishes the job.
func TestRecordAndSwapBackSaveFailure(t *testing.T) {
	w := newWorld(t)
	back := w.unsavable()
	_, err := w.upgrade()
	wantStep(t, err, "record")
	if !strings.Contains(err.Error(), "swapping back to "+from+" also failed") {
		t.Errorf("err = %v, want it to say the swap back failed too", err)
	}
	back()
	if got := readFile(t, w.p.AgentBinary()); got != "agent "+from || w.current() != "releases/"+from {
		t.Errorf("the agent is %q and current is %q, want %s live", got, w.current(), from)
	}
	if st := w.state(); st.Pending == nil || st.Pending.From.Version != from {
		t.Fatalf("release.json %+v, want the swap still pending", st)
	}
	if recovered, err := Recover(context.Background(), w.d); err != nil || !recovered {
		t.Fatalf("Recover = %v, %v", recovered, err)
	}
	// The repair had recorded the new release: nothing of it may stay as the
	// one to roll back to.
	if st := w.state(); st.Installed.Version != from || st.Previous != nil || st.Pending != nil {
		t.Errorf("release.json after Recover %+v", st)
	}
}

// An old agent binary that can't be deleted doesn't fail an upgrade that is
// installed and recorded.
func TestPruneFailureIsOnlyLogged(t *testing.T) {
	w := newWorld(t)
	stuck := w.p.AgentKept("0.6.4")
	if err := os.MkdirAll(stuck+"/full", 0o700); err != nil { // a directory with something in it
		t.Fatal(err)
	}
	w.mustUpgrade()
	if st := w.state(); st.Installed.Version != to || st.Pending != nil {
		t.Errorf("release.json %+v", st)
	}
	if !strings.Contains(w.logs.String(), stuck) {
		t.Errorf("the log doesn't name %s:\n%s", stuck, w.logs)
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

// interrupted is a world where power was lost after the agent was swapped
// and before the panel was: release.json still says pending.
func interrupted(t *testing.T) *world {
	t.Helper()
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
	return w
}

// The next start puts 0.7.0 back.
func TestInterruptedSwapRecoveredOnStart(t *testing.T) {
	w := interrupted(t)
	recovered, err := Recover(context.Background(), w.d)
	if err != nil || !recovered {
		t.Fatalf("Recover = %v, %v", recovered, err)
	}
	w.unchanged()
	if n := w.run.ran("/usr/bin/systemctl restart --no-block zimam-agent.service"); n != 1 {
		t.Errorf("commands %q", w.run.commands())
	}
	// Nothing pending: nothing to do.
	if recovered, err := Recover(context.Background(), w.d); err != nil || recovered {
		t.Fatalf("second Recover = %v, %v", recovered, err)
	}
}

const (
	reloadPHP    = "/usr/bin/systemctl reload php8.5-fpm"
	restartQueue = "/usr/bin/systemctl restart --no-block zimam-panel-queue.service"
	restartAgent = "/usr/bin/systemctl restart --no-block zimam-agent.service"
)

// Recover's restart stops the agent that runs it, and this systemctl with it,
// so the agent comes last: by then release.json is saved, the panel's pool is
// reloaded and the queue worker's restart is queued. Otherwise each start
// would find the swap pending and restart again.
func TestRecoverRestartsTheAgentLast(t *testing.T) {
	w := interrupted(t)
	ctx, stop := context.WithCancel(context.Background())
	w.run.seen = func(c sysexec.Cmd) {
		if c.Args[0] == "restart" && w.state().Pending != nil {
			t.Errorf("%s runs before release.json is saved", argv(c))
		}
	}
	killed := false
	w.run.fail = func(ctx context.Context, c sysexec.Cmd) error {
		if c.Args[0] == "restart" && slices.Contains(c.Args, "zimam-agent.service") && !killed {
			killed = true
			stop()
			return errors.New("signal: terminated")
		}
		return ctx.Err()
	}
	if recovered, err := Recover(ctx, w.d); err != nil || !recovered {
		t.Errorf("Recover = %v, %v", recovered, err)
	}
	if got, want := w.run.commands(), []string{reloadPHP, restartQueue, restartAgent, restartAgent}; !slices.Equal(got, want) {
		t.Errorf("commands %q, want %q", got, want)
	}
	if st := w.state(); st.Pending != nil {
		t.Errorf("still pending: %+v", st)
	}
}

// A systemctl that hangs can't block Recover: every try, the second ones
// too, has its own 30 s.
func TestRecoverBoundsEverySystemctl(t *testing.T) {
	w := interrupted(t)
	last := map[string]time.Time{}
	w.run.fail = func(ctx context.Context, c sysexec.Cmd) error {
		deadline, ok := ctx.Deadline()
		if left := time.Until(deadline); !ok || left > 30*time.Second || left < 20*time.Second {
			t.Errorf("%s: deadline %v in %v, want 30s", argv(c), ok, left)
		}
		if !deadline.After(last[argv(c)]) {
			t.Errorf("%s: the second try shares the first one's deadline", argv(c))
		}
		last[argv(c)] = deadline
		if w.run.ran(argv(c)) == 1 {
			return context.DeadlineExceeded
		}
		return nil
	}
	if recovered, err := Recover(context.Background(), w.d); err != nil || !recovered {
		t.Errorf("Recover = %v, %v", recovered, err)
	}
	if got, want := w.run.commands(), []string{reloadPHP, restartQueue, restartQueue, restartAgent, restartAgent}; !slices.Equal(got, want) {
		t.Errorf("commands %q, want %q", got, want)
	}
}

// Maintenance is stopped while it recovers, with the newer agent still
// running. Before release.json is saved the swap stays pending; after it,
// the restarts are queued all the same.
func TestRecoverStoppedHalfway(t *testing.T) {
	for at, want := range map[string]struct {
		pending  bool
		commands []string
	}{
		reloadPHP:    {true, []string{reloadPHP}},
		restartQueue: {false, []string{reloadPHP, restartQueue, restartQueue, restartAgent}},
	} {
		t.Run(at, func(t *testing.T) {
			w := interrupted(t)
			ctx, stop := context.WithCancel(context.Background())
			w.run.fail = func(ctx context.Context, c sysexec.Cmd) error {
				if argv(c) == at && w.run.ran(at) == 1 {
					stop()
					return errors.New("signal: terminated")
				}
				return ctx.Err()
			}
			recovered, err := Recover(ctx, w.d)
			if recovered == want.pending || (err != nil) != want.pending {
				t.Errorf("Recover = %v, %v", recovered, err)
			}
			if got := w.run.commands(); !slices.Equal(got, want.commands) {
				t.Errorf("commands %q, want %q", got, want.commands)
			}
			if st := w.state(); (st.Pending != nil) != want.pending {
				t.Errorf("release.json %+v, want pending %v", st, want.pending)
			}
		})
	}
}

// A unit couldn't be restarted, so it still runs the newer release: the swap
// stays pending for the next maintenance run. The agent isn't restarted after
// the queue worker failed: it would find the swap pending and start over.
func TestRecoverWithoutRestartStaysPending(t *testing.T) {
	for _, unit := range []string{restartQueue, restartAgent} {
		w := interrupted(t)
		w.run.fail = func(_ context.Context, c sysexec.Cmd) error {
			if argv(c) == unit {
				return errors.New("systemd doesn't answer")
			}
			return nil
		}
		if recovered, err := Recover(context.Background(), w.d); err == nil || recovered {
			t.Errorf("%s fails: Recover = %v, %v, want the failure", unit, recovered, err)
		}
		if st := w.state(); st.Pending == nil {
			t.Errorf("%s fails: the swap isn't pending any more", unit)
		}
		if unit == restartQueue && w.run.ran(restartAgent) != 0 {
			t.Errorf("the agent was restarted: %q", w.run.commands())
		}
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

// The log promises a rollback only where rollback.verify would run one.
func TestUpgradeLogSaysWhetherARollbackIsOffered(t *testing.T) {
	for target, want := range map[contract.ReleaseVersion]string{
		to:      "Release " + to + " installed; " + from + " is kept for a rollback\n",
		"0.8.0": "Release 0.8.0 installed; " + from + " is kept, but a rollback to it isn't offered because it is from an older minor release\n",
	} {
		w := newWorld(t)
		w.publish("0.8.0", nil)
		if _, err := Run(context.Background(), w.d, target); err != nil {
			t.Fatalf("%s: %v\n%s", target, err, w.logs)
		}
		if !strings.Contains(w.logs.String(), want) {
			t.Errorf("%s: the log doesn't say %q:\n%s", target, want, w.logs)
		}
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

// The precheck runs under the upgrade lock: what it refuses changes nothing.
func TestPrecheckRunsUnderTheLock(t *testing.T) {
	refused := &contract.AgentError{Code: contract.ErrConflict, Message: "A panel restore didn't finish"}
	for name, tc := range map[string]struct {
		world func(*testing.T) *world
		do    func(*world) (contract.UpgradeResult, error)
	}{
		"upgrade":  {newWorld, (*world).upgrade},
		"rollback": {upgraded, (*world).rollback},
	} {
		t.Run(name, func(t *testing.T) {
			w := tc.world(t)
			w.d.Precheck = func() error {
				if unlock, ok, err := sysexec.TryLock(w.p.UpgradeLock()); err != nil || ok {
					if ok {
						unlock()
					}
					t.Errorf("TryLock = %v, %v; want the lock already held", ok, err)
				}
				return refused
			}
			if _, err := tc.do(w); !errors.Is(err, refused) {
				t.Fatalf("err = %v, want the precheck's refusal", err)
			}
			if n := len(w.run.commands()); n != 0 || strings.Contains(w.logs.String(), "== ") {
				t.Errorf("ran %q, logged %q; want nothing", w.run.commands(), w.logs.String())
			}
		})
	}
}
