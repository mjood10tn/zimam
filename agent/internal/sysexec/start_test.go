package sysexec

import (
	"context"
	"errors"
	"sync/atomic"
	"testing"
	"time"
)

// slowWriter is a writer that takes a while, as a pipe does whose reader is
// slow.
type slowWriter struct{ busy atomic.Bool }

func (w *slowWriter) Write(p []byte) (int, error) {
	w.busy.Store(true)
	defer w.busy.Store(false)
	time.Sleep(400 * time.Millisecond)
	return len(p), nil
}

// The caller may close or reuse its writer once Run has returned.
func TestALeftBehindProcessHasNoWriter(t *testing.T) {
	defer HangWaits()()
	ctx, cancel := context.WithTimeout(context.Background(), 100*time.Millisecond)
	defer cancel()
	var w slowWriter
	ended := make(chan error, 1)
	go func() {
		_, err := ExecRunner{}.Run(ctx, Cmd{Path: "/usr/bin/sh", Args: []string{"-c", "echo x; exec sleep 10"}, Stdout: &w})
		ended <- err
	}()
	select {
	case err := <-ended:
		if !errors.Is(err, context.DeadlineExceeded) || w.busy.Load() {
			t.Errorf("err = %v, still writing: %t", err, w.busy.Load())
		}
	case <-time.After(2 * time.Second):
		t.Error("still waiting for a process that never ends")
	}
}
