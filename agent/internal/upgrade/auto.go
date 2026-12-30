package upgrade

import (
	"cmp"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io/fs"
	"log"
	"os"
	"strconv"
	"time"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/audit"
	"github.com/mjood10tn/zimam/agent/internal/config"
	"github.com/mjood10tn/zimam/agent/internal/configtx"
	"github.com/mjood10tn/zimam/agent/internal/paths"
	"github.com/mjood10tn/zimam/agent/internal/release"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
)

// retryWait is how long a reader waits before its one retry: GitHub's
// --clobber deletes an asset before uploading its replacement, so a
// re-signed manifest or channel can be missing or mismatched for a moment
// (Task 1's spike).
var retryWait = 30 * time.Second

// retryOnce runs f, and once more after retryWait if it failed.
func retryOnce[T any](ctx context.Context, logf func(string, ...any), f func() (T, error)) (T, error) {
	v, err := f()
	if err == nil {
		return v, nil
	}
	logf("%v; trying once more in %s", err, retryWait)
	select {
	case <-ctx.Done():
		return v, err
	case <-time.After(retryWait):
	}
	return f()
}

// channelCache is channel.json under /var/lib/zimam (R07-D6): the last
// verified channel, when it was downloaded, and the last try's failure.
// Follows is the release channel it was downloaded for (R10-D9), none in a
// cache from before v1.0.0, which is stable's.
type channelCache struct {
	AttemptedAt time.Time        `json:"attempted_at"`
	CheckedAt   *time.Time       `json:"checked_at"`
	Error       string           `json:"error,omitempty"`
	Channel     *release.Channel `json:"channel"`

	Follows contract.ReleaseChannel `json:"follows,omitempty"`
}

// autoPatchState is auto-patch.json: the start of the last window
// maintenance used, so a window applies at most one patch (once a day), and
// the last automatic patch.
type autoPatchState struct {
	Window time.Time              `json:"window"`
	Last   *contract.AutoPatchRun `json:"last,omitempty"`
}

// readJSON reads a root state file; a missing one leaves v as it is.
func readJSON(path string, v any) error {
	data, err := os.ReadFile(path)
	if errors.Is(err, fs.ErrNotExist) {
		return nil
	}
	if err != nil {
		return err
	}
	if err := json.Unmarshal(data, v); err != nil {
		return fmt.Errorf("%s: %w", path, err)
	}
	return nil
}

// writeJSON writes a root state file, 0600, atomically.
func writeJSON(path string, v any) error {
	data, err := json.MarshalIndent(v, "", "  ")
	if err != nil {
		return err
	}
	noTest := func(context.Context) error { return nil }
	return configtx.Apply(context.Background(), []configtx.Change{configtx.RootFile(path, append(data, '\n'), 0o600)}, noTest)
}

// Refresh downloads and verifies the signed channel and caches it
// (zimam.refresh_updates, and maintenance daily). A failure keeps the last
// verified channel and records why.
func Refresh(ctx context.Context, d Deps) (contract.ZimamUpdatesResult, error) {
	var c channelCache
	if err := readJSON(d.Paths.ChannelCache(), &c); err != nil {
		d.Logf("Starting a new channel cache: %v", err)
		c = channelCache{}
	}
	u := &run{Deps: d}
	channel, err := u.fetchChannel(ctx)
	// A replayed older channel would hide newer releases (it can never
	// install an older one: the floor): keep the newer one cached. The two
	// release channels are each as old as their own last release.
	follows := d.Config.ReleaseChannel()
	if err == nil && c.Channel != nil && cmp.Or(c.Follows, contract.ChannelStable) == follows && channel.Generated.Before(c.Channel.Generated) {
		err = fmt.Errorf("the release channel served was generated %s, before the one this server has (%s)", channel.Generated.Format(time.RFC3339), c.Channel.Generated.Format(time.RFC3339))
	}
	now := d.Now().UTC()
	c.AttemptedAt, c.Error = now, ""
	if errors.Is(err, release.ErrBadChannelSignature) {
		// R07-D4: after a rotation, an agent that missed the bridge release
		// can't read the newest channel; it upgrades to that release first.
		err = fmt.Errorf("%w: if the release key rotated, upgrade to the release that introduced the new key first (zimam-agent upgrade <version>; its release notes name it)", err)
	}
	if err != nil {
		c.Error = err.Error()
	} else {
		c.CheckedAt, c.Channel, c.Follows = &now, channel, follows
		d.Logf("The signed %s channel lists %d releases", follows, len(channel.Releases))
	}
	if werr := writeJSON(d.Paths.ChannelCache(), c); werr != nil {
		return contract.ZimamUpdatesResult{}, errors.Join(err, werr)
	}
	if err != nil {
		return contract.ZimamUpdatesResult{}, fmt.Errorf("checking for updates: %w", err)
	}
	return Updates(d.Paths, d.Config, d.Running)
}

// Updates answers zimam.updates from release.json, the cached channel,
// agent.json and cli-runs.json; running is this agent's version, the
// installed one on a server from before v0.7.0.
func Updates(p paths.Paths, cfg config.Agent, running string) (contract.ZimamUpdatesResult, error) {
	st, err := release.LoadState(p, running)
	if err != nil {
		return contract.ZimamUpdatesResult{}, err
	}
	var c channelCache
	if err := readJSON(p.ChannelCache(), &c); err != nil {
		return contract.ZimamUpdatesResult{}, err
	}
	var ap autoPatchState
	if err := readJSON(p.AutoPatchState(), &ap); err != nil {
		return contract.ZimamUpdatesResult{}, err
	}
	installed := st.Installed.Version
	res := contract.ZimamUpdatesResult{
		Installed:     contract.ReleaseVersion(installed),
		Floor:         contract.ReleaseVersion(st.Floor),
		Channel:       cfg.ReleaseChannel(),
		Available:     []contract.AvailableRelease{},
		CheckedAt:     c.CheckedAt,
		RefreshError:  c.Error,
		AutoPatch:     cfg.AutoPatchSetting(),
		LastAutoPatch: ap.Last,
	}
	for _, r := range readCLIRuns(p, log.Printf) {
		if !cliRunning(r) {
			res.CLIRuns = append(res.CLIRuns, r)
		}
	}
	if st.Previous != nil {
		prev := contract.ReleaseVersion(st.Previous.Version)
		res.Previous = &prev
		_, kept := os.Stat(p.AgentKept(st.Previous.Version))
		res.RollbackOffered = kept == nil && st.Pending == nil && release.Minor(st.Previous.Version) == release.Minor(installed)
	}
	if c.Channel == nil {
		return res, nil
	}
	channel := c.Channel.For(cfg.ReleaseChannel())
	for _, r := range channel.Releases {
		if release.CompareVersions(r.Version, installed) > 0 {
			res.Available = append(res.Available, contract.AvailableRelease{Version: contract.ReleaseVersion(r.Version), NotesURL: r.NotesURL})
		}
	}
	var u contract.UpdateAvailable
	for _, v := range channel.Latest {
		if release.CompareVersions(v, installed) > 0 && (u.Newest == nil || release.CompareVersions(v, string(*u.Newest)) > 0) {
			u.Newest = new(contract.ReleaseVersion(v))
		}
	}
	if patch := newestPatch(channel, installed); patch != "" {
		u.NewestPatch = new(contract.ReleaseVersion(patch))
	}
	if u.Newest != nil {
		res.UpdateAvailable = &u
	}
	return res, nil
}

// newestPatch is the installed minor's latest release when it is newer
// than the installed one, else "".
func newestPatch(c *release.Channel, installed string) string {
	if v := c.Latest[release.Minor(installed)]; release.CompareVersions(v, installed) > 0 {
		return v
	}
	return ""
}

// Jobs is the part of the job manager automatic patches use: the patch runs
// as a zimam.upgrade job, in its own unit with that job's limits, followed
// and recorded like any other.
type Jobs interface {
	Submit(ctx context.Context, d contract.Descriptor, p contract.Params) (contract.JobID, error)
	Status(ctx context.Context, id contract.JobID) (contract.JobStatusResult, error)
}

// refreshEvery is how often maintenance downloads the channel (R07-D6).
const refreshEvery = 24 * time.Hour

// Maintain is maintenance's release step (R07-D6, D10): it settles the last
// automatic patch, turning automatic patches off if it failed; inside the
// owner's window, once per window, it refreshes the channel and submits an
// upgrade to the newest patch of the installed minor, as cli:root; and
// otherwise refreshes the channel once a day. A busy server or a failed
// refresh leaves the window unused, so the next run in it tries again.
func Maintain(ctx context.Context, d Deps, j Jobs, w interface{ Write(audit.Entry) error }) error {
	var st autoPatchState
	if err := readJSON(d.Paths.AutoPatchState(), &st); err != nil {
		return err
	}
	if err := settle(ctx, d, j, w, &st); err != nil {
		return err
	}
	cfg, err := config.Load(d.Paths)
	if err != nil {
		return err
	}
	set := cfg.AutoPatchSetting()
	now := d.Now()
	if start, in := windowStart(now, set); set.Enabled && in && !start.Equal(st.Window) {
		return autoPatch(ctx, d, j, &st, start)
	}
	var c channelCache
	if err := readJSON(d.Paths.ChannelCache(), &c); err == nil && !c.AttemptedAt.IsZero() && !c.AttemptedAt.After(now) && now.Sub(c.AttemptedAt) < refreshEvery {
		return nil
	}
	if _, err := Refresh(ctx, d); err != nil {
		// Recorded in the cache; tomorrow's run tries again.
		d.Logf("%v", err)
	}
	return nil
}

// windowStart is the start of the window now falls in, and whether it
// does; a window may run past midnight.
func windowStart(now time.Time, a contract.AutoPatch) (time.Time, bool) {
	h, _ := strconv.Atoi(string(a.WindowStart[:2]))
	m, _ := strconv.Atoi(string(a.WindowStart[3:]))
	start := time.Date(now.Year(), now.Month(), now.Day(), h, m, 0, 0, now.Location())
	if start.After(now) {
		start = start.AddDate(0, 0, -1)
	}
	return start, now.Sub(start) < time.Duration(a.WindowHours)*time.Hour
}

func autoPatch(ctx context.Context, d Deps, j Jobs, st *autoPatchState, window time.Time) error {
	if _, err := Refresh(ctx, d); err != nil {
		return err
	}
	rel, err := release.LoadState(d.Paths, d.Running)
	if err != nil {
		return err
	}
	var c channelCache
	if err := readJSON(d.Paths.ChannelCache(), &c); err != nil {
		return err
	}
	installed := rel.Installed.Version
	if patch := newestPatch(c.Channel.For(d.Config.ReleaseChannel()), installed); patch != "" {
		desc, _ := contract.Lookup("zimam.upgrade")
		params := &contract.ZimamUpgradeParams{Version: contract.ReleaseVersion(patch)}
		id, err := j.Submit(audit.WithCaller(ctx, audit.Caller{Actor: "cli:root"}), desc, params)
		if err != nil {
			return fmt.Errorf("starting the automatic patch to %s: %w", patch, err)
		}
		d.Logf("Automatic patch: upgrading %s to %s in job %s", installed, patch, id)
		st.Last = &contract.AutoPatchRun{
			StartedAt: d.Now().UTC(), From: contract.ReleaseVersion(installed), To: params.Version,
			Job: id, Status: contract.JobQueued,
		}
	}
	st.Window = window
	return writeJSON(d.Paths.AutoPatchState(), st)
}

// settle records how the last automatic patch's job ended. A failed one
// (swapped back) turns automatic patches off until the owner turns them on
// again (R07-D10), audited as cli:root.
func settle(ctx context.Context, d Deps, j Jobs, w interface{ Write(audit.Entry) error }, st *autoPatchState) error {
	l := st.Last
	if l == nil || (l.Status != contract.JobQueued && l.Status != contract.JobRunning) {
		return nil
	}
	js, err := j.Status(ctx, l.Job)
	if err != nil {
		return fmt.Errorf("reading the automatic patch's job %s: %w", l.Job, err)
	}
	if js.Status == contract.JobQueued || js.Status == contract.JobRunning {
		return nil
	}
	l.Status, l.Message = js.Status, js.Message
	if js.Status != contract.JobSucceeded {
		if err := disableAutoPatch(ctx, d, w); err != nil {
			return err
		}
		d.Logf("The automatic patch to %s failed, so automatic patches are off: %s", l.To, l.Message)
	}
	return writeJSON(d.Paths.AutoPatchState(), st)
}

func disableAutoPatch(ctx context.Context, d Deps, w interface{ Write(audit.Entry) error }) error {
	start := d.Now()
	unlock, err := sysexec.Lock(ctx, d.Paths.ConfigLock())
	if err != nil {
		return err
	}
	defer unlock()
	cfg, err := config.Load(d.Paths)
	if err != nil {
		return err
	}
	set := cfg.AutoPatchSetting()
	set.Enabled = false
	cfg.AutoPatch = &set
	err = config.Save(d.Paths, cfg)
	outcome := "ok"
	if err != nil {
		outcome = "error:" + string(contract.ErrInternal)
	}
	return errors.Join(err, w.Write(audit.Entry{
		TS: start, Actor: "cli:root", Command: "zimam.auto_patch", Params: audit.Redact(set),
		Outcome: outcome, DurationMS: d.Now().Sub(start).Milliseconds(),
	}))
}

// SetAutoPatch is zimam.auto_patch: it stores the setting in agent.json,
// which maintenance reads on its next run.
func SetAutoPatch(ctx context.Context, d sysexec.Deps, a contract.AutoPatch) (contract.AutoPatch, error) {
	unlock, err := sysexec.Lock(ctx, d.Paths.ConfigLock())
	if err != nil {
		return contract.AutoPatch{}, err
	}
	defer unlock()
	cfg, err := config.Load(d.Paths)
	if err != nil {
		return contract.AutoPatch{}, err
	}
	cfg.AutoPatch = &a
	if err := config.Save(d.Paths, cfg); err != nil {
		return contract.AutoPatch{}, err
	}
	state := "off"
	if a.Enabled {
		state = "on"
	}
	d.Logf("Automatic patch updates %s, window %s for %d hours", state, a.WindowStart, a.WindowHours)
	return a, nil
}

// SetChannel is zimam.channel (R10-D9): it stores the release channel in
// agent.json and downloads that channel at once. The choice stands when the
// download fails; the cache then says why, as after a daily refresh, and
// still hides pre-releases from a stable server.
func SetChannel(ctx context.Context, d Deps, to contract.ReleaseChannel) (contract.ZimamUpdatesResult, error) {
	cfg, err := saveChannel(ctx, d, to)
	if err != nil {
		return contract.ZimamUpdatesResult{}, err
	}
	d.Config = cfg
	d.Logf("This server follows the %s channel", to)
	res, err := Refresh(ctx, d)
	if err != nil {
		d.Logf("%v", err)
		return Updates(d.Paths, cfg, d.Running)
	}
	return res, nil
}

func saveChannel(ctx context.Context, d Deps, to contract.ReleaseChannel) (config.Agent, error) {
	unlock, err := sysexec.Lock(ctx, d.Paths.ConfigLock())
	if err != nil {
		return config.Agent{}, err
	}
	defer unlock()
	cfg, err := config.Load(d.Paths)
	if err != nil {
		return config.Agent{}, err
	}
	cfg.Channel = to
	if to == contract.ChannelStable {
		cfg.Channel = "" // agents older than v1.0.0 refuse the field
	}
	return cfg, config.Save(d.Paths, cfg)
}
