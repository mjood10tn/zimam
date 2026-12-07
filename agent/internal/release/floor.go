package release

import (
	"encoding/json"
	"errors"
	"fmt"
	"io/fs"
	"os"

	"github.com/mjood10tn/zimam/agent/internal/paths"
)

// State is /var/lib/zimam/release.json, root 0600 (R07-D5): the installed
// release, the one before it (kept for one rollback, R07-D9), and the
// floor, the newest release the server ever ran.
type State struct {
	Installed Installed  `json:"installed"`
	Previous  *Installed `json:"previous,omitempty"`
	Floor     string     `json:"floor"`
	// Pending is set while an upgrade swaps the agent and the panel, and
	// cleared once it is recorded or swapped back (R07-D7). Found set
	// with no upgrade running, the swap was interrupted.
	Pending *Pending `json:"pending,omitempty"`
}

// Pending is a swap in progress: from the installed release to To.
type Pending struct {
	From Installed `json:"from"`
	To   string    `json:"to"`
}

// Installed is one release on the server: its version, the SHA-256 of the
// manifest it was installed from ("" for the starting state of a server
// from before v0.7.0) and the panel release that runs with it (R07-D16).
type Installed struct {
	Version        string `json:"version"`
	ManifestSHA256 string `json:"manifest_sha256,omitempty"`
	Panel          string `json:"panel,omitempty"`
}

// ErrBelowFloor is a release older than one the server ran: a replayed
// older signed release must not install (R07-D5).
var ErrBelowFloor = errors.New("the release is older than the newest release this server has run")

// LoadState reads release.json. A server installed before v0.7.0 has none:
// it starts with installed, the version its agent reports, as both the
// installed release and the floor. A file that can't be read is an error,
// never a fresh start.
func LoadState(p paths.Paths, installed string) (State, error) {
	data, err := os.ReadFile(p.ReleaseState())
	if errors.Is(err, fs.ErrNotExist) {
		return State{Installed: Installed{Version: installed}, Floor: installed}, nil
	}
	if err != nil {
		return State{}, err
	}
	var s State
	if err := decodeStrict(data, &s); err != nil {
		return State{}, fmt.Errorf("%s: %w", p.ReleaseState(), err)
	}
	ok := ValidVersion(s.Installed.Version) && ValidVersion(s.Floor) && CompareVersions(s.Installed.Version, s.Floor) <= 0
	if s.Previous != nil {
		ok = ok && ValidVersion(s.Previous.Version)
	}
	if s.Pending != nil {
		ok = ok && ValidVersion(s.Pending.From.Version) && ValidVersion(s.Pending.To)
	}
	if !ok {
		return State{}, fmt.Errorf("%s doesn't hold valid versions with the installed one at or below the floor", p.ReleaseState())
	}
	return s, nil
}

// Allows says whether m may be installed: the installed release itself (a
// repair, even below the floor after a rollback), or a release at or above
// the floor that the installed one may upgrade to straight away.
func (s State) Allows(m *Manifest) error {
	if m.Version == s.Installed.Version {
		return nil
	}
	if CompareVersions(m.Version, s.Floor) < 0 {
		return fmt.Errorf("%w: release %s is older than %s", ErrBelowFloor, m.Version, s.Floor)
	}
	if m.MinUpgradeFrom != "" && CompareVersions(s.Installed.Version, m.MinUpgradeFrom) < 0 {
		return fmt.Errorf("release %s needs %s or newer installed first; this server runs %s", m.Version, m.MinUpgradeFrom, s.Installed.Version)
	}
	return nil
}

// Record makes m's release the installed one, with its panel. A new version
// keeps the one it replaces as previous; the floor only rises.
func (s *State) Record(m *Manifest, manifestSHA256 string) {
	if m.Version != s.Installed.Version {
		prev := s.Installed
		s.Previous = &prev
	}
	s.Installed = Installed{Version: m.Version, ManifestSHA256: manifestSHA256, Panel: m.Version}
	if CompareVersions(m.Version, s.Floor) > 0 {
		s.Floor = m.Version
	}
}

// Save writes release.json (root 0600) through a temporary file, so a crash
// never leaves half of it.
func (s State) Save(p paths.Paths) error {
	data, err := json.MarshalIndent(s, "", "  ")
	if err != nil {
		return err
	}
	tmp, err := os.CreateTemp(p.StateDir(), ".release.json.*")
	if err != nil {
		return err
	}
	defer os.Remove(tmp.Name()) // fails harmlessly once renamed
	if _, err := tmp.Write(append(data, '\n')); err != nil {
		tmp.Close()
		return err
	}
	if err := tmp.Chmod(0o600); err != nil {
		tmp.Close()
		return err
	}
	if err := tmp.Sync(); err != nil {
		tmp.Close()
		return err
	}
	if err := tmp.Close(); err != nil {
		return err
	}
	return os.Rename(tmp.Name(), p.ReleaseState())
}
