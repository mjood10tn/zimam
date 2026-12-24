package sysexec

import (
	"context"
	"io"
	"os"
	"os/exec"
	"sync"
	"time"
)

// Times for a program whose context has ended. Variables, and so is the wait
// for its process, so tests can replace them.
var (
	// pipeWait is a command's WaitDelay unless it has its own: how long its
	// pipes may stay open after its process ended or was killed, since a
	// killed program's children may still hold them.
	pipeWait = 5 * time.Second
	// reapWait is how much longer the killed process itself may stay.
	reapWait = 3 * time.Second
	waitCmd  = (*exec.Cmd).Wait
)

// Start starts cmd, which exec.CommandContext made with ctx, and returns its
// wait. That is cmd.Wait, except that it ends for certain once ctx has: a
// process inside a system call that nothing can interrupt outlives even
// SIGKILL, as one does that reads a user's own (FUSE) file system whose
// server doesn't answer. The wait then leaves the process behind, to be
// reaped whenever it does end, and returns ctx's error. Nothing is written to
// cmd.Stdout and cmd.Stderr after the wait has returned; cmd itself must not
// be used any more once ctx has ended.
func Start(ctx context.Context, cmd *exec.Cmd) (wait func() error, err error) {
	if cmd.WaitDelay == 0 {
		cmd.WaitDelay = pipeWait
	}
	var outs []*output
	guard := func(w io.Writer) io.Writer {
		if _, ok := w.(*os.File); w == nil || ok {
			return w // the process has the file itself
		}
		outs = append(outs, &output{w: w})
		return outs[len(outs)-1]
	}
	cmd.Stdout, cmd.Stderr = guard(cmd.Stdout), guard(cmd.Stderr)
	if err := cmd.Start(); err != nil {
		return nil, err
	}
	reap, giveUp := waitCmd, cmd.WaitDelay+reapWait
	return func() error {
		ended := make(chan error, 1)
		go func() { ended <- reap(cmd) }()
		select {
		case err := <-ended:
			return err
		case <-ctx.Done():
		}
		select {
		case err := <-ended:
			return err
		case <-time.After(giveUp):
		}
		for _, o := range outs {
			o.close()
		}
		return ctx.Err()
	}, nil
}

// Wait is Start and its wait in one.
func Wait(ctx context.Context, cmd *exec.Cmd) error {
	wait, err := Start(ctx, cmd)
	if err != nil {
		return err
	}
	return wait()
}

// output passes a command's output on until it is closed.
type output struct {
	mu     sync.Mutex
	w      io.Writer
	closed bool
}

func (o *output) Write(p []byte) (int, error) {
	o.mu.Lock()
	defer o.mu.Unlock()
	if o.closed {
		return 0, os.ErrClosed
	}
	return o.w.Write(p)
}

// close returns once no write is going on.
func (o *output) close() {
	o.mu.Lock()
	defer o.mu.Unlock()
	o.closed = true
}
