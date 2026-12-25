package release

import (
	"encoding/json"
	"errors"
	"fmt"
	"maps"
	"slices"
	"strings"
	"time"

	"github.com/mjood10tn/zimam/agent/contract"
)

// Channel is channel.json (R07-D6): every published release, oldest first,
// and per minor its newest release. Each release publishes the channel it
// had plus itself, signed by its own key, at <base>/latest/download/. A
// pre-release is never the latest: its channel, and every later release's,
// is at <base>/download/pre-release/ too, for the servers that follow
// pre-releases (R10-D9).
type Channel struct {
	ChannelVersion int               `json:"channel_version"`
	KeyID          string            `json:"key_id"`
	Generated      time.Time         `json:"generated"`
	Releases       []ChannelRelease  `json:"releases"`
	Latest         map[string]string `json:"latest"` // "<major>.<minor>" → version
}

// ChannelRelease is one published release. Artifacts is its manifest's
// ArtifactsDigest, so a re-signed manifest still matches it.
type ChannelRelease struct {
	Version   string `json:"version"`
	Artifacts string `json:"artifacts"`
	NotesURL  string `json:"notes_url,omitempty"`
}

// ErrBadChannelSignature is a channel no key of the set signed.
var ErrBadChannelSignature = errors.New("the release channel's signature is not valid")

// ChannelV1 is the channel_version this release writes and reads.
const ChannelV1 = 1

// Add returns a new channel: c (nil for the first) plus m's release, named
// as signed by keyID. A version is published once.
func (c *Channel) Add(m *Manifest, keyID string, now time.Time) (*Channel, error) {
	next := &Channel{ChannelVersion: ChannelV1, KeyID: keyID, Generated: now.UTC().Truncate(time.Second)}
	if c != nil {
		next.Releases = slices.Clone(c.Releases)
	}
	if next.find(m.Version) != nil {
		return nil, fmt.Errorf("release %s is already in the channel", m.Version)
	}
	next.Releases = append(next.Releases, ChannelRelease{Version: m.Version, Artifacts: m.ArtifactsDigest(), NotesURL: m.NotesURL})
	slices.SortFunc(next.Releases, func(a, b ChannelRelease) int { return CompareVersions(a.Version, b.Version) })
	next.Latest = latestPerMinor(next.Releases)
	return next, nil
}

// latestPerMinor is each minor's newest stable release, or its newest
// pre-release while it has no stable one: automatic patches (R07-D10) then
// never move a server onto a release candidate.
func latestPerMinor(rs []ChannelRelease) map[string]string {
	latest := map[string]string{}
	for _, r := range rs {
		minor := Minor(r.Version)
		cur, ok := latest[minor]
		switch {
		case !ok:
			latest[minor] = r.Version
		case PreRelease(cur) != PreRelease(r.Version):
			if PreRelease(cur) {
				latest[minor] = r.Version
			}
		case CompareVersions(r.Version, cur) > 0:
			latest[minor] = r.Version
		}
	}
	return latest
}

// Minor is "<major>.<minor>" of a SemVer version.
func Minor(v string) string {
	parts := strings.SplitN(v, ".", 3)
	if len(parts) < 2 {
		return ""
	}
	return parts[0] + "." + parts[1]
}

// PreRelease says whether a SemVer version is a pre-release, such as
// 1.0.0-rc.1.
func PreRelease(v string) bool {
	core, _, _ := strings.Cut(v, "+")
	return strings.Contains(core, "-")
}

// For is the channel as a server that follows name sees it (R10-D9): only a
// pre-release server sees pre-releases. The version itself says which ones
// they are; a field for it would stop every agent up to v0.9.2, which reads
// channel.json strictly.
func (c *Channel) For(name contract.ReleaseChannel) *Channel {
	if name == contract.ChannelPreRelease {
		return c
	}
	seen := *c
	seen.Releases = slices.DeleteFunc(slices.Clone(c.Releases), func(r ChannelRelease) bool { return PreRelease(r.Version) })
	seen.Latest = latestPerMinor(seen.Releases)
	return &seen
}

func (c *Channel) find(version string) *ChannelRelease {
	for i := range c.Releases {
		if c.Releases[i].Version == version {
			return &c.Releases[i]
		}
	}
	return nil
}

// Lists says whether the channel lists version.
func (c *Channel) Lists(version string) bool { return c.find(version) != nil }

// Check says whether m is the release the channel lists under its version.
func (c *Channel) Check(m *Manifest) error {
	r := c.find(m.Version)
	if r == nil {
		return fmt.Errorf("release %s isn't in the signed channel", m.Version)
	}
	if r.Artifacts != m.ArtifactsDigest() {
		return fmt.Errorf("release %s's artifacts don't match the signed channel", m.Version)
	}
	return nil
}

// EncodeChannel is the one form channel.json is written in.
func EncodeChannel(c *Channel) ([]byte, error) {
	data, err := json.MarshalIndent(c, "", "  ")
	if err != nil {
		return nil, err
	}
	return append(data, '\n'), nil
}

// VerifyChannel checks the signature as Verify does, then that the channel
// names its signer and holds what Add would have written.
func VerifyChannel(data, sig []byte, keys KeySet) (*Channel, error) {
	signer, err := keys.signer(data, sig)
	if err != nil {
		return nil, ErrBadChannelSignature
	}
	var c Channel
	if err := decodeStrict(data, &c); err != nil {
		return nil, fmt.Errorf("release channel: %w", err)
	}
	if c.ChannelVersion != ChannelV1 {
		return nil, fmt.Errorf("release channel: channel_version %d isn't one this agent reads", c.ChannelVersion)
	}
	if c.KeyID != signer {
		return nil, fmt.Errorf("release channel: it names the key %q but is signed by %q", c.KeyID, signer)
	}
	for i, r := range c.Releases {
		if !ValidVersion(r.Version) {
			return nil, fmt.Errorf("release channel: version %q is not a SemVer version", r.Version)
		}
		if i > 0 && CompareVersions(c.Releases[i-1].Version, r.Version) >= 0 {
			return nil, errors.New("release channel: releases aren't in ascending order, once each")
		}
		if r.NotesURL != "" && !httpURL(r.NotesURL) {
			return nil, fmt.Errorf("release channel: notes_url %q isn't an http(s) URL", r.NotesURL)
		}
	}
	if !maps.Equal(c.Latest, latestPerMinor(c.Releases)) {
		return nil, errors.New("release channel: latest doesn't match its releases")
	}
	return &c, nil
}
