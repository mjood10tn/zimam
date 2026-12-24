package main

import (
	"context"
	"errors"
	"fmt"
	"io"
	"os"
	"os/signal"
	"os/user"
	"syscall"
	"time"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/audit"
	"github.com/mjood10tn/zimam/agent/internal/backup"
	"github.com/mjood10tn/zimam/agent/internal/config"
	"github.com/mjood10tn/zimam/agent/internal/helper"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
)

// backupRun is `zimam-agent backup run <plan>`, which the plan's timer runs
// (R05-D7). It shares backup.run's code and logs to stderr, the journal
// under the timer.
func backupRun(args []string, stdin io.Reader, stdout, stderr io.Writer) int {
	if len(args) != 1 || contract.PlanID(args[0]).Validate() != nil {
		fmt.Fprintln(stderr, "usage: zimam-agent backup run <plan>")
		return exitUsage
	}
	fail := func(err error) int {
		fmt.Fprintf(stderr, "zimam-agent backup run: %v\n", err)
		return 1
	}
	p := systemPaths()
	cfg, err := config.Load(p)
	if err != nil {
		return fail(err)
	}
	if err := os.MkdirAll(p.LocksDir(), 0o700); err != nil {
		return fail(err)
	}
	gid, err := jobLogGID(user.LookupGroup)
	if err != nil {
		return fail(err)
	}
	ctx, stop := signal.NotifyContext(context.Background(), syscall.SIGTERM, os.Interrupt)
	defer stop()
	d := sysexec.Deps{
		Paths:  p,
		Run:    sysexec.ExecRunner{},
		Config: cfg,
		Logf:   func(format string, args ...any) { fmt.Fprintf(stderr, format+"\n", args...) },
		Now:    time.Now,
	}
	env := backup.RunEnv{Helper: &helper.Client{AgentBinary: p.AgentBinary()}, Lookup: helper.LookupAccount, LogGID: gid}
	return runBackup(ctx, d, env, audit.Writer{Paths: p}, contract.PlanID(args[0]), stderr)
}

// runPlan runs a backup plan; tests replace it.
var runPlan = backup.RunPlan

// runTime is how long a timer's run may take. The plan's service is stopped
// after TimeoutStartSec=6h, and backup.run's job has the same limit; the run
// ends a little before, as a job does, so it can still record how it went.
// The time limits of its parts come from it.
const runTime = 6*time.Hour - 10*time.Second

// runBackup runs the plan and audits the run as cli:root (global rule 7).
// A plan already running is skipped with exit 0: the timer fired during a
// long run, or the owner started one from the panel.
func runBackup(ctx context.Context, d sysexec.Deps, env backup.RunEnv, w audit.Writer, plan contract.PlanID, stderr io.Writer) int {
	start := d.Now()
	ctx, cancel := context.WithTimeout(ctx, runTime)
	defer cancel()
	_, err := runPlan(ctx, d, env, plan, contract.TriggerTimer)
	outcome := "ok"
	var ae *contract.AgentError
	switch {
	case errors.As(err, &ae):
		outcome = "error:" + string(ae.Code)
	case err != nil:
		outcome = "error:" + string(contract.ErrInternal)
	}
	aerr := w.Write(audit.Entry{
		TS:         start,
		Actor:      "cli:root",
		Command:    "backup run",
		Params:     audit.Redact(contract.BackupRunParams{Plan: plan}),
		Outcome:    outcome,
		DurationMS: d.Now().Sub(start).Milliseconds(),
	})
	if ae != nil && ae.Code == contract.ErrBusy {
		fmt.Fprintf(stderr, "zimam-agent backup run: %s; this run is skipped\n", ae.Message)
		err = nil
	}
	if err == nil {
		err = aerr
	}
	if err != nil {
		fmt.Fprintf(stderr, "zimam-agent backup run: %v\n", err)
		return 1
	}
	return 0
}
