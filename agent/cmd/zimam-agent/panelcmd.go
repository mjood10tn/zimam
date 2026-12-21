package main

import (
	"context"
	"flag"
	"fmt"
	"io"
	"os"
	"os/signal"
	"syscall"
	"time"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/audit"
	"github.com/mjood10tn/zimam/agent/internal/backup"
	"github.com/mjood10tn/zimam/agent/internal/bootstrap"
	"github.com/mjood10tn/zimam/agent/internal/config"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
)

// panelSetupLink is `zimam-agent panel setup-link` (design §4): the
// recovery path over SSH. It prints a new setup link and the panel IP
// allowlist.
func panelSetupLink(args []string, stdin io.Reader, stdout, stderr io.Writer) int {
	p := systemPaths()
	cfg, err := config.Load(p)
	if err != nil {
		fmt.Fprintf(stderr, "zimam-agent panel setup-link: %v\n", err)
		return 1
	}
	// /run is a tmpfs, and the audit lock lives there.
	if err := os.MkdirAll(p.LocksDir(), 0o700); err != nil {
		fmt.Fprintf(stderr, "zimam-agent panel setup-link: %v\n", err)
		return 1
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
	return setupLink(ctx, d, audit.Writer{Paths: p}, args, stdout, stderr)
}

// panelHTTPS checks that the panel answers over HTTPS, as an upgrade's
// health check does; tests replace it.
var panelHTTPS = func(ctx context.Context, d sysexec.Deps) error {
	if _, err := os.Stat(d.Paths.LetsEncryptCert("zimam-panel")); err != nil {
		return fmt.Errorf("the panel has no certificate yet (%w); run zimam-agent bootstrap --repair", err)
	}
	return bootstrap.PanelAnswers(ctx, d)
}

// setupLink checks that the panel answers over HTTPS, then runs
// zimam:setup-link as zimam and prints the link and the allowlist line
// that passed SetupLink's checks (R07-D16). It waits while a panel restore
// swaps the database the link is written to (v0.9.0 D9). The audit entry
// records the flag and the outcome, never the link.
func setupLink(ctx context.Context, d sysexec.Deps, w audit.Writer, args []string, stdout, stderr io.Writer) int {
	fs := flag.NewFlagSet("panel setup-link", flag.ContinueOnError)
	fs.SetOutput(io.Discard)
	clear := fs.Bool("clear-ip-allowlist", false, "")
	if err := fs.Parse(args); err != nil || fs.NArg() != 0 {
		fmt.Fprintln(stderr, "usage: zimam-agent panel setup-link [--clear-ip-allowlist]")
		return exitUsage
	}
	start := d.Now()
	var out []byte
	unlock, err := backup.WaitPanelRestore(ctx, d)
	if err == nil {
		defer unlock()
		if err = panelHTTPS(ctx, d); err != nil {
			err = fmt.Errorf("the panel doesn't answer over HTTPS, so a setup link wouldn't open: %w", err)
		} else {
			out, _, err = bootstrap.SetupLink(ctx, d, *clear)
		}
	}
	outcome := "ok"
	if err != nil {
		outcome = "error:" + string(contract.ErrInternal)
	}
	aerr := w.Write(audit.Entry{
		TS:      start,
		Actor:   "cli:root",
		Command: "panel setup-link",
		Params: audit.Redact(struct {
			ClearIPAllowlist bool `json:"clear_ip_allowlist"`
		}{*clear}),
		Outcome:    outcome,
		DurationMS: d.Now().Sub(start).Milliseconds(),
	})
	if err == nil {
		err = aerr
	}
	if err != nil {
		fmt.Fprintf(stderr, "zimam-agent panel setup-link: %v\n", err)
		return 1
	}
	stdout.Write(out)
	return 0
}
