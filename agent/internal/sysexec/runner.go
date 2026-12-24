// Package sysexec runs programs and takes file locks for the agent. Every
// package that touches the system takes a Deps and runs commands through its
// Runner, never os/exec directly.
package sysexec

import (
	"bytes"
	"context"
	"errors"
	"fmt"
	"io"
	"net"
	"net/http"
	"os/exec"
	"path/filepath"
	"strings"
	"syscall"
	"time"
	"unicode"

	"github.com/mjood10tn/zimam/agent/internal/config"
	"github.com/mjood10tn/zimam/agent/internal/fetch"
	"github.com/mjood10tn/zimam/agent/internal/paths"
)

// baseEnv is the whole environment of every command, before Cmd.Env.
var baseEnv = []string{"PATH=/usr/sbin:/usr/bin:/sbin:/bin", "LANG=C.UTF-8"}

// Cmd is one program to run. It never goes through a shell; Path must be
// absolute; secrets travel only in Stdin, never in Args. The one secret in Env
// is REDISCLI_AUTH, the Valkey admin password, since valkey-cli reads it from
// there and from no other place that keeps it out of argv.
type Cmd struct {
	Path  string
	Args  []string
	Env   []string // added to PATH=/usr/sbin:/usr/bin:/sbin:/bin and LANG=C.UTF-8
	Stdin io.Reader
	// Stdout, when set, receives the program's stdout as it is written,
	// uncapped, and Result.Stdout stays empty: for a stream too large to
	// hold, a database dump (R05-D5).
	Stdout io.Writer
	Dir    string
	// KillGroup starts the program in its own process group and, when ctx
	// ends, kills the whole group, not only the program: logrotate's gzip
	// child would otherwise outlive it.
	KillGroup bool
	// Setsid starts the program in a new session, so it has no controlling
	// terminal: a program root starts for zimam can't open root's /dev/tty.
	// A session leader leads its own process group, so KillGroup still kills
	// the whole group with it.
	Setsid bool
}

type Result struct {
	Stdout, Stderr []byte
	ExitCode       int
}

// Runner runs one program. A non-zero exit returns the Result together with
// an *ExitError, so a failure can't be mistaken for success; callers that
// expect a non-zero code read it from the Result.
type Runner interface {
	Run(ctx context.Context, c Cmd) (Result, error)
}

// KilledBySignal is what the errors say of a program that didn't exit by
// itself. docs/guide/backups.md quotes it.
const KilledBySignal = "killed by a signal, as happens when memory runs out"

// ExitError reports a program that ran and exited non-zero.
type ExitError struct {
	Path   string
	Code   int // -1 when a signal ended it
	Stderr []byte
}

func (e *ExitError) Error() string {
	msg := fmt.Sprintf("%s exited with code %d", e.Path, e.Code)
	if e.Code < 0 {
		msg = e.Path + " was " + KilledBySignal
	}
	if s := bytes.TrimSpace(e.Stderr); len(s) > 0 {
		const tail = 500 // the end of stderr usually holds the reason
		if len(s) > tail {
			s = s[len(s)-tail:]
		}
		// Root prints this to a terminal, and the program may be one an
		// unprivileged user controls: no control characters, so no escape
		// sequences (C1 ones and raw bytes of them too).
		msg += ": " + strings.Map(func(r rune) rune {
			if r != '\n' && r != '\t' && unicode.IsControl(r) {
				return -1
			}
			return r
		}, strings.ToValidUTF8(string(s), ""))
	}
	return msg
}

func checkPath(path string) error {
	if !filepath.IsAbs(path) {
		return fmt.Errorf("sysexec: %q is not an absolute path", path)
	}
	return nil
}

// Output caps. Callers parse stdout whole, so more than maxStdout fails the
// run rather than being cut silently. Stderr only explains a failure, so its
// last maxStderr bytes are kept. Variables, so tests can lower them.
var (
	maxStdout = 64 << 20
	maxStderr = 1 << 20
)

// ErrOutputTooLarge reports a program whose stdout passed maxStdout.
var ErrOutputTooLarge = errors.New("output too large")

// headBuffer keeps the first max bytes written to it. It accepts the rest
// without keeping it, so the program isn't stopped by a broken pipe.
type headBuffer struct {
	buf  bytes.Buffer
	max  int
	over bool
}

func (b *headBuffer) Write(p []byte) (int, error) {
	n := len(p)
	if room := b.max - b.buf.Len(); len(p) > room {
		b.over = true
		p = p[:max(room, 0)]
	}
	b.buf.Write(p)
	return n, nil
}

// tailBuffer keeps the last max bytes written to it.
type tailBuffer struct {
	buf []byte
	max int
}

func (b *tailBuffer) Write(p []byte) (int, error) {
	n := len(p)
	if len(p) >= b.max {
		b.buf = append(b.buf[:0], p[len(p)-b.max:]...)
		return n, nil
	}
	if drop := len(b.buf) + len(p) - b.max; drop > 0 {
		b.buf = b.buf[:copy(b.buf, b.buf[drop:])]
	}
	b.buf = append(b.buf, p...)
	return n, nil
}

// ExecRunner is the Runner that starts real processes.
type ExecRunner struct{}

func (ExecRunner) Run(ctx context.Context, c Cmd) (Result, error) {
	if err := checkPath(c.Path); err != nil {
		return Result{}, err
	}
	cmd := exec.CommandContext(ctx, c.Path, c.Args...)
	cmd.Env = append(append([]string{}, baseEnv...), c.Env...)
	cmd.Stdin = c.Stdin
	cmd.Dir = c.Dir
	if c.KillGroup || c.Setsid {
		// Setsid with Setpgid fails: after setsid the child already leads its
		// group. So Setsid alone stands for both.
		cmd.SysProcAttr = &syscall.SysProcAttr{Setsid: c.Setsid, Setpgid: !c.Setsid}
	}
	if c.KillGroup {
		cmd.Cancel = func() error { return syscall.Kill(-cmd.Process.Pid, syscall.SIGKILL) }
	}
	stdout, stderr := &headBuffer{max: maxStdout}, &tailBuffer{max: maxStderr}
	cmd.Stdout = stdout
	if c.Stdout != nil {
		cmd.Stdout = c.Stdout
	}
	cmd.Stderr = stderr
	err := Wait(ctx, cmd)
	res := Result{Stdout: stdout.buf.Bytes(), Stderr: stderr.buf}
	var exitErr *exec.ExitError
	if errors.As(err, &exitErr) {
		res.ExitCode = exitErr.ExitCode()
	}
	if ctx.Err() != nil {
		return res, ctx.Err()
	}
	if stdout.over {
		return res, fmt.Errorf("sysexec: %s wrote more than %d bytes: %w", c.Path, maxStdout, ErrOutputTooLarge)
	}
	if exitErr != nil {
		return res, &ExitError{Path: c.Path, Code: res.ExitCode, Stderr: res.Stderr}
	}
	return res, err
}

// EndEarly returns a ctx that ends that much before its deadline, for steps
// whose undo has to fit within ctx's own time. Without a deadline it only
// follows ctx.
func EndEarly(ctx context.Context, by time.Duration) (context.Context, context.CancelFunc) {
	deadline, ok := ctx.Deadline()
	if !ok {
		return context.WithCancel(ctx)
	}
	return context.WithDeadline(ctx, deadline.Add(-by))
}

// Deps is what every system-touching package takes (php, nginx, systemd,
// logpolicy, acme, sites, checks, logs, maintenance, bootstrap). Packages
// that need the helper or the audit writer take them as extra arguments.
type Deps struct {
	Paths  paths.Paths
	Run    Runner
	Config config.Agent
	Logf   func(format string, args ...any) // the job log, or stderr for CLI runs
	Now    func() time.Time
	HTTP   *http.Client // downloads; nil means defaultHTTP
	DNS    Resolver     // nil means net.DefaultResolver
}

// Resolver looks up a host's addresses, as *net.Resolver does.
type Resolver interface {
	LookupIPAddr(ctx context.Context, host string) ([]net.IPAddr, error)
}

// DNSResolver returns the resolver lookups use.
func (d Deps) DNSResolver() Resolver {
	if d.DNS != nil {
		return d.DNS
	}
	return net.DefaultResolver
}

// defaultHTTP is the client for downloads when Deps.HTTP is nil. Its timeout
// covers the whole request, body included.
var defaultHTTP = &http.Client{Timeout: 5 * time.Minute}

// HTTPClient returns the client downloads use. A redirect may only lead to
// an https URL; the first request goes to whatever URL the caller gives.
func (d Deps) HTTPClient() *http.Client {
	if d.HTTP != nil {
		return fetch.HTTPSOnly(d.HTTP)
	}
	return fetch.HTTPSOnly(defaultHTTP)
}
