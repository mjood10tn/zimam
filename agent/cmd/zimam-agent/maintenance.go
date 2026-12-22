package main

import (
	"context"
	"fmt"
	"io"
	"os"
	"os/signal"
	"syscall"
	"time"

	"github.com/mjood10tn/zimam/agent/internal/audit"
	"github.com/mjood10tn/zimam/agent/internal/config"
	"github.com/mjood10tn/zimam/agent/internal/helper"
	"github.com/mjood10tn/zimam/agent/internal/maintenance"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
	"github.com/mjood10tn/zimam/agent/internal/upgrade"
)

// runMaintenance is `zimam-agent maintenance`, which zimam-maintenance.timer
// runs every 15 minutes (design §11.3). It logs to stderr, which is the
// journal under the timer.
func runMaintenance(args []string, stdin io.Reader, stdout, stderr io.Writer) int {
	if len(args) != 0 {
		fmt.Fprintln(stderr, "usage: zimam-agent maintenance")
		return exitUsage
	}
	fail := func(err error) int {
		fmt.Fprintf(stderr, "zimam-agent maintenance: %v\n", err)
		return 1
	}
	p := systemPaths()
	cfg, err := config.Load(p)
	if err != nil {
		return fail(err)
	}
	// /run is a tmpfs: after a reboot the timer may run before anything
	// else has made the locks directory.
	if err := os.MkdirAll(p.LocksDir(), 0o700); err != nil {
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
	recoverUpgrade(ctx, p, stderr)
	recoverPanelRestore(ctx, p, cfg, stderr)
	jobs := jobManager(p, cfg, -1)
	w := audit.Writer{Paths: p}
	releases := func(ctx context.Context) error {
		ud, err := upgradeDeps(p, stderr)
		if err != nil {
			return err
		}
		return upgrade.Maintain(ctx, ud, jobs, w)
	}
	if err := maintenance.Run(ctx, d, jobs, maintenance.Homes{Helper: &helper.Client{AgentBinary: p.AgentBinary()}, Lookup: helper.LookupAccount}, w, releases); err != nil {
		return fail(err)
	}
	return 0
}
