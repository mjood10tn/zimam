package main

import (
	"os"
	"strings"
	"testing"

	"github.com/mjood10tn/zimam/agent/internal/paths"
	"github.com/mjood10tn/zimam/agent/internal/release"
)

// version prints the agent's release; --at-least lets the installer refuse
// to move a server to an older release (M1 review, M5).
func TestVersion(t *testing.T) {
	old := release.Version
	release.Version = "1.2.3"
	t.Cleanup(func() { release.Version = old })

	if code, stdout, _ := runCapture([]string{"version"}); code != 0 || stdout != "1.2.3\n" {
		t.Errorf("version = %d, %q; want 0 and 1.2.3", code, stdout)
	}
	for _, tc := range []struct {
		other string
		code  int
	}{
		{"1.2.3", 0},
		{"1.2.2", 0},
		{"1.0.10", 0},
		{"1.2.3-rc.1", 0}, // a pre-release comes before its release
		{"1.2.4", 1},
		{"1.10.0", 1}, // compared as numbers, not text
		{"2.0.0-rc.1", 1},
		{"v1.2.3", 2},
		{"", 2},
	} {
		code, stdout, stderr := runCapture([]string{"version", "--at-least", tc.other})
		if code != tc.code {
			t.Errorf("version --at-least %q = %d (%q, %q), want %d", tc.other, code, stdout, stderr, tc.code)
		}
	}
	if code, _, _ := runCapture([]string{"version", "extra"}); code != 2 {
		t.Errorf("version extra = %d, want 2", code)
	}
}

// --at-least also refuses an agent below the floor in release.json (R07-D5):
// install.sh's repair run then never installs a release older than one the
// server ran, even after a rollback lowered the installed version.
func TestVersionAtLeastChecksTheFloor(t *testing.T) {
	old, oldPaths := release.Version, releaseStatePaths
	t.Cleanup(func() { release.Version, releaseStatePaths = old, oldPaths })
	p := paths.Paths{Root: t.TempDir()}
	releaseStatePaths = func() paths.Paths { return p }
	if err := os.MkdirAll(p.StateDir(), 0o700); err != nil {
		t.Fatal(err)
	}
	st := release.State{Installed: release.Installed{Version: "1.2.2", Panel: "1.2.2"}, Floor: "1.2.4"}
	if err := st.Save(p); err != nil {
		t.Fatal(err)
	}
	release.Version = "1.2.3"
	code, _, stderr := runCapture([]string{"version", "--at-least", "1.2.2"})
	if code != 1 || !strings.Contains(stderr, "1.2.4") {
		t.Fatalf("1.2.3 over a 1.2.4 floor: %d %q", code, stderr)
	}
	release.Version = "1.2.4"
	if code, _, stderr := runCapture([]string{"version", "--at-least", "1.2.2"}); code != 0 {
		t.Fatalf("1.2.4 at the floor: %d %q", code, stderr)
	}
	// Repairing the rolled-back release itself is allowed.
	release.Version = "1.2.2"
	if code, _, stderr := runCapture([]string{"version", "--at-least", "1.2.2"}); code != 0 {
		t.Fatalf("1.2.2, the installed release: %d %q", code, stderr)
	}
}
