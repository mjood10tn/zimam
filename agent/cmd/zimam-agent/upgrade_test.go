package main

import (
	"strings"
	"testing"
)

func TestUpgradeUsage(t *testing.T) {
	for _, args := range [][]string{{"upgrade"}, {"upgrade", "0.7.1", "extra"}, {"upgrade", "../0.1.0"}, {"upgrade", "v0.7.1"}} {
		code, _, stderr := runCapture(args)
		if code != exitUsage || stderr == "" {
			t.Errorf("%q: exit %d, %q", args, code, stderr)
		}
	}
	if code, _, stderr := runCapture([]string{"upgrade", "0.7.1"}); code == 0 || !strings.Contains(stderr, "zimam.upgrade") {
		t.Errorf("as a test user: exit %d, %q", code, stderr)
	}
}

func TestRollbackUsage(t *testing.T) {
	if code, _, stderr := runCapture([]string{"rollback", "0.7.0"}); code != exitUsage || !strings.Contains(stderr, "usage") {
		t.Errorf("rollback 0.7.0: exit %d, %q", code, stderr)
	}
	if code, _, stderr := runCapture([]string{"rollback"}); code == 0 || !strings.Contains(stderr, "zimam.rollback") {
		t.Errorf("as a test user: exit %d, %q", code, stderr)
	}
}
