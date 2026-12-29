package backup

import (
	"context"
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
	"github.com/mjood10tn/zimam/agent/internal/bootstrap"
	"github.com/mjood10tn/zimam/agent/internal/paths"
	"github.com/mjood10tn/zimam/agent/internal/systemd"
)

// swap puts in live (D9 steps 6 to 8): the swap, the reconcile, and the
// panel answering. The reconcile runs while the panel is down and its
// queue and scheduler are stopped, so nothing else writes the database
// meanwhile (a minute's backup run sync would race it); the agent serves
// the reads it makes. It gets the backup (empty for an undo) and the kept
// file's name for the panel's restore banner (D7), which can't read the
// root-only record.
func (r *panelRestore) swap(ctx context.Context, in, kept string, backup contract.BackupID) error {
	reconcile := func() error {
		r.d.Logf("Taking the panel's sites, databases and services from the server")
		args := []string{"zimam:after-restore", string(r.job)}
		if backup != "" {
			args = append(args, "--backup="+string(backup))
		}
		args = append(args, "--kept="+kept)
		if res, err := r.artisan(ctx, args...); err != nil {
			return fmt.Errorf("zimam:after-restore failed: %s", outcomeText(strings.TrimSpace(string(res.Stdout)), err))
		}
		return nil
	}
	if err := r.swapIn(ctx, in, "", false, reconcile); err != nil {
		return err
	}
	r.d.Logf("Waiting for the panel to answer")
	if err := panelHealthy(ctx, r.d); err != nil {
		return fmt.Errorf("the panel doesn't answer: %w", err)
	}
	return nil
}

// checkpointCode checkpoints each SQLite database named after --, so its
// -wal holds nothing the file lacks, waiting up to 10 s for a writer. It
// runs as zimam; a missing file is skipped, never created.
const checkpointCode = `foreach (array_slice($argv, 1) as $f) { if ($f === '--' || !is_file($f)) continue; ` +
	`$db = new PDO('sqlite:' . $f); $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); ` +
	`$db->exec('PRAGMA busy_timeout = 10000'); ` +
	`if ($db->query('PRAGMA wal_checkpoint(TRUNCATE)')->fetch(PDO::FETCH_NUM)[0] != 0) exit(1); $db = null; }`

// swapIn puts the file in, of the restore folder, live in the order of D9
// step 6: the panel's units stop, it goes down, its PHP workers drain, both
// databases are checkpointed and their -wal and -shm removed, the live database moves to
// out (or is dropped when out is empty) and in takes its place, then the
// panel comes up, its units start and its PHP pool reloads. An empty in
// moves nothing. A non-nil reconcile runs between the move and the panel
// coming up, and its failure stops the swap. Strict, it stops at the first
// failure; lenient (putting back), only a failed move stops it, and the
// other failures are returned together at the end.
func (r *panelRestore) swapIn(ctx context.Context, in, out string, lenient bool, reconcile func() error) error {
	var errs []error
	step := func(what string, err error) error {
		if err == nil {
			return nil
		}
		err = fmt.Errorf("%s: %w", what, err)
		if !lenient {
			return err
		}
		r.d.Logf("%v", err)
		errs = append(errs, err)
		return nil
	}
	systemctl := func(args ...string) error { return systemd.Systemctl(ctx, r.d, args...) }
	artisan := func(args ...string) error {
		_, err := r.artisan(ctx, args...)
		return err
	}
	r.d.Logf("Stopping the panel")
	if err := step("stopping the panel's queue and scheduler", systemctl("stop", "zimam-panel-scheduler.timer", "zimam-panel-scheduler.service", "zimam-panel-queue.service")); err != nil {
		return err
	}
	// A tab that reloads onto the 503 page tries again every 5 s: nothing else on that page would.
	if err := step("taking the panel down", artisan("down", "--refresh=5")); err != nil {
		return err
	}
	if in != "" {
		if err := step("letting the panel's PHP requests finish", r.drainPHP(ctx)); err != nil {
			return err
		}
		live := r.d.Paths.PanelDatabase()
		// Artisan runs PHP as zimam; -r runs checkpointCode instead of a script.
		_, err := bootstrap.Artisan(ctx, r.d, "-r", checkpointCode, "--", live, r.abs(in))
		if err := step("checkpointing the databases", err); err != nil {
			return err
		}
		for _, f := range []string{panelDatabase, inRestore(in)} {
			for _, sfx := range []string{"-wal", "-shm"} {
				if err := r.h.RemoveTree(ctx, r.a, f+sfx); err != nil && !errors.Is(err, fs.ErrNotExist) {
					if err := step("removing "+f+sfx, err); err != nil {
						return err
					}
				}
			}
		}
		if out != "" {
			if err := r.h.Rename(ctx, r.a, panelDatabase, inRestore(out)); err != nil {
				return fmt.Errorf("moving the live database to %s: %w", out, err)
			}
		}
		if err := r.h.Rename(ctx, r.a, inRestore(in), panelDatabase); err != nil {
			return fmt.Errorf("putting %s live: %w", in, err)
		}
		r.d.Logf("Put %s live", in)
	}
	if reconcile != nil {
		if err := reconcile(); err != nil {
			return err
		}
	}
	if err := step("bringing the panel up", artisan("up")); err != nil {
		return err
	}
	if err := step("starting the panel's queue and scheduler", systemctl("start", "zimam-panel-scheduler.timer", "zimam-panel-queue.service")); err != nil {
		return err
	}
	if err := step("reloading the panel's PHP", systemctl("reload", "php"+string(r.d.Config.PanelPHP)+"-fpm")); err != nil {
		return err
	}
	return errors.Join(errs...)
}

var (
	// panelWorkers lists the panel's PHP-FPM workers; drainTimeout and
	// drainPoll bound and pace drainPHP's wait. Tests replace them.
	panelWorkers = procPanelWorkers
	drainTimeout = 20 * time.Second
	drainPoll    = 100 * time.Millisecond
)

// drainPHP reloads the panel's PHP-FPM and waits until every panel worker
// from before the reload is gone. A request in flight holds its SQLite
// connection across the checkpoint and the move, and on closing would
// checkpoint into the old file and remove the new database's -wal by name.
// The reload lets a request finish for process_control_timeout (10 s), then
// stops it, so the wait is bounded. It reloads the PHP version's other pools
// too, as bringing the panel up does.
func (r *panelRestore) drainPHP(ctx context.Context) error {
	before, err := panelWorkers(r.d.Paths, r.a.UID)
	if err != nil {
		return err
	}
	if err := systemd.Systemctl(ctx, r.d, "reload", "php"+string(r.d.Config.PanelPHP)+"-fpm"); err != nil {
		return err
	}
	deadline := time.Now().Add(drainTimeout)
	for {
		now, err := panelWorkers(r.d.Paths, r.a.UID)
		if err != nil {
			return err
		}
		if !slices.ContainsFunc(before, func(pid int) bool { return slices.Contains(now, pid) }) {
			return nil
		}
		if time.Now().After(deadline) {
			return fmt.Errorf("the panel's PHP workers from before the reload still run after %s", drainTimeout)
		}
		select {
		case <-ctx.Done():
			return ctx.Err()
		case <-time.After(drainPoll):
		}
	}
}

// procPanelWorkers is the pids of the panel pool's PHP-FPM workers in /proc:
// processes titled "php-fpm: pool zimam-panel" whose real user is uid. The
// user matters: a site user can give its own process that title. A process
// that ends while it is read is skipped.
func procPanelWorkers(p paths.Paths, uid uint32) ([]int, error) {
	entries, err := os.ReadDir(p.ProcPID(""))
	if err != nil {
		return nil, err
	}
	var pids []int
	for _, e := range entries {
		pid, err := strconv.Atoi(e.Name())
		if err != nil {
			continue
		}
		dir := p.ProcPID(e.Name())
		title, err := os.ReadFile(filepath.Join(dir, "cmdline"))
		if err != nil || strings.TrimRight(string(title), " \x00") != "php-fpm: pool zimam-panel" {
			continue
		}
		if status, err := os.ReadFile(filepath.Join(dir, "status")); err == nil && realUID(string(status)) == strconv.FormatUint(uint64(uid), 10) {
			pids = append(pids, pid)
		}
	}
	return pids, nil
}

// realUID is the real user id in a /proc status file, or "".
func realUID(status string) string {
	for line := range strings.Lines(status) {
		if rest, ok := strings.CutPrefix(line, "Uid:"); ok {
			if f := strings.Fields(rest); len(f) > 0 {
				return f[0]
			}
		}
	}
	return ""
}

// putBack puts the database from before the pending swap rec back (D9 step
// 9). Where things are says how far the swap got:
//   - a live database and the source still in the restore folder: nothing
//     moved, and the kept file is only removed;
//   - the kept file there: it goes live, and a live database moves aside as
//     a new before-<UTC time>.sqlite, never deleted;
//   - neither a live database nor the kept file: the source goes live.
//
// Then the panel is restarted and the record says failed, keeping the kept
// file from before the run (for an undo, the one moved aside) and naming
// the one moved aside. Unless a database is live afterwards the record
// stays pending, for RecoverPanelRestore. It returns the job's error, which
// starts with cause; settled says the files are right.
func (r *panelRestore) putBack(ctx context.Context, rec PanelRestoreRecord, cause error) error {
	r.d.Logf("%v; putting the panel's database from before back", cause)
	exists := func(name string) (bool, error) {
		_, err := r.h.Stat(ctx, r.a, name)
		if errors.Is(err, fs.ErrNotExist) {
			return false, nil
		}
		return err == nil, err
	}
	live, err1 := exists(panelDatabase)
	source, err2 := exists(inRestore(rec.Source))
	kept, err3 := exists(inRestore(rec.Kept))
	if err := errors.Join(err1, err2, err3); err != nil {
		return putBackFailed(cause, err)
	}
	in, aside, drop := "", "", false
	switch {
	case live && source:
		drop = true
	case kept:
		in = rec.Kept
		if live {
			var err error
			taken := append([]string{rec.Kept, rec.Source, rec.Previous}, rec.Aside...)
			if aside, err = r.newKeptName(ctx, taken...); err != nil {
				return putBackFailed(cause, err)
			}
		}
	case source && !live:
		in = rec.Source
	}
	// Live, with neither the kept file nor the source left: nothing can be
	// put back (a put-back that already moved them, or files removed by hand).
	nothingLeft := live && !source && !kept
	err := r.swapIn(ctx, in, aside, true, nil)
	stillThere, _ := exists(inRestore(in))
	nowLive, serr := exists(panelDatabase)
	switch {
	case serr != nil:
		return putBackFailed(cause, serr)
	case in != "" && stillThere:
		return putBackFailed(cause, errors.Join(err, fmt.Errorf("%s didn't go live", in)))
	case !nowLive:
		return putBackFailed(cause, errors.Join(err, errors.New("the panel has no database")))
	}
	if drop {
		r.remove(ctx, rec.Kept)
	}
	r.removeCopy(ctx, rec.Backup)
	failed := PanelRestoreRecord{Backup: rec.Backup, At: rec.At, Outcome: outcomeFailed, Aside: rec.Aside}
	if ok, _ := exists(inRestore(rec.Previous)); ok && rec.Previous != "" {
		failed.Kept = rec.Previous
	} else if rec.Backup == "" {
		failed.Kept = aside // an undo's database from before went live, then aside
	}
	if aside != "" && aside != failed.Kept {
		failed.Aside = append(slices.Clone(rec.Aside), aside)
	}
	if serr := saveRestoreRecord(r.d, failed); serr != nil {
		return putBackFailed(cause, fmt.Errorf("saving the record: %w", serr))
	}
	r.settled = true
	if nothingLeft {
		r.d.Logf("Neither the kept database nor the copy is left, so the database that is live stays")
		return fmt.Errorf("%w; nothing was put back: neither the kept database nor the copy is left, so the database that is live stays. See Recovery in the docs", cause)
	}
	if err != nil {
		return fmt.Errorf("%w; the panel's database from before is back, but restarting the panel failed: %v. See Recovery in the docs", cause, err)
	}
	r.d.Logf("The panel's database from before is back")
	return fmt.Errorf("%w; the panel's database from before is back", cause)
}

func putBackFailed(cause, err error) error {
	return fmt.Errorf("%w; putting the panel's database from before back failed too: %v. The agent tries again when it starts and in maintenance; see Recovery in the docs", cause, err)
}

// prune empties the restore folder but for kept (D9 step 5: only the
// newest kept database stays), after a restore or undo that succeeded:
// older kept files, ones moved aside, and copies an earlier crash left. A
// failure is only logged; the next restore tries again.
func (r *panelRestore) prune(ctx context.Context, kept string) {
	l, err := r.h.List(ctx, r.a, panelRestoreDir)
	if err != nil {
		r.d.Logf("Couldn't list the panel's restore folder: %v", err)
		return
	}
	ctx, cancel := removeContext(ctx)
	defer cancel()
	for _, e := range l.Entries {
		if e.Name == kept {
			continue
		}
		if err := r.h.RemoveTree(ctx, r.a, inRestore(e.Name)); err != nil && !errors.Is(err, fs.ErrNotExist) {
			r.d.Logf("Couldn't remove %s from the panel's restore folder: %v", e.Name, err)
		}
	}
}

// remove deletes a file of the restore folder with its -wal and -shm,
// even after the job was stopped; a failure is only logged.
func (r *panelRestore) remove(ctx context.Context, name string) {
	if name == "" {
		return
	}
	ctx, cancel := removeContext(ctx)
	defer cancel()
	for _, f := range []string{name, name + "-wal", name + "-shm"} {
		if err := r.h.RemoveTree(ctx, r.a, inRestore(f)); err != nil && !errors.Is(err, fs.ErrNotExist) {
			r.d.Logf("Couldn't remove %s from the panel's restore folder: %v", f, err)
		}
	}
}

// removeCopy deletes the downloaded copy's folder; none for an undo.
func (r *panelRestore) removeCopy(ctx context.Context, id contract.BackupID) {
	if id == "" {
		return
	}
	ctx, cancel := removeContext(ctx)
	defer cancel()
	if err := r.h.RemoveTree(ctx, r.a, inRestore(string(id))); err != nil && !errors.Is(err, fs.ErrNotExist) {
		r.d.Logf("Couldn't remove the downloaded copy: %v", err)
	}
}
