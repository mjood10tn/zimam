// Package changes keeps risky server changes only when the owner confirms
// them in time (R06-D1): a change records the previous state, starts a
// transient timer that reverts it, and only change.confirm or a revert that
// worked ends it.
package changes

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io/fs"
	"os"
	"path/filepath"
	"slices"
	"strconv"
	"strings"
	"time"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/jobs"
	"github.com/mjood10tn/zimam/agent/internal/paths"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
	"github.com/mjood10tn/zimam/agent/internal/systemd"
)

// Kind names what a change touched, and so which hooks undo or finish it.
type Kind string

const (
	Firewall   Kind = "firewall"
	SSH        Kind = "ssh"
	Cloudflare Kind = "cloudflare"
)

// Hooks are a kind's code paths. Revert restores the previous state the
// change recorded. Confirm, optional, finishes a kept change: an SSH port
// change removes the old port's firewall rule only then (R06-D4).
type Hooks struct {
	Revert  func(ctx context.Context, d sysexec.Deps, previous []byte) error
	Confirm func(ctx context.Context, d sysexec.Deps, previous []byte) error
}

var kinds = map[Kind]Hooks{}

// Register adds a kind's hooks, from the init function of the package that
// makes such changes.
func Register(k Kind, h Hooks) { kinds[k] = h }

// overdueGrace is how long past its deadline a record waits for its own
// timer before maintenance reverts it: the timer fires within a second
// (AccuracySec=1s), so a record still there later lost its timer to a reboot,
// or its revert failed.
const overdueGrace = 30 * time.Second

// retryAfter is how long a failed revert waits for the next try: the owner
// may be locked out until one works.
const retryAfter = 60 * time.Second

// confirmMargin is what Confirm leaves of the command's time, to answer
// that the change is kept although its hook hung. Giving up on a killed
// program alone can take 8 s (sysexec).
const confirmMargin = 10 * time.Second

const systemdRun = "/usr/bin/systemd-run"

var newID = func(now time.Time) contract.ChangeID { return contract.ChangeID(jobs.NewULID(now)) }

// record is /var/lib/zimam/changes/<id>.json.
type record struct {
	ID       contract.ChangeID `json:"id"`
	Kind     Kind              `json:"kind"`
	Previous []byte            `json:"previous"`
	Deadline time.Time         `json:"deadline"`
}

func timerUnit(id contract.ChangeID) string { return "zimam-revert-" + string(id) }

// Begin records a change about to be applied and starts its revert timer.
// The caller applies the change after Begin returns, and calls Revert at
// once if applying fails. Only one change may be pending.
func Begin(ctx context.Context, d sysexec.Deps, k Kind, previous []byte, window time.Duration) (contract.ChangeID, time.Time, error) {
	if _, ok := kinds[k]; !ok {
		return "", time.Time{}, fmt.Errorf("changes: no hooks for kind %q", k)
	}
	unlock, err := sysexec.Lock(ctx, d.Paths.ChangesLock())
	if err != nil {
		return "", time.Time{}, err
	}
	defer unlock()
	ids, err := pending(d.Paths)
	if err != nil {
		return "", time.Time{}, err
	}
	if len(ids) > 0 {
		return "", time.Time{}, &contract.AgentError{Code: contract.ErrBusy, Message: "Another change is waiting for confirmation. Keep it or let it revert first."}
	}
	r := record{ID: newID(d.Now()), Kind: k, Previous: previous, Deadline: d.Now().Add(window).UTC()}
	if err := write(d.Paths.ChangeRecord(r.ID), r); err != nil {
		return "", time.Time{}, err
	}
	if err := startTimer(ctx, d, r.ID, window); err != nil {
		_ = os.Remove(d.Paths.ChangeRecord(r.ID))
		return "", time.Time{}, err
	}
	return r.ID, r.Deadline, nil
}

// startTimer starts a change's revert timer: its first run after first, then
// one retryAfter each run that ended, until the timer is stopped. --collect
// drops the unit of a failed run with the timer, or it would stay listed as
// failed after another path reverted the change.
func startTimer(ctx context.Context, d sysexec.Deps, id contract.ChangeID, first time.Duration) error {
	_, err := d.Run.Run(ctx, sysexec.Cmd{Path: systemdRun, Args: []string{
		"--unit=" + timerUnit(id), "--on-active=" + seconds(first), "--on-unit-inactive=" + seconds(retryAfter),
		"--timer-property=AccuracySec=1s", "--collect", "--quiet", "--",
		d.Paths.AgentBinary(), "change", "revert", string(id),
	}})
	if err != nil {
		return fmt.Errorf("starting the revert timer: %w", err)
	}
	return nil
}

func seconds(d time.Duration) string { return strconv.Itoa(int(d.Seconds())) + "s" }

// Confirm keeps a change: it drops the record, stops the revert timer and
// runs the kind's confirm hook. Past the deadline the revert is already due,
// so a late confirm is not_found, like one after the revert. Conflict means
// one thing here: the change is kept, but its hook failed.
func Confirm(ctx context.Context, d sysexec.Deps, id contract.ChangeID) error {
	unlock, err := sysexec.Lock(ctx, d.Paths.ChangesLock())
	if err != nil {
		return err
	}
	defer unlock()
	r, err := read(d.Paths, id)
	if errors.Is(err, fs.ErrNotExist) || err == nil && d.Now().After(r.Deadline) {
		return &contract.AgentError{Code: contract.ErrNotFound, Message: "This change was already reverted or kept."}
	}
	if err != nil {
		return err
	}
	// Without its record the change is kept: a revert finds nothing to do.
	if err := os.Remove(d.Paths.ChangeRecord(id)); err != nil {
		return err
	}
	ctx, cancel := sysexec.EndEarly(ctx, confirmMargin)
	defer cancel()
	stopTimer(ctx, d, id)
	h := kinds[r.Kind]
	if h.Confirm == nil {
		return nil
	}
	if err := h.Confirm(ctx, d, r.Previous); err != nil {
		// Only SSH has this hook, so the text can say what is left.
		return &contract.AgentError{Code: contract.ErrConflict, Message: fmt.Sprintf(
			"The change is kept, but the firewall rules of the ports SSH left could not be removed. Save the SSH settings again and keep them to try once more. The error: %v", err)}
	}
	return nil
}

// stopTimer ends a change whose record is gone. A timer that can't be
// stopped fires again, finds no record and stops itself.
func stopTimer(ctx context.Context, d sysexec.Deps, id contract.ChangeID) {
	_ = systemd.Systemctl(ctx, d, "stop", timerUnit(id)+".timer")
}

// WhileSettled runs f, unless a change of kind k ("" for any) still waits: what's in
// force then may be taken back, so the answer is busy. The lock makes f
// wait for a revert under way, and a new change wait for f.
func WhileSettled(ctx context.Context, d sysexec.Deps, k Kind, f func() error) error {
	unlock, err := sysexec.Lock(ctx, d.Paths.ChangesLock())
	if err != nil {
		return err
	}
	defer unlock()
	ids, err := pending(d.Paths)
	if err != nil {
		return err
	}
	for _, id := range ids {
		r, err := read(d.Paths, id)
		if err != nil {
			return err
		}
		if k == "" || r.Kind == k {
			return &contract.AgentError{Code: contract.ErrBusy, Message: "A change is waiting for confirmation, so these settings may still change back."}
		}
	}
	return f()
}

// Revert restores a change's previous state. A change already confirmed or
// reverted is nothing to do. A failed revert keeps the record and the timer,
// so it is tried again: the owner may be locked out until it works.
func Revert(ctx context.Context, d sysexec.Deps, id contract.ChangeID) error {
	unlock, err := sysexec.Lock(ctx, d.Paths.ChangesLock())
	if err != nil {
		return err
	}
	defer unlock()
	return revertLocked(ctx, d, id)
}

func revertLocked(ctx context.Context, d sysexec.Deps, id contract.ChangeID) error {
	r, err := read(d.Paths, id)
	if errors.Is(err, fs.ErrNotExist) {
		stopTimer(ctx, d, id)
		return nil
	}
	if err != nil {
		return err
	}
	h, ok := kinds[r.Kind]
	if !ok {
		return fmt.Errorf("changes: no hooks for kind %q", r.Kind)
	}
	if err := h.Revert(ctx, d, r.Previous); err != nil {
		return fmt.Errorf("reverting change %s (%s): %w", id, r.Kind, err)
	}
	if err := os.Remove(d.Paths.ChangeRecord(id)); err != nil {
		return err
	}
	stopTimer(ctx, d, id)
	return nil
}

// RevertOverdue reverts every change whose timer should have fired by now,
// for maintenance and agent start: a reboot drops transient timers. A change
// it can't revert gets a new timer.
func RevertOverdue(ctx context.Context, d sysexec.Deps) ([]contract.ChangeID, error) {
	unlock, err := sysexec.Lock(ctx, d.Paths.ChangesLock())
	if err != nil {
		return nil, err
	}
	defer unlock()
	ids, err := pending(d.Paths)
	if err != nil {
		return nil, err
	}
	var reverted []contract.ChangeID
	var errs []error
	for _, id := range ids {
		r, err := read(d.Paths, id)
		if err != nil {
			errs = append(errs, err)
			continue
		}
		if d.Now().Before(r.Deadline.Add(overdueGrace)) {
			continue
		}
		if err := revertLocked(ctx, d, id); err != nil {
			errs = append(errs, err, ensureTimer(ctx, d, id))
			continue
		}
		reverted = append(reverted, id)
	}
	return reverted, errors.Join(errs...)
}

// ensureTimer starts a change's revert timer again unless it is there.
func ensureTimer(ctx context.Context, d sysexec.Deps, id contract.ChangeID) error {
	// A revert that used up the caller's time still gets its timer.
	ctx, cancel := context.WithTimeout(context.WithoutCancel(ctx), 10*time.Second)
	defer cancel()
	if systemd.Systemctl(ctx, d, "is-active", "--quiet", timerUnit(id)+".timer") == nil {
		return nil
	}
	// The failed unit of a timer that an older agent started keeps the name.
	_ = systemd.Systemctl(ctx, d, "reset-failed", timerUnit(id)+".service")
	return startTimer(ctx, d, id, retryAfter)
}

// pending lists the recorded changes, ignoring files that aren't records.
func pending(p paths.Paths) ([]contract.ChangeID, error) {
	entries, err := os.ReadDir(p.ChangesDir())
	if errors.Is(err, fs.ErrNotExist) {
		return nil, nil
	}
	if err != nil {
		return nil, err
	}
	var ids []contract.ChangeID
	for _, e := range entries {
		id := contract.ChangeID(strings.TrimSuffix(e.Name(), ".json"))
		if e.Type().IsRegular() && strings.HasSuffix(e.Name(), ".json") && id.Validate() == nil {
			ids = append(ids, id)
		}
	}
	slices.Sort(ids)
	return ids, nil
}

func read(p paths.Paths, id contract.ChangeID) (record, error) {
	var r record
	b, err := os.ReadFile(p.ChangeRecord(id))
	if err != nil {
		return r, err
	}
	if err := json.Unmarshal(b, &r); err != nil {
		return r, fmt.Errorf("change record %s: %w", id, err)
	}
	return r, nil
}

// write saves a record as root 0600, atomically.
func write(path string, r record) error {
	if err := os.MkdirAll(filepath.Dir(path), 0o700); err != nil {
		return err
	}
	b, err := json.Marshal(r)
	if err != nil {
		return err
	}
	tmp := path + ".tmp"
	if err := os.WriteFile(tmp, b, 0o600); err != nil {
		return err
	}
	return os.Rename(tmp, path)
}
