package contract

import (
	"errors"
	"regexp"
	"slices"
	"time"
)

// The upgrade commands (v0.7.0 plan, R07-D7, D9). Both take the subject
// "upgrade", so an upgrade and a rollback never run together.
func init() {
	Register(Descriptor{
		Name:    "zimam.upgrade",
		Kind:    KindJob,
		Audited: true,
		Params:  func() Params { return &ZimamUpgradeParams{} },
		Result:  UpgradeResult{},
		Subject: func(Params) string { return "upgrade" },
	})
	Register(Descriptor{
		Name:    "zimam.rollback",
		Kind:    KindJob,
		Audited: true,
		Params:  func() Params { return &ZimamRollbackParams{} },
		Result:  UpgradeResult{},
		Subject: func(Params) string { return "upgrade" },
	})
	// Update checks and automatic patches (R07-D6, D10).
	Register(Descriptor{
		Name:   "zimam.updates",
		Kind:   KindRead,
		Params: func() Params { return &ZimamUpdatesParams{} },
		Result: ZimamUpdatesAnswer{},
	})
	Register(Descriptor{
		Name:    "zimam.refresh_updates",
		Kind:    KindJob,
		Audited: true,
		Params:  func() Params { return &ZimamUpdatesParams{} },
		Result:  ZimamUpdatesResult{},
		Subject: func(Params) string { return "server" },
	})
	Register(Descriptor{
		Name:    "zimam.auto_patch",
		Kind:    KindJob,
		Audited: true,
		Params:  func() Params { return &AutoPatch{} },
		Result:  AutoPatch{},
		Subject: func(Params) string { return "server" },
	})
	// The release channel this server follows (v1.0.0 plan, R10-D9).
	Register(Descriptor{
		Name:    "zimam.channel",
		Kind:    KindJob,
		Audited: true,
		Params:  func() Params { return &ZimamChannelParams{} },
		Result:  ZimamUpdatesResult{},
		Subject: func(Params) string { return "server" },
	})
}

// SemVerRe is SemVer 2.0.0's own pattern (semver.org): major, minor, patch,
// then an optional pre-release and build metadata. Release versions use it
// everywhere: in manifests, release.json and the upgrade's version.
var SemVerRe = regexp.MustCompile(`^(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)` +
	`(?:-((?:0|[1-9]\d*|\d*[a-zA-Z-][0-9a-zA-Z-]*)(?:\.(?:0|[1-9]\d*|\d*[a-zA-Z-][0-9a-zA-Z-]*))*))?` +
	`(?:\+([0-9a-zA-Z-]+(?:\.[0-9a-zA-Z-]+)*))?$`)

// ReleaseVersion is a Zimam release's SemVer version, without a "v". It
// names a download URL and a directory, so nothing else passes.
type ReleaseVersion string

func (v ReleaseVersion) Validate() error {
	if len(v) > 64 || !SemVerRe.MatchString(string(v)) {
		return errors.New("must be a SemVer version such as 0.7.1")
	}
	return nil
}

func (ReleaseVersion) JSONSchema() Schema {
	return Schema{"type": "string", "maxLength": 64, "pattern": SemVerRe.String()}
}

// ZimamUpgradeParams asks for an upgrade to a newer signed release.
type ZimamUpgradeParams struct {
	Version ReleaseVersion `json:"version"`
}

func (p *ZimamUpgradeParams) Validate() error {
	f := FieldErrors{}
	f.Check("version", p.Version)
	return f.Err()
}

// ZimamRollbackParams has nothing: a rollback goes to the release the last
// upgrade replaced, and nowhere else (R07-D9).
type ZimamRollbackParams struct{}

func (*ZimamRollbackParams) Validate() error { return nil }

// UpgradeResult is what an upgrade or a rollback did: the release the
// server ran and the one it runs now.
type UpgradeResult struct {
	From ReleaseVersion `json:"from"`
	To   ReleaseVersion `json:"to"`
}

// ZimamUpdatesParams has nothing: zimam.updates answers from the cached
// channel, zimam.refresh_updates downloads it again first.
type ZimamUpdatesParams struct{}

func (*ZimamUpdatesParams) Validate() error { return nil }

// Automatic patch window hours (the plan's command table: 1–12).
const (
	minAutoPatchHours = 1
	maxAutoPatchHours = 12
)

// AutoPatchHours is how long the automatic patch window stays open.
type AutoPatchHours int

func (h AutoPatchHours) Validate() error {
	if h < minAutoPatchHours || h > maxAutoPatchHours {
		return errors.New("must be 1–12 hours")
	}
	return nil
}

func (AutoPatchHours) JSONSchema() Schema {
	return Schema{"type": "integer", "minimum": minAutoPatchHours, "maximum": maxAutoPatchHours}
}

// AutoPatch is the automatic patch updates setting (R07-D10): zimam.auto_patch's
// params and result, and agent.json's auto_patch. Off by default (OQ6); once
// a day inside the window, maintenance upgrades to the newest patch of the
// installed minor.
type AutoPatch struct {
	Enabled     bool           `json:"enabled"`
	WindowStart ClockTime      `json:"window_start"`
	WindowHours AutoPatchHours `json:"window_hours"`
}

// DefaultAutoPatch is the setting of a server that never chose one.
var DefaultAutoPatch = AutoPatch{WindowStart: "03:00", WindowHours: 2}

func (a *AutoPatch) Validate() error {
	f := FieldErrors{}
	f.Check("window_start", a.WindowStart)
	f.Check("window_hours", a.WindowHours)
	return f.Err()
}

// ReleaseChannel is which releases a server is offered (R10-D9): stable
// ones, or pre-releases such as 1.0.0-rc.1 too. A server that never chose
// one follows stable.
type ReleaseChannel string

const (
	ChannelStable     ReleaseChannel = "stable"
	ChannelPreRelease ReleaseChannel = "pre-release"
)

var releaseChannels = []ReleaseChannel{ChannelStable, ChannelPreRelease}

func (c ReleaseChannel) Validate() error {
	if !slices.Contains(releaseChannels, c) {
		return errors.New("must be stable or pre-release")
	}
	return nil
}

func (ReleaseChannel) JSONSchema() Schema { return Schema{"type": "string", "enum": releaseChannels} }

// ZimamChannelParams is the channel to follow from now on. zimam.channel
// downloads it at once and answers as zimam.refresh_updates does.
type ZimamChannelParams struct {
	Channel ReleaseChannel `json:"channel"`
}

func (p *ZimamChannelParams) Validate() error {
	f := FieldErrors{}
	f.Check("channel", p.Channel)
	return f.Err()
}

// AvailableRelease is a release newer than the installed one, from the
// signed channel.
type AvailableRelease struct {
	Version  ReleaseVersion `json:"version"`
	NotesURL string         `json:"notes_url,omitempty"`
}

// AutoPatchRun is the last automatic patch maintenance started: the job it
// submitted and, once that ended, how it ended.
type AutoPatchRun struct {
	StartedAt time.Time      `json:"started_at"`
	From      ReleaseVersion `json:"from"`
	To        ReleaseVersion `json:"to"`
	Job       JobID          `json:"job"`
	Status    JobState       `json:"status"`
	Message   string         `json:"message,omitempty"`
}

// CLIRun is an upgrade or a rollback that root ran as `zimam-agent upgrade`
// or `zimam-agent rollback`, and how it ended: succeeded or failed, with the
// error's text. Times are whole seconds: the panel knows a run by when it
// started.
type CLIRun struct {
	From       ReleaseVersion `json:"from"`
	To         ReleaseVersion `json:"to"`
	Status     JobState       `json:"status"`
	Message    string         `json:"message,omitempty"`
	StartedAt  time.Time      `json:"started_at"`
	FinishedAt time.Time      `json:"finished_at"`
}

// ZimamUpdatesResult is what the server runs and what it could run
// (R07-D6): the installed release, the one kept for a rollback (offered
// only within the installed minor, R07-D9), the channel it follows (R10-D9),
// the releases the signed channel
// lists above the installed one, and the automatic patch setting with its
// last run. CheckedAt is the last successful download of the channel;
// RefreshError the last failed one's reason, if the last try failed. It is
// the result of zimam.refresh_updates and zimam.channel, which leave CLIRuns out.
type ZimamUpdatesResult struct {
	Installed       ReleaseVersion     `json:"installed"`
	Previous        *ReleaseVersion    `json:"previous"`
	RollbackOffered bool               `json:"rollback_offered"`
	Floor           ReleaseVersion     `json:"floor"`
	Channel         ReleaseChannel     `json:"channel"`
	Available       []AvailableRelease `json:"available"`
	UpdateAvailable *UpdateAvailable   `json:"update_available"`
	CheckedAt       *time.Time         `json:"checked_at"`
	RefreshError    string             `json:"refresh_error,omitempty"`
	AutoPatch       AutoPatch          `json:"auto_patch"`
	LastAutoPatch   *AutoPatchRun      `json:"last_auto_patch"`
	CLIRuns         []CLIRun           `json:"-"`
}

// ZimamUpdatesAnswer is zimam.updates' own result: ZimamUpdatesResult with
// the last finished runs from the command line, oldest first. The fields are
// the same, so that Go converts one to the other.
type ZimamUpdatesAnswer struct {
	Installed       ReleaseVersion     `json:"installed"`
	Previous        *ReleaseVersion    `json:"previous"`
	RollbackOffered bool               `json:"rollback_offered"`
	Floor           ReleaseVersion     `json:"floor"`
	Channel         ReleaseChannel     `json:"channel"`
	Available       []AvailableRelease `json:"available"`
	UpdateAvailable *UpdateAvailable   `json:"update_available"`
	CheckedAt       *time.Time         `json:"checked_at"`
	RefreshError    string             `json:"refresh_error,omitempty"`
	AutoPatch       AutoPatch          `json:"auto_patch"`
	LastAutoPatch   *AutoPatchRun      `json:"last_auto_patch"`
	CLIRuns         []CLIRun           `json:"cli_runs,omitempty"`
}

// UpdateAvailable names the newest release and the newest patch of the
// installed minor, each only when it is newer than the installed release.
type UpdateAvailable struct {
	Newest      *ReleaseVersion `json:"newest"`
	NewestPatch *ReleaseVersion `json:"newest_patch"`
}
