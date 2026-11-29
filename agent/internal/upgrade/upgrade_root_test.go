//go:build roottest

package upgrade

import (
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"testing"
	"time"
)

// TestSwapWhileJobUnitRunsOldBinary is Task 1's spike as a test: a
// transient unit runs a binary, a new file is renamed over it, and the unit
// keeps running the old one to its end (R07-D7: the upgrade job's unit runs
// the old agent throughout the swap).
func TestSwapWhileJobUnitRunsOldBinary(t *testing.T) {
	if os.Geteuid() != 0 {
		t.Fatal("the roottest tests need root")
	}
	dir := t.TempDir()
	// Named sleep: Ubuntu 26.04's sleep is the multi-call Rust coreutils,
	// which picks its program by the file's name.
	bin := filepath.Join(dir, "sleep")
	copyOrFatal(t, "/usr/bin/sleep", bin)
	unit := "zimam-swap-test-" + time.Now().Format("150405")
	if out, err := exec.Command("/usr/bin/systemd-run", "--unit", unit, "--collect", bin, "5").CombinedOutput(); err != nil {
		t.Fatalf("systemd-run: %v\n%s", err, out)
	}
	t.Cleanup(func() { exec.Command("/usr/bin/systemctl", "stop", unit).Run() })
	pid := strings.TrimSpace(output(t, "/usr/bin/systemctl", "show", "--property=MainPID", "--value", unit))
	// systemd-run returns once the unit's process exists, which may still be
	// systemd-executor setting it up (systemd 259), and Rust coreutils checks
	// its own executable's name when it starts, which the swap below would
	// make "sleep (deleted)": wait until the stand-in is in its nanosleep.
	for end := time.Now().Add(5 * time.Second); ; time.Sleep(20 * time.Millisecond) {
		wchan, _ := os.ReadFile("/proc/" + pid + "/wchan")
		if strings.Contains(string(wchan), "nanosleep") || time.Now().After(end) {
			break
		}
	}

	// The new binary, renamed over the old one, as swap does.
	copyOrFatal(t, "/usr/bin/true", bin+".new")
	if err := os.Rename(bin+".new", bin); err != nil {
		t.Fatal(err)
	}
	exe, err := os.Readlink("/proc/" + pid + "/exe")
	if err != nil || exe != bin+" (deleted)" {
		t.Fatalf("the unit's process runs %q (%v), want the replaced %s", exe, err, bin)
	}
	if state := strings.TrimSpace(output(t, "/usr/bin/systemctl", "is-active", unit)); state != "active" {
		t.Fatalf("the unit is %s after the swap", state)
	}
	// And it ends as the old binary would: sleep 5 succeeds.
	time.Sleep(6 * time.Second)
	if result := strings.TrimSpace(output(t, "/usr/bin/systemctl", "show", "--property=Result", "--value", unit)); result != "success" && result != "" {
		t.Fatalf("the unit ended with %s", result)
	}
}

func copyOrFatal(t *testing.T, src, dst string) {
	t.Helper()
	if err := copyFile(src, dst, 0o755); err != nil {
		t.Fatal(err)
	}
}

func output(t *testing.T, name string, args ...string) string {
	t.Helper()
	out, _ := exec.Command(name, args...).Output()
	return string(out)
}
