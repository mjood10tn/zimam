package contract

import (
	"errors"
	"regexp"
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
