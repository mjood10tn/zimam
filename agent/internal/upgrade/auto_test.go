package upgrade

import (
	"context"
	"crypto/ed25519"
	"errors"
	"strings"
	"testing"
	"time"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/audit"
	"github.com/mjood10tn/zimam/agent/internal/config"
)

// fakeJobs is the job manager as automatic patches see it.
type fakeJobs struct {
	submitted []contract.ZimamUpgradeParams
	callers   []audit.Caller
	status    contract.JobState
	message   string
	err       error
}

func (f *fakeJobs) Submit(ctx context.Context, d contract.Descriptor, p contract.Params) (contract.JobID, error) {
	if f.err != nil {
		return "", f.err
	}
	if d.Name != "zimam.upgrade" {
		return "", errors.New("submitted " + d.Name)
	}
	f.submitted = append(f.submitted, *p.(*contract.ZimamUpgradeParams))
	f.callers = append(f.callers, audit.CallerFrom(ctx))
	return "j-auto", nil
}

func (f *fakeJobs) Status(_ context.Context, id contract.JobID) (contract.JobStatusResult, error) {
	status := f.status
	if status == "" {
		status = contract.JobRunning
	}
	return contract.JobStatusResult{Job: id, Command: "zimam.upgrade", Status: status, Message: f.message}, nil
}

type auditLog struct{ entries []audit.Entry }

func (a *auditLog) Write(e audit.Entry) error { a.entries = append(a.entries, e); return nil }

// autoWorld is a world with agent.json holding the automatic patch
// setting ap.
func autoWorld(t *testing.T, ap contract.AutoPatch) (*world, *fakeJobs, *auditLog) {
	t.Helper()
	w := newWorld(t)
	cfg := config.New("panel.example.com", "8.5", "8.5")
	cfg.AutoPatch = &ap
	if err := config.Save(w.p, cfg); err != nil {
		t.Fatal(err)
	}
	w.d.Config = cfg
	return w, &fakeJobs{}, &auditLog{}
}

var onNow = contract.AutoPatch{Enabled: true, WindowStart: "11:30", WindowHours: 2}

func TestRefreshCachesVerifiedChannel(t *testing.T) {
	w, _, _ := autoWorld(t, contract.DefaultAutoPatch)
	before, err := Updates(w.p, w.d.Config, from)
	if err != nil || before.CheckedAt != nil || len(before.Available) != 0 || before.UpdateAvailable != nil {
		t.Fatalf("before any refresh: %+v, %v", before, err)
	}
	w.publish("0.8.0", nil)
	res, err := Refresh(context.Background(), w.d)
	if err != nil {
		t.Fatal(err)
	}
	if res.CheckedAt == nil || !res.CheckedAt.Equal(testNow) || res.Installed != from {
		t.Errorf("result %+v", res)
	}
	if len(res.Available) != 2 || res.Available[0].Version != to || res.Available[1].Version != "0.8.0" {
		t.Errorf("available %+v", res.Available)
	}
	if u := res.UpdateAvailable; u == nil || *u.Newest != "0.8.0" || *u.NewestPatch != to {
		t.Errorf("update_available %+v", u)
	}
	cached, err := Updates(w.p, w.d.Config, from)
	if err != nil || len(cached.Available) != 2 {
		t.Errorf("cached %+v, %v", cached, err)
	}

	// A channel no key signed is refused and leaves the cached one, after
	// one retry (the spike: --clobber replaces an asset non-atomically).
	w.http.files[baseURL+"/latest/download/channel.json.sig"] = make([]byte, ed25519.SignatureSize)
	n := len(w.http.requests)
	if _, err := Refresh(context.Background(), w.d); err == nil {
		t.Fatal("a badly signed channel was accepted")
	}
	if got := len(w.http.requests) - n; got != 4 {
		t.Errorf("%d requests, want 4 (two tries)", got)
	}
	after, _ := Updates(w.p, w.d.Config, from)
	if len(after.Available) != 2 || after.RefreshError == "" || !after.CheckedAt.Equal(testNow) {
		t.Errorf("after a failed refresh: %+v", after)
	}
}

func TestUpdatesOffersRollbackOnlyWithinMinor(t *testing.T) {
	w, _, _ := autoWorld(t, contract.DefaultAutoPatch)
	if res, _ := Updates(w.p, w.d.Config, from); res.RollbackOffered || res.Previous != nil {
		t.Errorf("nothing kept, yet %+v", res)
	}
	if _, err := Run(context.Background(), w.d, to); err != nil {
		t.Fatal(err)
	}
	res, err := Updates(w.p, w.d.Config, to)
	if err != nil || !res.RollbackOffered || *res.Previous != from || res.Installed != to {
		t.Errorf("after an upgrade: %+v, %v", res, err)
	}
}

func TestAutoPatchOnlyWithinMinor(t *testing.T) {
	w, jobs, log := autoWorld(t, onNow)
	w.publish("0.8.0", nil)
	if err := Maintain(context.Background(), w.d, jobs, log); err != nil {
		t.Fatal(err)
	}
	if len(jobs.submitted) != 1 || jobs.submitted[0].Version != to {
		t.Errorf("submitted %+v, want 0.7.1 only", jobs.submitted)
	}

	// With only a newer minor out, nothing is applied.
	w2, jobs2, log2 := autoWorld(t, onNow)
	w2.http.files = map[string][]byte{}
	w2.publish(from, nil)
	w2.publish("0.8.0", nil)
	if err := Maintain(context.Background(), w2.d, jobs2, log2); err != nil {
		t.Fatal(err)
	}
	if len(jobs2.submitted) != 0 {
		t.Errorf("submitted %+v across a minor", jobs2.submitted)
	}
}

func TestAutoPatchOnlyInWindow(t *testing.T) {
	for _, c := range []struct {
		name string
		ap   contract.AutoPatch
		now  time.Time
		want int
	}{
		{"off", contract.AutoPatch{WindowStart: "11:30", WindowHours: 2}, testNow, 0},
		{"before the window", contract.AutoPatch{Enabled: true, WindowStart: "13:00", WindowHours: 2}, testNow, 0},
		{"after the window", contract.AutoPatch{Enabled: true, WindowStart: "09:00", WindowHours: 3}, testNow, 0},
		{"inside", onNow, testNow, 1},
		{"across midnight", contract.AutoPatch{Enabled: true, WindowStart: "23:00", WindowHours: 2}, time.Date(2026, 11, 26, 0, 30, 0, 0, time.UTC), 1},
	} {
		t.Run(c.name, func(t *testing.T) {
			w, jobs, log := autoWorld(t, c.ap)
			w.d.Now = func() time.Time { return c.now }
			if err := Maintain(context.Background(), w.d, jobs, log); err != nil {
				t.Fatal(err)
			}
			if len(jobs.submitted) != c.want {
				t.Errorf("submitted %d, want %d", len(jobs.submitted), c.want)
			}
		})
	}
}

func TestAutoPatchOncePerDay(t *testing.T) {
	w, jobs, log := autoWorld(t, onNow)
	now := testNow
	w.d.Now = func() time.Time { return now }
	for range 3 { // three maintenance runs in one window
		if err := Maintain(context.Background(), w.d, jobs, log); err != nil {
			t.Fatal(err)
		}
		now = now.Add(15 * time.Minute)
	}
	if len(jobs.submitted) != 1 {
		t.Errorf("submitted %d times in one window", len(jobs.submitted))
	}
	// A busy server doesn't use up the window: the next run tries again.
	jobs.status = contract.JobSucceeded
	now = testNow.AddDate(0, 0, 1)
	jobs.err = &contract.AgentError{Code: contract.ErrBusy, Message: "busy"}
	if err := Maintain(context.Background(), w.d, jobs, log); err == nil {
		t.Error("a busy submit wasn't reported")
	}
	jobs.err = nil
	now = now.Add(15 * time.Minute)
	if err := Maintain(context.Background(), w.d, jobs, log); err != nil {
		t.Fatal(err)
	}
	if len(jobs.submitted) != 2 {
		t.Errorf("submitted %d times over two days, want 2", len(jobs.submitted))
	}
}

func TestFailedAutoPatchDisablesIt(t *testing.T) {
	w, jobs, log := autoWorld(t, onNow)
	if err := Maintain(context.Background(), w.d, jobs, log); err != nil {
		t.Fatal(err)
	}
	jobs.status, jobs.message = contract.JobFailed, "upgrade step health: the panel didn't answer"
	w.d.Now = func() time.Time { return testNow.Add(15 * time.Minute) }
	if err := Maintain(context.Background(), w.d, jobs, log); err != nil {
		t.Fatal(err)
	}
	cfg, err := config.Load(w.p)
	if err != nil || cfg.AutoPatchSetting().Enabled {
		t.Errorf("auto_patch after a failed run: %+v, %v", cfg.AutoPatch, err)
	}
	if cfg.AutoPatchSetting().WindowStart != onNow.WindowStart {
		t.Errorf("the window was lost: %+v", cfg.AutoPatch)
	}
	res, _ := Updates(w.p, cfg, from)
	if l := res.LastAutoPatch; l == nil || l.Status != contract.JobFailed || l.Job != "j-auto" || !strings.Contains(l.Message, "health") || l.To != to {
		t.Errorf("last auto patch %+v", l)
	}
	var disabled bool
	for _, e := range log.entries {
		disabled = disabled || (e.Command == "zimam.auto_patch" && e.Actor == "cli:root")
	}
	if !disabled {
		t.Errorf("turning auto_patch off wasn't audited: %+v", log.entries)
	}
}

func TestAutoPatchAuditedAsCLI(t *testing.T) {
	w, jobs, log := autoWorld(t, onNow)
	if err := Maintain(context.Background(), w.d, jobs, log); err != nil {
		t.Fatal(err)
	}
	if len(jobs.callers) != 1 || jobs.callers[0].Actor != "cli:root" {
		t.Errorf("callers %+v, want cli:root", jobs.callers)
	}
}

// Outside a window, maintenance refreshes the channel once a day.
func TestMaintainRefreshesDaily(t *testing.T) {
	w, jobs, log := autoWorld(t, contract.DefaultAutoPatch)
	now := testNow
	w.d.Now = func() time.Time { return now }
	count := func() int {
		n := 0
		for _, r := range w.http.requests {
			if strings.HasSuffix(r, "/channel.json") {
				n++
			}
		}
		return n
	}
	for _, step := range []time.Duration{0, time.Hour, 20 * time.Hour, 4 * time.Hour} {
		now = now.Add(step)
		if err := Maintain(context.Background(), w.d, jobs, log); err != nil {
			t.Fatal(err)
		}
	}
	if got := count(); got != 2 {
		t.Errorf("%d channel downloads over 25 hours, want 2", got)
	}
}

// A replayed older channel is refused and the newer cached one stays.
func TestRefreshRefusesOlderChannel(t *testing.T) {
	w, _, _ := autoWorld(t, contract.DefaultAutoPatch)
	old := map[string][]byte{}
	for _, f := range []string{"channel.json", "channel.json.sig"} {
		old[f] = w.http.files[baseURL+"/latest/download/"+f]
	}
	w.d.Now = func() time.Time { return testNow.Add(time.Hour) }
	w.publish("0.7.2", nil)
	if _, err := Refresh(context.Background(), w.d); err != nil {
		t.Fatal(err)
	}
	for f, b := range old {
		w.http.files[baseURL+"/latest/download/"+f] = b
	}
	if _, err := Refresh(context.Background(), w.d); err == nil || !strings.Contains(err.Error(), "before the one") {
		t.Fatalf("err = %v", err)
	}
	if res, _ := Updates(w.p, w.d.Config, from); len(res.Available) != 2 {
		t.Errorf("available %+v, want the newer channel kept", res.Available)
	}
}

// offered is the versions zimam.updates offers, joined.
func offered(res contract.ZimamUpdatesResult) string {
	var vs []string
	for _, r := range res.Available {
		vs = append(vs, string(r.Version))
	}
	return strings.Join(vs, " ")
}

// R10-D9: a pre-release is offered only to a server that follows the
// pre-release channel, and going back to stable hides it at once, although
// the stable channel it then downloads is older than the one it has.
func TestChannelChoice(t *testing.T) {
	ctx := context.Background()
	w, _, _ := autoWorld(t, contract.DefaultAutoPatch)
	w.d.Now = func() time.Time { return testNow.Add(time.Hour) }
	w.publish("0.8.0-rc.1", nil)
	res, err := Refresh(ctx, w.d)
	if err != nil || offered(res) != to || res.Channel != contract.ChannelStable {
		t.Fatalf("a stable server is offered %q on %q, %v", offered(res), res.Channel, err)
	}

	res, err = SetChannel(ctx, w.d, contract.ChannelPreRelease)
	if err != nil || offered(res) != to+" 0.8.0-rc.1" || res.Channel != contract.ChannelPreRelease {
		t.Fatalf("a pre-release server is offered %q on %q, %v", offered(res), res.Channel, err)
	}
	if u := res.UpdateAvailable; u == nil || *u.Newest != "0.8.0-rc.1" || *u.NewestPatch != to {
		t.Errorf("update_available %+v", u)
	}
	cfg, err := config.Load(w.p)
	if err != nil || cfg.ReleaseChannel() != contract.ChannelPreRelease {
		t.Fatalf("agent.json follows %q, %v", cfg.ReleaseChannel(), err)
	}

	w.d.Config = cfg
	res, err = SetChannel(ctx, w.d, contract.ChannelStable)
	if err != nil || offered(res) != to || res.RefreshError != "" || res.Channel != contract.ChannelStable {
		t.Errorf("back on stable: offered %q on %q, refresh error %q, %v", offered(res), res.Channel, res.RefreshError, err)
	}
}

// The choice stands when its first download fails; the failure is shown, and
// a cached pre-release is hidden all the same.
func TestChannelChoiceStandsWithoutADownload(t *testing.T) {
	ctx := context.Background()
	w, _, _ := autoWorld(t, contract.DefaultAutoPatch)
	w.publish("0.8.0-rc.1", nil)
	if _, err := SetChannel(ctx, w.d, contract.ChannelPreRelease); err != nil {
		t.Fatal(err)
	}
	w.http.files = map[string][]byte{}
	res, err := SetChannel(ctx, w.d, contract.ChannelStable)
	if err != nil || res.Channel != contract.ChannelStable || res.RefreshError == "" || offered(res) != to {
		t.Errorf("offered %q on %q, refresh error %q, %v", offered(res), res.Channel, res.RefreshError, err)
	}
}

// zimam.upgrade goes by the same channel (R10-D9).
func TestUpgradeToAPreRelease(t *testing.T) {
	ctx := context.Background()
	w, _, _ := autoWorld(t, contract.DefaultAutoPatch)
	w.publish("0.8.0-rc.1", nil)
	if _, err := Run(ctx, w.d, "0.8.0-rc.1"); err == nil || !strings.Contains(err.Error(), "pre-release channel") {
		t.Fatalf("on stable: err = %v, want one that names the pre-release channel", err)
	}
	w.d.Config.Channel = contract.ChannelPreRelease
	if res, err := Run(ctx, w.d, "0.8.0-rc.1"); err != nil || res.To != "0.8.0-rc.1" {
		t.Errorf("on pre-release: %+v, %v", res, err)
	}
}
