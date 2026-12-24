package php

import (
	"bytes"
	"context"
	"errors"
	"io/fs"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"testing"
	"time"

	"github.com/mjood10tn/zimam/agent/internal/configtx"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
)

func TestEnsureRepoRejectsWrongKey(t *testing.T) {
	e := newEnv(t, otherKey(t), "/php/")
	e.run.Add(aptUpdate)
	err := EnsureRepo(context.Background(), e.d)
	if err == nil {
		t.Fatal("EnsureRepo accepted a key with another fingerprint")
	}
	other, ferr := CheckSingleCertificate(otherKey(t))
	if ferr != nil {
		t.Fatal(ferr)
	}
	for _, fpr := range []string{other, SuryFingerprint} {
		if !strings.Contains(err.Error(), fpr) {
			t.Errorf("the error doesn't name %s: %v", fpr, err)
		}
	}
	for _, path := range []string{e.p.SuryKeyring(), e.p.SurySources(), e.p.SuryPin()} {
		if _, err := os.Lstat(path); !errors.Is(err, fs.ErrNotExist) {
			t.Errorf("%s was written (Lstat: %v)", path, err)
		}
	}
	if calls := e.run.Calls(); len(calls) != 0 {
		t.Errorf("ran %q", commands(calls))
	}
}

func TestEnsureRepoMirrorPinHost(t *testing.T) {
	e := newEnv(t, fixture(t, "sury-apt.gpg"), "/mirror/sury/php/")
	e.run.Add(aptUpdate)
	if err := EnsureRepo(context.Background(), e.d); err != nil {
		t.Fatalf("EnsureRepo: %v", err)
	}
	pin := readFile(t, e.p.SuryPin())
	if !strings.Contains(pin, "Pin: origin \"127.0.0.1\"\n") || strings.Contains(pin, "packages.sury.org") {
		t.Errorf("the pin doesn't name the mirror's host:\n%s", pin)
	}
	src := readFile(t, e.p.SurySources())
	for _, want := range []string{"URIs: " + e.d.Config.PHPRepoURL + "\n", "Suites: resolute\n", "Signed-By: /etc/apt/keyrings/zimam-sury.gpg\n"} {
		if !strings.Contains(src, want) {
			t.Errorf("the source lacks %q:\n%s", want, src)
		}
	}
	if got := readFile(t, e.p.SuryKeyring()); got != string(fixture(t, "sury-apt.gpg")) {
		t.Error("the keyring written isn't the one downloaded")
	}
	for _, path := range []string{e.p.SuryKeyring(), e.p.SurySources(), e.p.SuryPin()} {
		if fi, err := os.Stat(path); err != nil {
			t.Error(err)
		} else if fi.Mode().Perm() != 0o644 {
			t.Errorf("%s: mode %v, want 0644", path, fi.Mode().Perm())
		}
	}
	calls := e.run.Calls()
	if want := []string{line(aptUpdate)}; !slices.Equal(commands(calls), want) {
		t.Errorf("ran %q, want %q", commands(calls), want)
	}
	if len(calls) > 0 && !slices.Contains(calls[0].Env, "DEBIAN_FRONTEND=noninteractive") {
		t.Errorf("apt-get ran with env %q", calls[0].Env)
	}
}

func TestEnsureRepoWritesArmoredKeyringAsBinary(t *testing.T) {
	// APT reads a .gpg keyring only in binary form.
	e := newEnv(t, fixture(t, "sury-apt.asc"), "/php/")
	e.run.Add(aptUpdate)
	if err := EnsureRepo(context.Background(), e.d); err != nil {
		t.Fatalf("EnsureRepo: %v", err)
	}
	k, err := os.ReadFile(e.p.SuryKeyring())
	if err != nil {
		t.Fatal(err)
	}
	if bytes.HasPrefix(k, []byte("-----BEGIN")) {
		t.Fatal("the keyring was written armored")
	}
	if fpr, err := CheckSingleCertificate(k); err != nil || fpr != SuryFingerprint {
		t.Errorf("the written keyring has %q, %v", fpr, err)
	}
}

func TestEnsureRepoRefusesHugeDownload(t *testing.T) {
	e := newEnv(t, bytes.Repeat([]byte{0x99}, 1<<20+1), "/php/")
	err := EnsureRepo(context.Background(), e.d)
	if err == nil || !strings.Contains(err.Error(), "larger than") {
		t.Errorf("EnsureRepo = %v, want a too-large error", err)
	}
}

func TestEnsureRepoRestoresOnUpdateFailure(t *testing.T) {
	e := newEnv(t, fixture(t, "sury-apt.gpg"), "/php/")
	for _, path := range []string{e.p.SuryKeyring(), e.p.SurySources(), e.p.SuryPin()} {
		mkdir(t, filepath.Dir(path))
		writeFile(t, path, "previous\n")
	}
	failing := aptUpdate
	failing.Result = sysexec.Result{ExitCode: 100, Stderr: []byte("E: The repository 'https://127.0.0.1/php resolute InRelease' is not signed.\n")}
	e.run.Add(failing)
	e.run.Add(aptUpdate) // the retest, with the previous files back
	err := EnsureRepo(context.Background(), e.d)
	var failed *configtx.TestFailed
	if !errors.As(err, &failed) || !strings.Contains(err.Error(), "is not signed") {
		t.Fatalf("EnsureRepo = %v, want a test failure with apt-get's output", err)
	}
	for _, path := range []string{e.p.SuryKeyring(), e.p.SurySources(), e.p.SuryPin()} {
		if got := readFile(t, path); got != "previous\n" {
			t.Errorf("%s = %q, want the previous file back", path, got)
		}
	}
}

// Maintenance's weekly refresh, php.install and bootstrap all set up the
// repository. One lock keeps their transactions on the same three files
// apart: each stages a .zimam-prev the other could replace.
func TestEnsureRepoWaitsForTheRepoLock(t *testing.T) {
	e := newEnv(t, fixture(t, "sury-apt.gpg"), "/php/")
	e.run.Add(aptUpdate)
	unlock, err := sysexec.Lock(context.Background(), e.p.AptRepoLock())
	if err != nil {
		t.Fatal(err)
	}
	ctx, cancel := context.WithTimeout(context.Background(), 200*time.Millisecond)
	defer cancel()
	err = EnsureRepo(ctx, e.d)
	unlock()
	if !errors.Is(err, context.DeadlineExceeded) {
		t.Fatalf("EnsureRepo = %v, want it to wait for the lock until the deadline", err)
	}
	for _, path := range []string{e.p.SuryKeyring(), e.p.SurySources(), e.p.SuryPin()} {
		if _, err := os.Lstat(path); !errors.Is(err, fs.ErrNotExist) {
			t.Errorf("%s was written while the lock was held (Lstat: %v)", path, err)
		}
	}
	if calls := e.run.Calls(); len(calls) != 0 {
		t.Errorf("ran %q while the lock was held", commands(calls))
	}
	if err := EnsureRepo(context.Background(), e.d); err != nil {
		t.Errorf("EnsureRepo after the lock was released: %v", err)
	}
}

// lockedUpdate is apt-get update losing the lists lock (apt 3.2).
func lockedUpdate() sysexec.Script {
	s := aptUpdate
	s.Result = sysexec.Result{ExitCode: 100, Stderr: []byte(
		"E: Could not get lock /var/lib/apt/lists/lock. It is held by process 1358 (apt-get)\nE: Unable to lock directory /var/lib/apt/lists/\n")}
	return s
}

func setListsLockWait(t *testing.T, wait, retry time.Duration) {
	t.Helper()
	oldWait, oldRetry := ListsLockWait, ListsLockRetry
	ListsLockWait, ListsLockRetry = wait, retry
	t.Cleanup(func() { ListsLockWait, ListsLockRetry = oldWait, oldRetry })
}

func TestAptUpdateWaitsForTheListsLock(t *testing.T) {
	broken := aptUpdate
	broken.Result = sysexec.Result{ExitCode: 100, Stderr: []byte("E: The repository is not signed.\n")}
	for _, c := range []struct {
		name    string
		scripts []sysexec.Script
		runs    int
		fails   bool
	}{
		{"then succeeds", []sysexec.Script{lockedUpdate(), lockedUpdate(), aptUpdate}, 3, false},
		{"gives up", []sysexec.Script{lockedUpdate()}, 6, true},
		{"no retry of another failure", []sysexec.Script{broken, aptUpdate}, 1, true},
	} {
		t.Run(c.name, func(t *testing.T) {
			setListsLockWait(t, 50*time.Millisecond, 10*time.Millisecond)
			run := sysexec.NewFakeRunner(c.scripts...)
			err := AptUpdateTest(context.Background(), sysexec.Deps{Run: run, Logf: t.Logf})
			var failed *configtx.TestFailed
			if errors.As(err, &failed) != c.fails || !c.fails && err != nil {
				t.Errorf("err = %v", err)
			}
			if n := len(run.Calls()); n != c.runs {
				t.Errorf("apt-get update ran %d times, want %d", n, c.runs)
			}
		})
	}
}

func TestAptUpdateStopsOnCancel(t *testing.T) {
	setListsLockWait(t, time.Hour, time.Hour)
	run := sysexec.NewFakeRunner(lockedUpdate())
	ctx, cancel := context.WithCancel(context.Background())
	defer cancel()
	_, err := AptUpdate(ctx, sysexec.Deps{Run: run, Logf: func(string, ...any) { cancel() }})
	if !errors.Is(err, context.Canceled) {
		t.Fatalf("err = %v, want context.Canceled", err)
	}
	if !updateCmd().KillGroup {
		t.Error("a stop ends apt-get without the programs it downloads with")
	}
}
