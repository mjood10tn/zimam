//go:build roottest

package helper

import (
	"context"
	"io"
	"os"
	"os/exec"
	"path/filepath"
	"strconv"
	"strings"
	"syscall"
	"testing"
	"time"
)

// These tests need root and a real user: the e2e container runs them
// (Task 24) with go test -tags roottest ./internal/helper.

const rootTestUser = "s_zimamhelpertest"

// rootSetup creates rootTestUser and returns its account and a client that
// runs this test binary as the helper (TestMain), with the real credential
// switch.
func rootSetup(t *testing.T) (Account, *Client) {
	t.Helper()
	if os.Geteuid() != 0 {
		t.Fatal("the roottest tests need root")
	}
	exec.Command("/usr/sbin/userdel", "--remove", rootTestUser).Run() // left over from an earlier run
	out, err := exec.Command("/usr/sbin/useradd", "--create-home", "--user-group", "--shell", "/usr/sbin/nologin", rootTestUser).CombinedOutput()
	if err != nil {
		t.Fatalf("useradd: %v\n%s", err, out)
	}
	t.Cleanup(func() { exec.Command("/usr/sbin/userdel", "--remove", rootTestUser).Run() })
	a, err := LookupAccount(rootTestUser)
	if err != nil {
		t.Fatal(err)
	}
	// go test keeps its binary in a 0700 directory, out of the user's reach.
	dir, err := os.MkdirTemp("", "zimam-helper-test-")
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { os.RemoveAll(dir) })
	if err := os.Chmod(dir, 0o755); err != nil {
		t.Fatal(err)
	}
	bin := filepath.Join(dir, "helper.test")
	copyFile(t, bin)
	return a, &Client{AgentBinary: bin}
}

func copyFile(t *testing.T, to string) {
	t.Helper()
	exe, err := os.Executable()
	if err != nil {
		t.Fatal(err)
	}
	src, err := os.Open(exe)
	if err != nil {
		t.Fatal(err)
	}
	defer src.Close()
	dst, err := os.OpenFile(to, os.O_WRONLY|os.O_CREATE|os.O_EXCL, 0o755)
	if err != nil {
		t.Fatal(err)
	}
	if _, err := io.Copy(dst, src); err != nil {
		t.Fatal(err)
	}
	if err := dst.Close(); err != nil {
		t.Fatal(err)
	}
}

func TestRootHelperRunsAsTheUser(t *testing.T) {
	a, c := rootSetup(t)
	ctx := context.Background()
	if err := c.Mkdir(ctx, a, "made", 0o750); err != nil {
		t.Fatal(err)
	}
	if err := c.Write(ctx, a, "made/file", 0o640, strings.NewReader("x")); err != nil {
		t.Fatal(err)
	}
	if err := c.SymlinkSwap(ctx, a, "current", "releases/one"); err != nil {
		t.Fatal(err)
	}
	for _, p := range []string{"made", "made/file", "current"} {
		fi, err := os.Lstat(filepath.Join(a.Home, p))
		if err != nil {
			t.Fatal(err)
		}
		if st := fi.Sys().(*syscall.Stat_t); st.Uid != a.UID || st.Gid != a.GID {
			t.Errorf("%s belongs to %d:%d, want %d:%d", p, st.Uid, st.Gid, a.UID, a.GID)
		}
	}
}

func TestRootHelperCantReadRootFile(t *testing.T) {
	a, c := rootSetup(t)
	// Inside the home, so os.Root allows it: only the kernel's check stops it.
	if err := os.WriteFile(filepath.Join(a.Home, "root-secret"), []byte("secret"), 0o600); err != nil {
		t.Fatal(err)
	}
	res, err := c.Read(context.Background(), a, "root-secret", 0, 100)
	if err == nil || len(res.Data) != 0 || !strings.Contains(err.Error(), "permission denied") {
		t.Errorf("Read(root-secret) = %q, %v; want permission denied", res.Data, err)
	}
}

func TestExecRunsAsSiteUser(t *testing.T) {
	a, c := rootSetup(t)
	var lines []string
	code, err := c.Exec(context.Background(), a, ExecRequest{
		Program: "deploy-script",
		Stdin:   strings.NewReader("id -u\nid -g\necho x > /etc/zimam-test\n"),
		Log:     func(l string) { lines = append(lines, l) },
	})
	if err != nil || code == 0 {
		t.Fatalf("Exec = %q, %d, %v; want a non-zero exit", lines, code, err)
	}
	if len(lines) != 3 || lines[0] != strconv.Itoa(int(a.UID)) || lines[1] != strconv.Itoa(int(a.GID)) ||
		!strings.Contains(lines[2], "Permission denied") {
		t.Errorf("output = %q; want uid %d, gid %d and permission denied", lines, a.UID, a.GID)
	}
	if _, err := os.Stat("/etc/zimam-test"); err == nil {
		os.Remove("/etc/zimam-test")
		t.Error("the site user wrote /etc/zimam-test")
	}
}

func TestRootExecCancelLeavesNoProcess(t *testing.T) {
	a, c := rootSetup(t)
	ctx, cancel := context.WithCancel(context.Background())
	started := make(chan struct{}, 1)
	done := make(chan error, 1)
	go func() {
		_, err := c.Exec(ctx, a, ExecRequest{
			Program: "deploy-script",
			Stdin:   strings.NewReader("sleep 600 &\nsleep 600 &\necho started\nwait\n"),
			Log:     func(string) { started <- struct{}{} },
		})
		done <- err
	}()
	select {
	case <-started:
	case err := <-done:
		t.Fatalf("Exec ended early: %v", err)
	case <-time.After(10 * time.Second):
		t.Fatal("the script didn't start within 10s")
	}
	cancel()
	if err := <-done; err == nil {
		t.Error("Exec after cancel = nil error")
	}
	for range 20 {
		out, _ := exec.Command("/usr/bin/pgrep", "-u", rootTestUser).Output()
		if len(strings.TrimSpace(string(out))) == 0 {
			return
		}
		time.Sleep(100 * time.Millisecond)
	}
	out, _ := exec.Command("/usr/bin/ps", "-u", rootTestUser, "-o", "pid,stat,cmd").CombinedOutput()
	t.Errorf("processes of %s left after cancel:\n%s", rootTestUser, out)
}

// While git runs with a secret, no process on the server shows it in its
// arguments, which every local user can read.
func TestRootExecSecretIsInNoArguments(t *testing.T) {
	a, c := rootSetup(t)
	const marker = "ghs_ROOTTESTMARKER"
	ctx, cancel := context.WithCancel(context.Background())
	started := make(chan struct{}, 1)
	done := make(chan error, 1)
	go func() {
		_, err := c.Exec(ctx, a, ExecRequest{
			Program: "git",
			// The alias keeps git and a child of it running.
			Args:   []string{"--config-env=zimam.test=" + GitSecretEnv, "-c", "alias.wait=!echo started; sleep 600", "wait"},
			Secret: "Authorization: Basic " + marker,
			Log:    func(string) { started <- struct{}{} },
		})
		done <- err
	}()
	defer func() {
		cancel()
		<-done
	}()
	select {
	case <-started:
	case err := <-done:
		done <- nil
		t.Fatalf("Exec ended early: %v", err)
	case <-time.After(10 * time.Second):
		t.Fatal("git didn't start within 10s")
	}
	holds := func(file string) (pids []string) {
		files, err := filepath.Glob("/proc/[0-9]*/" + file)
		if err != nil || len(files) == 0 {
			t.Fatalf("no %s to read: %v", file, err)
		}
		for _, f := range files {
			data, _ := os.ReadFile(f) // the process may have ended
			if strings.Contains(string(data), marker) {
				pids = append(pids, f)
			}
		}
		return pids
	}
	if found := holds("cmdline"); len(found) > 0 {
		t.Errorf("the secret is in the arguments of %q", found)
	}
	if found := holds("environ"); len(found) == 0 {
		t.Error("no process has the secret in its environment, so the check above proves nothing")
	}
}
