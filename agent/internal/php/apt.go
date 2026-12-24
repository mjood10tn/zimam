package php

import (
	"bytes"
	"context"
	"fmt"
	"io"
	"net/http"
	"net/url"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"time"

	"github.com/mjood10tn/zimam/agent/internal/configtx"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
	"github.com/mjood10tn/zimam/agent/internal/templates"
)

const (
	AptGet          = "/usr/bin/apt-get"
	maxKeyringBytes = 1 << 20
)

// AptLockWait makes apt-get wait for a dpkg lock that another job or
// unattended-upgrades holds, instead of failing at once. It doesn't cover the
// package lists' lock, which apt-get update takes: AptUpdate waits for that.
var AptLockWait = []string{"-o", "DPkg::Lock::Timeout=300"}

var AptEnv = []string{"DEBIAN_FRONTEND=noninteractive"}

// How long AptUpdate waits for the lists lock, and between tries. Whoever
// holds it is running apt-get update, which takes seconds. The wait fits in
// maintenance's repository step (3 min) and, with the dpkg lock's 300 s, in the
// shortest jobs that install packages (600 s). Variables, so tests can shorten
// them.
var (
	ListsLockWait  = 2 * time.Minute
	ListsLockRetry = 5 * time.Second
)

// listsLocked is what apt-get update prints, before it exits 100, while
// another process (apt-daily.service, another job) holds the lists lock.
const listsLocked = "E: Could not get lock /var/lib/apt/lists/lock."

// AptUpdate runs apt-get update, and runs it again for up to ListsLockWait
// while the lists lock is taken. Any other failure returns at once.
func AptUpdate(ctx context.Context, d sysexec.Deps) (sysexec.Result, error) {
	return aptUpdater{d}.Run(ctx, updateCmd())
}

// AptUpdateTest is AptUpdate as configtx's test of a repository's files.
func AptUpdateTest(ctx context.Context, d sysexec.Deps) error {
	return configtx.RunTest(ctx, aptUpdater{d}, updateCmd())
}

// updateCmd ends, when it is stopped, with the programs apt-get downloads
// with: maintenance runs it too, whose unit doesn't end them.
func updateCmd() sysexec.Cmd {
	return sysexec.Cmd{Path: AptGet, Args: append(slices.Clone(AptLockWait), "update"), Env: AptEnv, KillGroup: true}
}

// aptUpdater is the Runner behind both, so RunTest sees only the last try.
type aptUpdater struct{ d sysexec.Deps }

func (u aptUpdater) Run(ctx context.Context, c sysexec.Cmd) (sysexec.Result, error) {
	out, _, err := RunWhileLocked(ctx, u.d, c, ListsLockWait, ListsLockRetry,
		"Another program is using the package lists; waiting up to %s for it",
		func(out sysexec.Result) bool { return bytes.Contains(out.Stderr, []byte(listsLocked)) })
	return out, err
}

// RunWhileLocked runs cmd, and runs it again every retry, for up to wait,
// while locked says it failed on a lock another process holds. The first time
// it waits, it logs waiting, a format for wait. stillLocked reports that the
// wait ran out; out and err are then the last run's. The retry sits here, not
// in the runner, so the job's cancel lock is free between tries.
func RunWhileLocked(ctx context.Context, d sysexec.Deps, cmd sysexec.Cmd, wait, retry time.Duration, waiting string,
	locked func(sysexec.Result) bool) (out sysexec.Result, stillLocked bool, err error) {
	for waited := time.Duration(0); ; waited += retry {
		out, err = d.Run.Run(ctx, cmd)
		if err == nil || !locked(out) {
			return out, false, err
		}
		if waited+retry > wait {
			return out, true, err
		}
		if waited == 0 {
			d.Logf(waiting, wait)
		}
		select {
		case <-ctx.Done():
			return out, false, ctx.Err()
		case <-time.After(retry):
		}
	}
}

// EnsureRepo sets up the sury repository (§8.2). It downloads
// <php_repo_url>apt.gpg and checks its fingerprint before writing anything,
// then writes the keyring, the deb822 source and the pin through configtx,
// with apt-get update as the test. Each run fetches the keyring again, so a
// key whose expiry sury has extended gets refreshed.
//
// Bootstrap, php.install and maintenance's weekly refresh all call it. It
// holds the repository lock throughout, so their transactions on the same
// three files never overlap. The locks directory must exist.
func EnsureRepo(ctx context.Context, d sysexec.Deps) error {
	unlock, err := sysexec.Lock(ctx, d.Paths.AptRepoLock())
	if err != nil {
		return err
	}
	defer unlock()
	repo, err := url.Parse(d.Config.PHPRepoURL)
	if err != nil {
		return err
	}
	keyURL := repo.JoinPath("apt.gpg").String()
	d.Logf("Downloading %s", keyURL)
	raw, err := Download(ctx, d.HTTPClient(), keyURL)
	if err != nil {
		return err
	}
	fpr, err := CheckSingleCertificate(raw)
	if err != nil {
		return fmt.Errorf("%s: %w", keyURL, err)
	}
	keyring, err := BinaryKeyring(raw)
	if err != nil {
		return fmt.Errorf("%s: %w", keyURL, err)
	}
	if fpr != SuryFingerprint {
		return fmt.Errorf("%s holds key %s, not sury's %s", keyURL, fpr, SuryFingerprint)
	}
	data := templates.SuryRepo{URL: d.Config.PHPRepoURL, Host: repo.Hostname()}
	sources, err := templates.Render("apt/zimam-sury.sources", data)
	if err != nil {
		return err
	}
	pin, err := templates.Render("apt/zimam-sury.pref", data)
	if err != nil {
		return err
	}
	changes := []configtx.Change{
		configtx.RootFile(d.Paths.SuryKeyring(), keyring, 0o644),
		configtx.RootFile(d.Paths.SurySources(), sources, 0o644),
		configtx.RootFile(d.Paths.SuryPin(), pin, 0o644),
	}
	for _, c := range changes {
		if err := os.MkdirAll(filepath.Dir(c.Path), 0o755); err != nil {
			return err
		}
	}
	d.Logf("Writing the sury keyring, source and pin, then running apt-get update")
	return configtx.Apply(ctx, changes, func(ctx context.Context) error {
		return AptUpdateTest(ctx, d)
	})
}

// Download fetches a small file, such as a keyring, over HTTPS.
func Download(ctx context.Context, c *http.Client, u string) ([]byte, error) {
	req, err := http.NewRequestWithContext(ctx, http.MethodGet, u, nil)
	if err != nil {
		return nil, err
	}
	resp, err := c.Do(req)
	if err != nil {
		return nil, err
	}
	defer resp.Body.Close()
	if resp.StatusCode != http.StatusOK {
		return nil, fmt.Errorf("downloading %s: %s", u, resp.Status)
	}
	b, err := io.ReadAll(io.LimitReader(resp.Body, maxKeyringBytes+1))
	if err != nil {
		return nil, fmt.Errorf("downloading %s: %w", u, err)
	}
	if len(b) > maxKeyringBytes {
		return nil, fmt.Errorf("%s is larger than %d bytes", u, maxKeyringBytes)
	}
	return b, nil
}

// InstallPackages installs other packages Zimam needs on first use, such as
// git and unzip for deploys (R02-D7), the way PHP's are installed: after
// apt-get update, without recommends, never stopping at a dpkg question,
// and finishing a dpkg run that a killed job interrupted. The job's
// package guard keeps job.cancel from stopping it midway.
func InstallPackages(ctx context.Context, d sysexec.Deps, pkgs ...string) error {
	if len(pkgs) == 0 {
		return nil
	}
	d.Logf("Installing %s", strings.Join(pkgs, ", "))
	if _, err := AptUpdate(ctx, d); err != nil {
		return err
	}
	args := append(slices.Clone(AptLockWait), "-o", "Dpkg::Options::=--force-confdef", "-o", "Dpkg::Options::=--force-confold",
		"install", "-y", "--no-install-recommends")
	return AptGetRepairing(ctx, d, append(args, pkgs...))
}
