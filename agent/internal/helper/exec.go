package helper

import (
	"bufio"
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"maps"
	"os"
	"os/exec"
	"os/signal"
	"path/filepath"
	"slices"
	"strconv"
	"strings"
	"sync"
	"syscall"
	"time"
	"unicode/utf8"

	"golang.org/x/sys/unix"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/composer/pin"
	"github.com/mjood10tn/zimam/agent/internal/paths"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
)

// The exec operation (R02-D1) runs one program of a fixed set as the site
// user: in a new session, in a directory inside the home, with only an
// allowlisted environment, umask 027 and descriptors 0-2. Its output comes
// back to the agent in frames on the helper's stdout:
//
//	L <n>\n<n bytes>   one line for the job log (stdout and stderr, or only
//	                   stderr in capture mode)
//	C <n>\n<n bytes>   raw stdout, in capture mode
//	{"exit_code":N}\n  the end: the program's exit code
//
// Every line of the program goes through an L frame, so the program can't
// forge the end.

// Output limits (R02-D1): each line is cut at MaxExecLineBytes, and the job
// log gets at most MaxExecLogBytes of a run, newlines counted so blank lines
// aren't free, then one notice.
const (
	MaxExecLineBytes = 16 << 10
	MaxExecLogBytes  = 16 << 20
)

const (
	execLineCutMarker  = " [line cut at 16 KiB]"
	execTotalCapNotice = "[output passed 16 MiB; the rest is not logged]"
	// maxExecFrame is the largest frame the client accepts: a cut line with
	// its marker, or one capture chunk.
	maxExecFrame = 64 << 10
	// execKillWait is how long the helper waits for the output pipes after
	// the program's process group is killed: a process that left the group
	// may still hold them.
	execKillWait = 5 * time.Second
)

// composerPhar is the pinned Composer (R02-D6, spike amendment A9), at its
// production path: the helper runs on the server, never under a test root.
var composerPhar = paths.Paths{}.ComposerPhar(pin.Version)

// execProgram is one program the helper may run.
type execProgram struct {
	path  string   // absolute; "" for the PHP programs, which use /usr/bin/php<v>
	lead  []string // fixed arguments before the agent's
	noArg bool     // the agent may add no arguments
	stdin bool     // takes its script from the agent, on the helper's stdin; the program's own stdin is always /dev/null
	php   bool     // may take a PHP version, only to put that php first in PATH
	env   []string // environment keys the agent may set, besides PATH, HOME and LANG
	// secretEnv is the environment key for ExecRequest.Secret; "" takes none.
	// It is never set together with stdin: both arrive on the helper's stdin.
	secretEnv string
}

// scriptFD is where the deploy script reaches bash. It can't be bash's
// stdin: every command the script starts would share it, and one that reads
// its stdin (ssh, cat, mysql) would swallow the rest of the script, which
// bash then takes for the script's end.
const scriptFD = "/dev/fd/3"

// scriptPrologue goes before the script's first line, on that line, so the
// script's line numbers stay right. bash has opened the script on a
// descriptor of its own by then (255, close-on-exec), so closing 3 keeps
// the script out of every command it starts.
const scriptPrologue = "exec 3<&-;"

// GitSecretEnv is the environment variable git gets ExecRequest.Secret in,
// for its --config-env.
const GitSecretEnv = "ZIMAM_GIT_AUTH"

var execPrograms = map[string]execProgram{
	"git": {path: "/usr/bin/git", secretEnv: GitSecretEnv,
		env: []string{"GIT_SSH_COMMAND", "GIT_TERMINAL_PROMPT", "GIT_CONFIG_NOSYSTEM", "GIT_CONFIG_GLOBAL", "GIT_ALLOW_PROTOCOL"}},
	"ssh-keygen": {path: "/usr/bin/ssh-keygen"},
	"php":        {},
	"artisan":    {lead: []string{"artisan"}},
	"composer": {lead: []string{composerPhar},
		env: []string{"COMPOSER_HOME", "COMPOSER_CACHE_DIR", "COMPOSER_NO_INTERACTION"}},
	// R02-D2: the script comes on the helper's stdin, never in argv; bash
	// reads it from scriptFD.
	"deploy-script": {path: "/bin/bash", lead: []string{"--noprofile", "--norc", "-eo", "pipefail", scriptFD}, noArg: true, stdin: true, php: true},
}

// ProgramArgv returns the absolute path of the program name and the fixed
// arguments that come before the agent's. The PHP programs (php, artisan,
// composer) need a supported PHP version; the others ignore it here.
func ProgramArgv(name string, php contract.PHPVersion) (string, []string, error) {
	p, ok := execPrograms[name]
	if !ok {
		return "", nil, fmt.Errorf("exec: %q is not a program the helper runs", name)
	}
	path := p.path
	if path == "" {
		if err := php.Validate(); err != nil {
			return "", nil, fmt.Errorf("exec %s: PHP version %q %w", name, php, err)
		}
		path = "/usr/bin/php" + string(php)
	}
	return path, slices.Clone(p.lead), nil
}

// execSpec is the exec operation's one argument, as JSON.
type execSpec struct {
	Program    string              `json:"program"`
	PHP        contract.PHPVersion `json:"php,omitempty"`
	Args       []string            `json:"args,omitempty"`
	Dir        string              `json:"dir,omitempty"`         // relative to the home; "" is the home
	Env        []string            `json:"env,omitempty"`         // KEY=value, keys unique
	CaptureMax int64               `json:"capture_max,omitempty"` // > 0: capture mode
	Secret     bool                `json:"secret,omitempty"`      // the helper's stdin is the program's secret
}

func (s execSpec) validate() error {
	p, ok := execPrograms[s.Program]
	if !ok {
		return fmt.Errorf("exec: %q is not a program the helper runs", s.Program)
	}
	if p.path == "" {
		if _, _, err := ProgramArgv(s.Program, s.PHP); err != nil {
			return err
		}
	} else if s.PHP != "" {
		if !p.php {
			return fmt.Errorf("exec %s: takes no PHP version", s.Program)
		}
		if err := s.PHP.Validate(); err != nil {
			return fmt.Errorf("exec %s: PHP version %q %w", s.Program, s.PHP, err)
		}
	}
	if s.Secret && p.secretEnv == "" {
		return fmt.Errorf("exec %s: takes no secret", s.Program)
	}
	if p.noArg && len(s.Args) > 0 {
		return fmt.Errorf("exec %s: takes no arguments", s.Program)
	}
	// Invalid UTF-8 would change on its way through JSON.
	for _, a := range s.Args {
		if strings.IndexByte(a, 0) >= 0 || !utf8.ValidString(a) {
			return fmt.Errorf("exec %s: an argument contains NUL or invalid UTF-8", s.Program)
		}
	}
	if !utf8.ValidString(s.Dir) {
		return fmt.Errorf("exec %s: the directory is not valid UTF-8", s.Program)
	}
	if s.Dir != "" && !filepath.IsLocal(s.Dir) {
		return fmt.Errorf("exec %s: the directory %q is not inside the home", s.Program, s.Dir)
	}
	seen := map[string]bool{}
	for _, kv := range s.Env {
		k, v, ok := strings.Cut(kv, "=")
		if !ok {
			return fmt.Errorf("exec %s: the environment entry %q has no value", s.Program, k)
		}
		if seen[k] {
			return fmt.Errorf("exec %s: the environment variable %q is set twice", s.Program, k)
		}
		seen[k] = true
		if !slices.Contains(p.env, k) {
			return fmt.Errorf("exec %s: the environment variable %q is not allowed", s.Program, k)
		}
		if strings.ContainsAny(v, "\x00\n") || !utf8.ValidString(v) {
			return fmt.Errorf("exec %s: the environment variable %s has a bad value", s.Program, k)
		}
		if k == "COMPOSER_NO_INTERACTION" && v != "1" {
			return fmt.Errorf("exec %s: the environment variable %s must be 1", s.Program, k)
		}
	}
	if s.CaptureMax < 0 {
		return fmt.Errorf("exec %s: the capture limit can't be negative", s.Program)
	}
	return nil
}

func decodeExecSpec(arg string) (execSpec, error) {
	var s execSpec
	if err := contract.DecodeStrict([]byte(arg), &s); err != nil {
		return execSpec{}, usageError{fmt.Errorf("exec: the request: %w", err)}
	}
	if err := s.validate(); err != nil {
		return execSpec{}, usageError{err}
	}
	return s, nil
}

// execEnv is the program's whole environment: PATH, HOME, LANG and the
// allowlisted keys, sorted. With a PHP version, PATH starts with the
// directory whose php is that version (phpBinDir).
func execEnv(home string, s execSpec) []string {
	path := "/usr/bin:/bin"
	if s.PHP != "" {
		path = home + "/" + phpBinDir(s.PHP) + ":" + path
	}
	env := []string{"PATH=" + path, "HOME=" + home, "LANG=C.UTF-8"}
	return append(env, slices.Sorted(slices.Values(s.Env))...)
}

// phpBinDir is the directory in the home, relative to it, that holds one
// link: php, to /usr/bin/php<v>. /usr/bin/php is the server's default
// version, so a bare "php" in a deploy script or a Composer script would
// run the wrong one for a site on another version.
func phpBinDir(v contract.PHPVersion) string {
	return ".zimam/php" + string(v)
}

// ensurePHPBinDir makes phpBinDir(v), 0700, with its php link. Whatever
// else is at the link's name is replaced. os.Root keeps all of it inside
// the home; the link's target is a constant and the validated version.
func ensurePHPBinDir(root *os.Root, v contract.PHPVersion) error {
	dir := phpBinDir(v)
	if err := root.MkdirAll(dir, 0o700); err != nil {
		return err
	}
	link, want := dir+"/php", "/usr/bin/php"+string(v)
	if got, err := root.Readlink(link); err == nil && got == want {
		return nil
	}
	if err := root.RemoveAll(link); err != nil {
		return err
	}
	return root.Symlink(want, link)
}

// readScript reads the whole deploy script before bash starts, so a script
// cut short on its way here fails the run instead of running in part.
func readScript(stdin io.Reader) ([]byte, error) {
	text, err := io.ReadAll(io.LimitReader(stdin, contract.MaxTextFileBytes+1))
	if err != nil {
		return nil, fmt.Errorf("reading the script: %w", err)
	}
	if len(text) > contract.MaxTextFileBytes {
		return nil, usageError{fmt.Errorf("the script is over %d bytes", contract.MaxTextFileBytes)}
	}
	return text, nil
}

// MaxExecSecretBytes bounds ExecRequest.Secret. A token of 4,096 characters
// as an "Authorization: Basic" header is about 5,500 bytes.
const MaxExecSecretBytes = 6 << 10

// checkSecret accepts printable ASCII and spaces, so a secret can't add a
// line to an HTTP header. Its errors never hold the secret.
func checkSecret(secret string) error {
	if secret == "" || len(secret) > MaxExecSecretBytes {
		return fmt.Errorf("the secret must have 1 to %d bytes", MaxExecSecretBytes)
	}
	if strings.ContainsFunc(secret, func(r rune) bool { return r < ' ' || r > '~' }) {
		return errors.New("the secret must be printable ASCII")
	}
	return nil
}

// readSecret reads the program's secret from the helper's stdin.
func readSecret(stdin io.Reader) (string, error) {
	b, err := io.ReadAll(io.LimitReader(stdin, MaxExecSecretBytes+1))
	if err != nil {
		return "", fmt.Errorf("reading the secret: %w", err)
	}
	if err := checkSecret(string(b)); err != nil {
		return "", usageError{err}
	}
	return string(b), nil
}

// envList turns the client's map into execSpec's sorted KEY=value list.
func envList(m map[string]string) []string {
	var env []string
	for _, k := range slices.Sorted(maps.Keys(m)) {
		env = append(env, k+"="+m[k])
	}
	return env
}

// execResult is the exec operation's result line.
type execResult struct {
	ExitCode int `json:"exit_code"`
}

// frameWriter writes frames to the helper's stdout, from more than one
// goroutine in capture mode.
type frameWriter struct {
	mu sync.Mutex
	w  io.Writer
}

func (f *frameWriter) frame(kind byte, payload []byte) error {
	f.mu.Lock()
	defer f.mu.Unlock()
	hdr := append([]byte{kind, ' '}, strconv.Itoa(len(payload))...)
	if _, err := f.w.Write(append(hdr, '\n')); err != nil {
		return err
	}
	_, err := f.w.Write(payload)
	return err
}

// lineLog applies the line and total caps to what goes to the job log.
type lineLog struct {
	out    *frameWriter
	logged int
	full   bool
}

func (l *lineLog) add(line []byte, cut bool) error {
	if l.full {
		return nil // dropped; the program keeps running
	}
	if l.logged+len(line)+1 > MaxExecLogBytes {
		l.full = true
		return l.out.frame('L', []byte(execTotalCapNotice))
	}
	l.logged += len(line) + 1
	if cut {
		line = append(line, execLineCutMarker...)
	}
	return l.out.frame('L', line)
}

// pumpLines reads r to the end and calls emit for each line, without its
// newline, cut at MaxExecLineBytes on a rune boundary; the rest of a cut
// line is dropped.
func pumpLines(r io.Reader, emit func(line []byte, cut bool)) error {
	br := bufio.NewReaderSize(r, 32<<10)
	line := make([]byte, 0, MaxExecLineBytes)
	cut := false
	for {
		chunk, err := br.ReadSlice('\n')
		end := err == nil
		if end {
			chunk = chunk[:len(chunk)-1]
		}
		if !cut {
			if room := MaxExecLineBytes - len(line); len(chunk) > room {
				line, cut = append(line, chunk[:room]...), true
				line = trimPartialRune(line)
			} else {
				line = append(line, chunk...)
			}
		}
		stop := errors.Is(err, io.EOF) || errors.Is(err, os.ErrDeadlineExceeded)
		if end || (stop && (len(line) > 0 || cut)) {
			emit(line, cut)
			line, cut = line[:0], false
		}
		switch {
		case err == nil, errors.Is(err, bufio.ErrBufferFull):
		case stop:
			return nil
		default:
			return err
		}
	}
}

// trimPartialRune drops an incomplete UTF-8 sequence at the end of b.
func trimPartialRune(b []byte) []byte {
	for i := len(b) - 1; i >= 0 && i >= len(b)-utf8.UTFMax; i-- {
		if utf8.RuneStart(b[i]) {
			if !utf8.FullRune(b[i:]) {
				return b[:i]
			}
			break
		}
	}
	return b
}

// runExec is the exec operation: it runs the program and streams frames to
// stdout until it ends. SIGTERM (the client's cancel) kills the program's
// process group.
func runExec(root *os.Root, arg string, stdin io.Reader, stdout io.Writer) (any, error) {
	s, err := decodeExecSpec(arg)
	if err != nil {
		return nil, err
	}
	ctx, stop := signal.NotifyContext(context.Background(), syscall.SIGTERM, syscall.SIGINT)
	defer stop()

	path, lead, err := ProgramArgv(s.Program, s.PHP)
	if err != nil {
		return nil, usageError{err}
	}
	dir := s.Dir
	if dir == "" {
		dir = "."
	}
	// os.Root refuses a directory that leaves the home, symlinks included;
	// the program starts in the directory that was opened, not a path.
	// O_DIRECTORY: a planted FIFO fails at once instead of blocking the open.
	d, err := root.OpenFile(dir, os.O_RDONLY|syscall.O_DIRECTORY, 0)
	if err != nil {
		return nil, fmt.Errorf("exec %s: %w", s.Program, err)
	}
	fi, err := d.Stat()
	if err == nil && !fi.IsDir() {
		err = fmt.Errorf("%s is not a directory", s.Dir)
	}
	if err == nil {
		err = syscall.Fchdir(int(d.Fd()))
	}
	d.Close()
	if err != nil {
		return nil, fmt.Errorf("exec %s: %w", s.Program, err)
	}

	cmd := &exec.Cmd{
		Path:        path,
		Args:        append(append([]string{path}, lead...), s.Args...),
		Env:         execEnv(root.Name(), s),
		SysProcAttr: &syscall.SysProcAttr{Setsid: true},
	}
	if s.PHP != "" {
		if err := ensurePHPBinDir(root, s.PHP); err != nil {
			return nil, fmt.Errorf("exec %s: making PHP %s the script's php: %w", s.Program, s.PHP, err)
		}
	}
	if s.Secret {
		secret, err := readSecret(stdin)
		if err != nil {
			return nil, fmt.Errorf("exec %s: %w", s.Program, err)
		}
		cmd.Env = append(cmd.Env, execPrograms[s.Program].secretEnv+"="+secret)
	}
	// The program's stdin is /dev/null (cmd.Stdin stays nil). A script goes
	// to bash through a pipe on descriptor 3 (scriptFD).
	var scriptR, scriptW *os.File
	if execPrograms[s.Program].stdin {
		text, err := readScript(stdin)
		if err != nil {
			return nil, fmt.Errorf("exec %s: %w", s.Program, err)
		}
		if scriptR, scriptW, err = os.Pipe(); err != nil {
			return nil, err
		}
		cmd.ExtraFiles = []*os.File{scriptR}
		// A pipe holds less than the largest script, so it is written
		// while bash reads. A bash that ended early breaks the pipe, and
		// the write then stops with an error nobody needs.
		go func() {
			defer scriptW.Close()
			if _, err := io.WriteString(scriptW, scriptPrologue); err == nil {
				scriptW.Write(text)
			}
		}()
		defer scriptR.Close()
	}
	// Go closes only the descriptors it opened itself at exec; one this
	// process inherited without close-on-exec would reach the program.
	if err := closeOnExecFrom(3); err != nil {
		return nil, fmt.Errorf("exec %s: %w", s.Program, err)
	}
	// The program gets plain pipes, so Wait returns when it exits, not when
	// every process holding them has.
	logR, logW, err := os.Pipe()
	if err != nil {
		return nil, err
	}
	defer logR.Close()
	cmd.Stdout, cmd.Stderr = logW, logW
	var capR, capW *os.File
	if s.CaptureMax > 0 {
		if capR, capW, err = os.Pipe(); err != nil {
			logW.Close()
			return nil, err
		}
		defer capR.Close()
		cmd.Stdout = capW
	}
	err = cmd.Start()
	logW.Close()
	if scriptR != nil {
		scriptR.Close() // bash has its own; a second Close by the defer is harmless
	}
	if capW != nil {
		capW.Close()
	}
	if err != nil {
		return nil, fmt.Errorf("exec %s: %w", s.Program, err)
	}
	pgid := cmd.Process.Pid // a session leader leads its own process group
	// The group is killed only while the program is unreaped (a zombie
	// still holds its pid), so the kill can't reach a reused pgid.
	var (
		reapMu sync.Mutex
		reaped bool
	)
	killGroup := func() {
		reapMu.Lock()
		defer reapMu.Unlock()
		if !reaped {
			syscall.Kill(-pgid, syscall.SIGKILL)
		}
	}

	var (
		failOnce sync.Once
		failErr  error
		failed   = make(chan struct{})
	)
	fail := func(err error) {
		failOnce.Do(func() { failErr = err; close(failed); killGroup() })
	}
	out := &frameWriter{w: stdout}
	var readers sync.WaitGroup
	readers.Go(func() {
		log := &lineLog{out: out}
		err := pumpLines(logR, func(line []byte, cut bool) {
			if err := log.add(line, cut); err != nil {
				fail(fmt.Errorf("exec %s: writing the output: %w", s.Program, err))
			}
		})
		if err != nil {
			fail(fmt.Errorf("exec %s: reading the output: %w", s.Program, err))
		}
	})
	if capR != nil {
		readers.Go(func() {
			if err := pumpCapture(capR, out, s.CaptureMax); err != nil {
				fail(fmt.Errorf("exec %s: %w", s.Program, err))
			}
		})
	}

	// Wait for the exit without reaping (WNOWAIT); cmd.Wait reaps after the
	// last kill of the group.
	exited := make(chan struct{})
	go func() {
		defer close(exited)
		var info unix.Siginfo
		for {
			err := unix.Waitid(unix.P_PID, pgid, &info, unix.WEXITED|unix.WNOWAIT, nil)
			if !errors.Is(err, unix.EINTR) {
				return
			}
		}
	}()
	select {
	case <-exited:
	case <-ctx.Done():
		killGroup()
		<-exited
	case <-failed:
		<-exited
	}
	// Whatever the program left behind in its group goes with it.
	killGroup()
	reapMu.Lock()
	reaped = true
	reapMu.Unlock()
	waitErr := cmd.Wait()
	deadline := time.Now().Add(execKillWait)
	logR.SetReadDeadline(deadline)
	if capR != nil {
		capR.SetReadDeadline(deadline)
	}
	readers.Wait()

	if ctx.Err() != nil {
		return nil, fmt.Errorf("exec %s: stopped", s.Program)
	}
	select {
	case <-failed:
		return nil, failErr
	default:
	}
	var exitErr *exec.ExitError
	if waitErr != nil && !errors.As(waitErr, &exitErr) {
		return nil, fmt.Errorf("exec %s: %w", s.Program, waitErr)
	}
	ws := cmd.ProcessState.Sys().(syscall.WaitStatus)
	code := ws.ExitStatus()
	if ws.Signaled() {
		code = 128 + int(ws.Signal())
	}
	return execResult{ExitCode: code}, nil
}

// closeOnExecFrom marks every descriptor from first up close-on-exec, so
// the program starts with 0-2 only. Linux before 5.11 lacks close_range's
// flag; there it walks /proc/self/fd.
func closeOnExecFrom(first int) error {
	if err := unix.CloseRange(uint(first), ^uint(0), unix.CLOSE_RANGE_CLOEXEC); err == nil {
		return nil
	}
	return closeOnExecViaProc(first)
}

// closeOnExecViaProc is closeOnExecFrom without close_range.
func closeOnExecViaProc(first int) error {
	entries, err := os.ReadDir("/proc/self/fd")
	if err != nil {
		return err
	}
	for _, e := range entries {
		fd, err := strconv.Atoi(e.Name())
		if err != nil || fd < first {
			continue
		}
		// EBADF: the descriptor ReadDir itself used, now closed.
		if _, err := unix.FcntlInt(uintptr(fd), unix.F_SETFD, unix.FD_CLOEXEC); err != nil && !errors.Is(err, unix.EBADF) {
			return err
		}
	}
	return nil
}

// pumpCapture copies the program's stdout to C frames, failing past max
// bytes: a cut archive or key would be wrong, not shorter.
func pumpCapture(r io.Reader, out *frameWriter, max int64) error {
	buf := make([]byte, 32<<10)
	var total int64
	for {
		n, err := r.Read(buf)
		if n > 0 {
			if total += int64(n); total > max {
				return fmt.Errorf("the captured output passed %d bytes", max)
			}
			if err := out.frame('C', buf[:n]); err != nil {
				return fmt.Errorf("writing the captured output: %w", err)
			}
		}
		if errors.Is(err, io.EOF) || errors.Is(err, os.ErrDeadlineExceeded) {
			return nil
		}
		if err != nil {
			return fmt.Errorf("reading the captured output: %w", err)
		}
	}
}

// ExecRequest is one program for Client.Exec to run as the account.
type ExecRequest struct {
	Program string // one of the fixed set: see ProgramArgv
	// PHP is the version php, artisan and composer run with. For them and
	// for deploy-script, which may take one too, a bare "php" is then that
	// version: its directory comes first in PATH.
	PHP contract.PHPVersion
	// Args, built by the agent from validated values, and Env, the
	// program's allowlisted keys only, travel in the helper's argv, which
	// any local user can read in /proc/<pid>/cmdline: never put a secret in
	// them. Secrets go on Stdin or in Secret.
	Args  []string
	Dir   string // relative to the home; "" is the home
	Env   map[string]string
	Stdin io.Reader // deploy-script only: the script, which bash doesn't read as its stdin; nil is empty
	// Secret, for git only, reaches the helper on its stdin and git in the
	// environment variable GitSecretEnv, which root and the account's own
	// processes can read while git runs. Printable ASCII, at most
	// MaxExecSecretBytes; "" is none.
	Secret string
	// Capture, with CaptureMax > 0, receives the program's raw stdout instead
	// of the job log (spike amendment A8). More than CaptureMax bytes fails
	// the run.
	Capture    io.Writer
	CaptureMax int64
	Log        func(line string) // each output line; nil drops them
}

// Exec runs r's program as a, through the helper's exec operation, and
// returns its exit code. A non-zero exit is not an error here; the caller
// decides. Cancelling ctx kills the program's whole process group.
func (c *Client) Exec(ctx context.Context, a Account, r ExecRequest) (int, error) {
	if a.UID == 0 || a.GID == 0 || slices.Contains(a.Groups, 0) {
		return 0, fmt.Errorf("as-user exec as %s: refusing an account with root's uid, gid or group", a.Name)
	}
	s := execSpec{Program: r.Program, PHP: r.PHP, Args: r.Args, Dir: r.Dir, Env: envList(r.Env), CaptureMax: r.CaptureMax, Secret: r.Secret != ""}
	if err := s.validate(); err != nil {
		return 0, err
	}
	if r.Stdin != nil && !execPrograms[r.Program].stdin {
		return 0, fmt.Errorf("exec %s: takes no stdin", r.Program)
	}
	if s.Secret {
		if err := checkSecret(r.Secret); err != nil {
			return 0, fmt.Errorf("exec %s: %w", r.Program, err)
		}
	}
	if (r.Capture == nil) != (r.CaptureMax == 0) {
		return 0, fmt.Errorf("exec %s: capture needs both a writer and a limit", r.Program)
	}
	arg, err := json.Marshal(s)
	if err != nil {
		return 0, err
	}
	if err := c.refuseStuck(a); err != nil {
		return 0, err
	}
	runCtx, cancel := context.WithCancel(ctx)
	defer cancel()
	cmd := c.command(runCtx, a, "exec", string(arg))
	// The helper turns SIGTERM into a kill of the program's group; SIGKILL
	// after WaitDelay is the backstop.
	cmd.Cancel = func() error { return cmd.Process.Signal(syscall.SIGTERM) }
	cmd.WaitDelay = 2 * execKillWait
	if c.prepare != nil {
		c.prepare(cmd)
	}
	cmd.Stdin = r.Stdin
	if s.Secret {
		cmd.Stdin = strings.NewReader(r.Secret)
	}
	stderr := &capped{max: maxStderr}
	cmd.Stderr = stderr
	stdout, err := cmd.StdoutPipe()
	if err != nil {
		return 0, err
	}
	wait, err := sysexec.Start(runCtx, cmd)
	if err != nil {
		return 0, fmt.Errorf("as-user exec as %s: %w", a.Name, err)
	}
	logf := r.Log
	if logf == nil {
		logf = func(string) {}
	}
	res, readErr := readExecFrames(stdout, logf, r.Capture, r.CaptureMax)
	if readErr != nil {
		cancel()
		io.Copy(io.Discard, stdout) // until the helper exits
	}
	err = wait()
	if runCtx.Err() != nil {
		c.unstuck.Delete(a.UID)
	}
	if ctx.Err() != nil {
		return 0, fmt.Errorf("as-user exec %s as %s: %w", r.Program, a.Name, ctx.Err())
	}
	// A helper that failed by itself explains why on stderr.
	var exitErr *exec.ExitError
	if errors.As(err, &exitErr) && (readErr == nil || errors.Is(readErr, errNoResult)) {
		return 0, &opError{op: "exec " + r.Program, account: a.Name, code: exitErr.ExitCode(), stderr: stderr.buf.Bytes()}
	}
	if readErr != nil {
		if msg := bytes.TrimSpace(stderr.buf.Bytes()); len(msg) > 0 {
			return 0, fmt.Errorf("as-user exec %s as %s: %w (%s)", r.Program, a.Name, readErr, lastBytes(msg, 500))
		}
		return 0, fmt.Errorf("as-user exec %s as %s: %w", r.Program, a.Name, readErr)
	}
	if err != nil {
		return 0, fmt.Errorf("as-user exec %s as %s: %w", r.Program, a.Name, err)
	}
	return res.ExitCode, nil
}

var errNoResult = errors.New("the helper ended without a result")

func lastBytes(b []byte, n int) []byte {
	if len(b) > n {
		return b[len(b)-n:]
	}
	return b
}

// readExecFrames reads the helper's frames until its result line. It
// trusts nothing: a frame over maxExecFrame, an unknown frame, capture
// past captureMax, or anything after the result is an error.
func readExecFrames(r io.Reader, log func(string), capture io.Writer, captureMax int64) (execResult, error) {
	br := bufio.NewReaderSize(r, 4<<10)
	buf := make([]byte, maxExecFrame)
	var logged, captured int64
	for {
		hdr, err := br.ReadSlice('\n')
		if err != nil {
			if errors.Is(err, io.EOF) {
				return execResult{}, errNoResult
			}
			return execResult{}, fmt.Errorf("reading the helper's output: %w", err)
		}
		if hdr[0] == '{' {
			var res execResult
			if err := contract.DecodeStrict(hdr, &res); err != nil {
				return execResult{}, fmt.Errorf("the helper's result: %w", err)
			}
			if res.ExitCode < 0 {
				return execResult{}, fmt.Errorf("the helper's result: exit code %d", res.ExitCode)
			}
			if _, err := br.ReadByte(); !errors.Is(err, io.EOF) {
				return execResult{}, errors.New("the helper wrote more after its result")
			}
			return res, nil
		}
		kind, n, err := parseFrameHeader(hdr)
		if err != nil {
			return execResult{}, err
		}
		switch kind {
		case 'L':
			if _, err := io.ReadFull(br, buf[:n]); err != nil {
				return execResult{}, fmt.Errorf("reading the helper's output: %w", err)
			}
			// The helper caps the log; this only bounds a helper that doesn't.
			if logged += int64(n) + 1; logged <= MaxExecLogBytes+maxExecFrame {
				log(strings.ToValidUTF8(string(buf[:n]), "�"))
			}
		case 'C':
			if capture == nil {
				return execResult{}, errors.New("the helper sent captured output that wasn't asked for")
			}
			if captured += int64(n); captured > captureMax {
				return execResult{}, fmt.Errorf("the captured output passed %d bytes", captureMax)
			}
			if _, err := io.CopyN(capture, br, int64(n)); err != nil {
				return execResult{}, fmt.Errorf("the captured output: %w", err)
			}
		}
	}
}

// parseFrameHeader reads "L <n>\n" or "C <n>\n", n at most maxExecFrame.
func parseFrameHeader(hdr []byte) (byte, int, error) {
	bad := fmt.Errorf("the helper wrote a bad frame header %q", lastBytes(hdr, 40))
	if len(hdr) < 4 || (hdr[0] != 'L' && hdr[0] != 'C') || hdr[1] != ' ' || len(hdr) > 3+len(strconv.Itoa(maxExecFrame)) {
		return 0, 0, bad
	}
	digits := hdr[2 : len(hdr)-1]
	for _, c := range digits {
		if c < '0' || c > '9' {
			return 0, 0, bad
		}
	}
	n, err := strconv.Atoi(string(digits))
	if err != nil || n > maxExecFrame {
		return 0, 0, bad
	}
	return hdr[0], n, nil
}
