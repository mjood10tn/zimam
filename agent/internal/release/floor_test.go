package release

import (
	"errors"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"github.com/mjood10tn/zimam/agent/internal/paths"
)

func stateAt(installed, floor string) State {
	return State{Installed: Installed{Version: installed, Panel: installed}, Floor: floor}
}

func TestFloorRefusesOlder(t *testing.T) {
	s := stateAt("0.7.1", "0.7.2") // rolled back once from 0.7.2
	for _, v := range []string{"0.7.0", "0.6.9", "0.7.2-rc.1"} {
		err := s.Allows(manifestFor(v))
		if !errors.Is(err, ErrBelowFloor) || !strings.Contains(err.Error(), "0.7.2") {
			t.Errorf("%s: err = %v, want ErrBelowFloor naming 0.7.2", v, err)
		}
	}
	for _, v := range []string{"0.7.2", "0.7.3", "0.8.0"} {
		if err := s.Allows(manifestFor(v)); err != nil {
			t.Errorf("%s: %v", v, err)
		}
	}
}

// A repair runs the installed release again; after a rollback that is
// below the floor, and still allowed (R07-D5, D9).
func TestFloorAllowsSameForRepair(t *testing.T) {
	if err := stateAt("0.7.1", "0.7.1").Allows(manifestFor("0.7.1")); err != nil {
		t.Fatal(err)
	}
	if err := stateAt("0.7.1", "0.7.2").Allows(manifestFor("0.7.1")); err != nil {
		t.Fatalf("repairing the rolled-back release: %v", err)
	}
}

func TestMinUpgradeFromEnforced(t *testing.T) {
	m := manifestFor("0.7.1")
	m.MinUpgradeFrom = "0.7.0"
	if err := stateAt("0.6.4", "0.6.4").Allows(m); err == nil || !strings.Contains(err.Error(), "0.7.0") {
		t.Fatalf("0.6.4 to 0.7.1 needing 0.7.0: err = %v", err)
	}
	for _, installed := range []string{"0.7.0", "0.7.1-rc.1"} {
		if err := stateAt(installed, installed).Allows(m); err != nil {
			t.Errorf("from %s: %v", installed, err)
		}
	}
}

// A server installed before v0.7.0 has no release.json: it starts with the
// installed agent's version as both installed and floor.
func TestMissingStateStartsAtInstalled(t *testing.T) {
	p := paths.Paths{Root: t.TempDir()}
	s, err := LoadState(p, "0.6.2")
	if err != nil {
		t.Fatal(err)
	}
	if s.Installed.Version != "0.6.2" || s.Floor != "0.6.2" || s.Previous != nil {
		t.Fatalf("state %+v", s)
	}
	if err := s.Allows(manifestFor("0.6.1")); !errors.Is(err, ErrBelowFloor) {
		t.Fatalf("0.6.1 on a 0.6.2 server: %v", err)
	}
}

func TestStateRecordAndSave(t *testing.T) {
	p := paths.Paths{Root: t.TempDir()}
	if err := os.MkdirAll(p.StateDir(), 0o700); err != nil {
		t.Fatal(err)
	}
	s, _ := LoadState(p, "0.7.0")
	s.Record(manifestFor("0.7.1"), "sha256:aa")
	if s.Installed.Version != "0.7.1" || s.Installed.Panel != "0.7.1" || s.Installed.ManifestSHA256 != "sha256:aa" ||
		s.Previous == nil || s.Previous.Version != "0.7.0" || s.Floor != "0.7.1" {
		t.Fatalf("after recording 0.7.1: %+v", s)
	}
	// The same release again (a repair) keeps what was kept.
	s.Record(manifestFor("0.7.1"), "sha256:bb")
	if s.Previous == nil || s.Previous.Version != "0.7.0" || s.Installed.ManifestSHA256 != "sha256:bb" {
		t.Fatalf("after repairing 0.7.1: %+v", s)
	}
	if err := s.Save(p); err != nil {
		t.Fatal(err)
	}
	fi, err := os.Stat(p.ReleaseState())
	if err != nil || fi.Mode().Perm() != 0o600 {
		t.Fatalf("release.json: %v, mode %v", err, fi.Mode())
	}
	again, err := LoadState(p, "9.9.9")
	if err != nil {
		t.Fatal(err)
	}
	if again.Installed != s.Installed || again.Floor != "0.7.1" || *again.Previous != *s.Previous {
		t.Fatalf("read back %+v, want %+v", again, s)
	}
	// A file that can't be read as a state is an error, never a fresh start.
	if err := os.WriteFile(p.ReleaseState(), []byte(`{"floor": "x"}`), 0o600); err != nil {
		t.Fatal(err)
	}
	if _, err := LoadState(p, "0.7.0"); err == nil {
		t.Fatal("a corrupt release.json was accepted")
	}
	if matches, _ := filepath.Glob(filepath.Join(p.StateDir(), ".release.json*")); len(matches) != 0 {
		t.Fatalf("temporary files left: %v", matches)
	}
}
