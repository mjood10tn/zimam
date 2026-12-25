package maintenance

import (
	"context"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"sync"
	"testing"
	"time"

	"github.com/mjood10tn/zimam/agent/internal/paths"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
)

// writeRules plants rules files in logrotate.d, standing in for bootstrap's
// and the sites' own.
func writeRules(t *testing.T, p paths.Paths, names ...string) {
	t.Helper()
	if err := os.MkdirAll(p.LogrotateDir(), 0o755); err != nil {
		t.Fatal(err)
	}
	for _, n := range names {
		if err := os.WriteFile(filepath.Join(p.LogrotateDir(), n), []byte("# rules\n"), 0o644); err != nil {
			t.Fatal(err)
		}
	}
}

// rotateRunner answers each logrotate run by the rules file it was given:
// a file in block waits for its context to end, one in fail exits 1.
type rotateRunner struct {
	mu    sync.Mutex
	calls []sysexec.Cmd
	block map[string]bool
	fail  map[string]bool
}

func (r *rotateRunner) Run(ctx context.Context, c sysexec.Cmd) (sysexec.Result, error) {
	r.mu.Lock()
	r.calls = append(r.calls, c)
	r.mu.Unlock()
	if r.block[c.Args[len(c.Args)-1]] {
		<-ctx.Done()
		return sysexec.Result{}, ctx.Err()
	}
	if r.fail[c.Args[len(c.Args)-1]] {
		return sysexec.Result{ExitCode: 1}, &sysexec.ExitError{Path: c.Path, Code: 1, Stderr: []byte("error: stat failed: Permission denied")}
	}
	return sysexec.Result{}, nil
}

func (r *rotateRunner) files() []string {
	var out []string
	for _, c := range r.calls {
		out = append(out, c.Args[len(c.Args)-1])
	}
	return out
}

func rotateDeps(t *testing.T, run sysexec.Runner) sysexec.Deps {
	t.Helper()
	p := paths.Paths{Root: t.TempDir()}
	writeRules(t, p, "zimam-own.conf", "site-b.conf", "site-a.conf", "other.conf")
	return sysexec.Deps{Paths: p, Run: run, Logf: t.Logf, Now: func() time.Time { return testNow }}
}

func TestRotateEachRunsOneLogrotatePerFile(t *testing.T) {
	r := &rotateRunner{}
	d := rotateDeps(t, r)
	timedOut, err := rotateEach(context.Background(), d, time.Minute)
	if err != nil || len(timedOut) != 0 {
		t.Fatalf("rotateEach = %v, %v", timedOut, err)
	}
	dir := d.Paths.LogrotateDir()
	want := []string{filepath.Join(dir, "zimam-own.conf"), filepath.Join(dir, "site-a.conf"), filepath.Join(dir, "site-b.conf")}
	if got := r.files(); !slices.Equal(got, want) {
		t.Errorf("ran logrotate over %q, want %q", got, want)
	}
	for _, c := range r.calls {
		if c.Path != logrotate || !c.KillGroup {
			t.Errorf("call %+v: want %s killing its whole group", c, logrotate)
		}
	}
}

// A site's user chooses its logs' names, and logrotate keeps every name for a
// year, so no site's names may stand in a file another run reads.
func TestRotateEachGivesASiteItsOwnState(t *testing.T) {
	r := &rotateRunner{}
	d := rotateDeps(t, r)
	if _, err := rotateEach(context.Background(), d, time.Minute); err != nil {
		t.Fatal(err)
	}
	p := d.Paths
	want := []string{p.LogrotateState(), p.SiteLogrotateState("a"), p.SiteLogrotateState("b")}
	if len(r.calls) != len(want) {
		t.Fatalf("%d runs, want %d", len(r.calls), len(want))
	}
	for i, c := range r.calls {
		if len(c.Args) != 3 || c.Args[0] != "--state" || c.Args[1] != want[i] {
			t.Errorf("args %q, want --state %s <file>", c.Args, want[i])
		}
	}
}

// A state file over the limit goes before its run, and one at the limit stays.
func TestRotateEachDropsAnOversizedState(t *testing.T) {
	d := rotateDeps(t, &rotateRunner{})
	over, at := d.Paths.SiteLogrotateState("a"), d.Paths.SiteLogrotateState("b")
	for file, size := range map[string]int64{over: maxRotationState + 1, at: maxRotationState} {
		if err := os.MkdirAll(filepath.Dir(file), 0o755); err != nil {
			t.Fatal(err)
		}
		if err := os.WriteFile(file, nil, 0o640); err != nil {
			t.Fatal(err)
		}
		if err := os.Truncate(file, size); err != nil {
			t.Fatal(err)
		}
	}
	if _, err := rotateEach(context.Background(), d, time.Minute); err != nil {
		t.Fatal(err)
	}
	if _, err := os.Stat(over); !errors.Is(err, os.ErrNotExist) {
		t.Errorf("the state over the limit is still there: %v", err)
	}
	if _, err := os.Stat(at); err != nil {
		t.Errorf("the state at the limit is gone: %v", err)
	}
}

func TestRotateTimeoutMovesOnToNextSite(t *testing.T) {
	d := rotateDeps(t, nil)
	a := filepath.Join(d.Paths.LogrotateDir(), "site-a.conf")
	r := &rotateRunner{block: map[string]bool{a: true}}
	d.Run = r
	var logs []string
	d.Logf = func(f string, args ...any) { logs = append(logs, strings.TrimSpace(fmt.Sprintf(f, args...))) }
	timedOut, err := rotateEach(context.Background(), d, 100*time.Millisecond)
	if err != nil {
		t.Fatalf("rotateEach: %v", err)
	}
	if !slices.Equal(timedOut, []string{a}) {
		t.Errorf("timedOut = %q, want [%s]", timedOut, a)
	}
	b := filepath.Join(d.Paths.LogrotateDir(), "site-b.conf")
	if got := r.files(); got[len(got)-1] != b {
		t.Errorf("ran %q, want site-b.conf to run after site-a.conf timed out", got)
	}
	want := "Rotating " + a + " took longer than 100ms; the next file continues"
	if !slices.Contains(logs, want) {
		t.Errorf("logged %q, want %q", logs, want)
	}
}

func TestRotateEachStopsWhenTheRunIsCancelled(t *testing.T) {
	r := &rotateRunner{}
	d := rotateDeps(t, r)
	ctx, cancel := context.WithCancel(context.Background())
	cancel()
	timedOut, err := rotateEach(ctx, d, time.Minute)
	if !errors.Is(err, context.Canceled) || len(timedOut) != 0 || len(r.calls) != 0 {
		t.Errorf("rotateEach = %v, %v after %d runs; want it to stop at once", timedOut, err, len(r.calls))
	}
}

// A site's user can make logrotate fail over its own logs, so that is logged
// and doesn't fail the run. Zimam's own rules failing does.
func TestRotateFailureOfASiteIsOnlyLogged(t *testing.T) {
	d := rotateDeps(t, nil)
	var logs []string
	d.Logf = func(f string, args ...any) { logs = append(logs, fmt.Sprintf(f, args...)) }
	a := filepath.Join(d.Paths.LogrotateDir(), "site-a.conf")
	r := &rotateRunner{fail: map[string]bool{a: true}}
	d.Run = r
	if _, err := rotateEach(context.Background(), d, time.Minute); err != nil {
		t.Errorf("rotateEach = %v, want site a's failure only logged", err)
	}
	if len(r.calls) != 3 {
		t.Errorf("ran logrotate over %q, want all three files", r.files())
	}
	if containing(logs, "Rotating logs over "+a) != 1 || containing(logs, "Permission denied") != 1 {
		t.Errorf("logged %q, want site a's failure with its reason", logs)
	}

	own := d.Paths.OwnLogrotateConf()
	d.Run = &rotateRunner{fail: map[string]bool{own: true}}
	if _, err := rotateEach(context.Background(), d, time.Minute); err == nil || !strings.Contains(err.Error(), own) {
		t.Errorf("rotateEach = %v, want the failure of Zimam's own rules", err)
	}
}

// Sites whose logs take long can use up the whole step. That is logged as
// well; running out of time before Zimam's own rules is an error.
func TestRotateStepOutOfTimeOverSites(t *testing.T) {
	d := rotateDeps(t, nil)
	var logs []string
	d.Logf = func(f string, args ...any) { logs = append(logs, fmt.Sprintf(f, args...)) }
	a := filepath.Join(d.Paths.LogrotateDir(), "site-a.conf")
	r := &rotateRunner{block: map[string]bool{a: true}}
	d.Run = r
	ctx, cancel := context.WithTimeout(context.Background(), 200*time.Millisecond)
	defer cancel()
	if _, err := rotateEach(ctx, d, time.Minute); err != nil {
		t.Errorf("rotateEach = %v, want the step's end only logged", err)
	}
	if got := r.files(); len(got) != 2 || containing(logs, "context deadline exceeded") == 0 {
		t.Errorf("ran %q and logged %q; want it to stop after site a and say why", got, logs)
	}
	if _, err := rotateEach(ctx, d, time.Minute); !errors.Is(err, context.DeadlineExceeded) {
		t.Errorf("rotateEach with no time left = %v, want an error", err)
	}
}
