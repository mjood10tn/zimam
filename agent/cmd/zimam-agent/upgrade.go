package main

import (
	"context"
	"errors"
	"fmt"
	"io"
	"os"
	"os/signal"
	"syscall"
	"time"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/audit"
	"github.com/mjood10tn/zimam/agent/internal/backup"
	"github.com/mjood10tn/zimam/agent/internal/config"
	"github.com/mjood10tn/zimam/agent/internal/helper"
	"github.com/mjood10tn/zimam/agent/internal/paths"
	"github.com/mjood10tn/zimam/agent/internal/release"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
	"github.com/mjood10tn/zimam/agent/internal/upgrade"
)

// runUpgrade is `zimam-agent upgrade <version>`: the zimam.upgrade job's
// code, run as root from a shell and audited as cli:root (global rule 7).
func runUpgrade(args []string, stdin io.Reader, stdout, stderr io.Writer) int {
	if len(args) != 1 {
		fmt.Fprintln(stderr, "usage: zimam-agent upgrade <version>")
		return exitUsage
	}
	params := contract.ZimamUpgradeParams{Version: contract.ReleaseVersion(args[0])}
	if err := params.Validate(); err != nil {
		fmt.Fprintf(stderr, "zimam-agent upgrade: %q %v\n", args[0], err)
		return exitUsage
	}
	return runCLIUpgrade("zimam.upgrade", params, stdout, stderr, func(ctx context.Context, d upgrade.Deps) (contract.UpgradeResult, error) {
		return upgrade.Run(ctx, d, params.Version)
	})
}

// runCLIUpgrade runs an upgrade or a rollback as root, with progress on
// stderr, and audits it as cli:root under the job command's name.
func runCLIUpgrade(command string, params any, stdout, stderr io.Writer,
	do func(ctx context.Context, d upgrade.Deps) (contract.UpgradeResult, error)) int {
	fail := func(err error) int {
		fmt.Fprintf(stderr, "zimam-agent %s: %v\n", command, err)
		return 1
	}
	if os.Geteuid() != 0 {
		return fail(errors.New("must run as root"))
	}
	p := systemPaths()
	d, err := upgradeDeps(p, stderr)
	if err != nil {
		return fail(err)
	}
	ctx, stop := signal.NotifyContext(context.Background(), syscall.SIGTERM, os.Interrupt)
	defer stop()
	start := time.Now()
	// Not while a panel restore's swap waits to be undone (v0.9.0 D9),
	// checked once the upgrade lock is held.
	d.Precheck = func() error { return backup.CheckPanelRestoreFinished(p) }
	d.CLI = true
	res, err := do(ctx, d)
	outcome := "ok"
	if ae := (*contract.AgentError)(nil); errors.As(err, &ae) {
		outcome = "error:" + string(ae.Code)
	} else if err != nil {
		outcome = "error:" + string(contract.ErrInternal)
	}
	if aerr := (audit.Writer{Paths: p}).Write(audit.Entry{
		TS: start, Actor: "cli:root", Command: command, Params: audit.Redact(params),
		Outcome: outcome, DurationMS: time.Since(start).Milliseconds(),
	}); err == nil {
		err = aerr
	}
	if err != nil {
		return fail(err)
	}
	fmt.Fprintf(stdout, "Zimam %s is installed (was %s).\n", res.To, res.From)
	return 0
}

// upgradeDeps is a real server's upgrade.Deps, logging to stderr.
func upgradeDeps(p paths.Paths, stderr io.Writer) (upgrade.Deps, error) {
	cfg, err := config.Load(p)
	if err != nil {
		return upgrade.Deps{}, err
	}
	return upgrade.SystemDeps(sysexec.Deps{
		Paths:  p,
		Run:    sysexec.ExecRunner{},
		Config: cfg,
		Logf:   func(format string, args ...any) { fmt.Fprintf(stderr, format+"\n", args...) },
		Now:    time.Now,
	}, &helper.Client{AgentBinary: p.AgentBinary()})
}

// recoverUpgrade puts the installed release back after an upgrade a crash
// interrupted mid-swap (R07 review focus), and ends a killed run from the
// command line in the panel's history. serve and maintenance run it as they
// start; it never stops them.
func recoverUpgrade(ctx context.Context, p paths.Paths, stderr io.Writer) {
	if st, err := release.LoadState(p, release.Version); err == nil && st.Pending == nil && !upgrade.UnfinishedCLIRun(p) {
		return
	}
	d, err := upgradeDeps(p, stderr)
	if err == nil {
		_, err = upgrade.Recover(ctx, d)
	}
	if err != nil {
		fmt.Fprintf(stderr, "checking for an interrupted upgrade: %v\n", err)
	}
}

// recoverPanelRestore puts the panel's database from before back after a
// panel restore a crash cut short mid-swap (v0.9.0 D9). serve and
// maintenance run it as they start; it never stops them.
func recoverPanelRestore(ctx context.Context, p paths.Paths, cfg config.Agent, stderr io.Writer) {
	d := sysexec.Deps{
		Paths:  p,
		Run:    sysexec.ExecRunner{},
		Config: cfg,
		Logf:   func(format string, args ...any) { fmt.Fprintf(stderr, format+"\n", args...) },
		Now:    time.Now,
	}
	env := backup.RestoreEnv{Helper: &helper.Client{AgentBinary: p.AgentBinary()}, Lookup: helper.LookupAccount}
	if _, err := backup.RecoverPanelRestore(ctx, d, env); err != nil {
		fmt.Fprintf(stderr, "checking for an interrupted panel restore: %v\n", err)
	}
}
