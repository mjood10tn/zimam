package backup

import (
	"context"
	"errors"
	"fmt"
	"io/fs"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"time"

	"golang.org/x/sys/unix"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/helper"
	"github.com/mjood10tn/zimam/agent/internal/mysql"
	"github.com/mjood10tn/zimam/agent/internal/paths"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
)

// RunEnv is what a run needs besides Deps: the helper for the files and
// panel parts, the account lookup, and the run logs' group (zimam-agent,
// or -1 to leave it).
type RunEnv struct {
	Helper Helper
	Lookup func(username string) (helper.Account, error)
	LogGID int
}

// RunPlan is one run of a plan, for backup.run (trigger panel) and
// `zimam-agent backup run` (trigger timer). It holds the plan's lock, so a
// second run answers busy, the timer's after waiting a minute for it. It
// uploads every part, then the manifest, and prunes by retention. A site or
// database that can't be backed up fails its own part only: the backup keeps
// the others, the run counts as failed and nothing is pruned. A run that is
// cancelled or out of time, whose destination stops answering or whose every
// part failed deletes what it uploaded. Its record and log say how it went,
// and the record's parts are those on the destination (R05-D5, D8, D9).
func RunPlan(ctx context.Context, d sysexec.Deps, env RunEnv, id contract.PlanID, trigger contract.BackupTrigger) (contract.BackupRunResult, error) {
	res := contract.BackupRunResult{Plan: id, Parts: []contract.BackupPartInfo{}}
	release, err := runLock(ctx, d.Paths, id, trigger)
	if err != nil {
		return res, err
	}
	defer release()
	plans, err := loadPlans(d.Paths)
	if err != nil {
		return res, err
	}
	i := findPlan(plans, id)
	if i < 0 {
		return res, planNotFound(id)
	}
	plan := plans[i]
	if len(plan.Sites) == 0 && len(plan.Databases) == 0 && !plan.Panel {
		return res, &contract.AgentError{Code: contract.ErrConflict, Message: fmt.Sprintf("backup plan %s has nothing left to back up", id)}
	}
	if err := failStaleRecords(d, id); err != nil {
		return res, err
	}
	started := d.Now().UTC()
	res.Backup = contract.BackupID(started.Format(idLayout))
	if _, err := os.Lstat(d.Paths.BackupRunRecord(id, res.Backup)); !errors.Is(err, fs.ErrNotExist) {
		return res, fmt.Errorf("backup %s of %s already has a record: is the clock right?", res.Backup, id)
	}
	logFile, err := openRunLog(d.Paths, id, res.Backup, env.LogGID)
	if err != nil {
		return res, err
	}
	defer logFile.Close()
	jobLog := d.Logf
	d.Logf = func(format string, args ...any) {
		jobLog(format, args...)
		fmt.Fprintf(logFile, "[%s] %s\n", time.Now().UTC().Format(time.RFC3339), fmt.Sprintf(format, args...))
	}
	rec := contract.BackupRunRecord{Plan: id, Backup: res.Backup, Trigger: trigger, Status: contract.BackupRunning,
		Parts: []contract.BackupPartInfo{}, StartedAt: started}
	if err := saveRecord(d.Paths, rec); err != nil {
		return res, err
	}
	d.Logf("Backup %s of plan %s started (%s)", res.Backup, id, trigger)
	failed, uploaded, err := runParts(ctx, d, env, plan, res.Backup, &rec)
	if err == nil && len(rec.Parts) > 0 {
		err = WriteManifest(ctx, d, plan.Destination, id, res.Backup, started, rec.Parts)
	}
	kept := err == nil && len(rec.Parts) > 0
	if err == nil && len(failed) > 0 {
		err = partsError(failed, len(rec.Parts))
	}
	finished := d.Now().UTC()
	rec.FinishedAt = &finished
	if err != nil {
		if !kept {
			rec.Parts = []contract.BackupPartInfo{}
			if uploaded {
				purgeBackup(ctx, d, plan.Destination, id, res.Backup)
			}
		}
		rec.Status, rec.Error = contract.BackupFailed, err.Error()
		d.Logf("Backup %s failed: %v", res.Backup, err)
		if serr := saveRecord(d.Paths, rec); serr != nil {
			err = fmt.Errorf("%w; saving its record: %v", err, serr)
		}
		return res, err
	}
	rec.Status = contract.BackupSucceeded
	if err := saveRecord(d.Paths, rec); err != nil {
		return res, err
	}
	res.Parts = rec.Parts
	d.Logf("Backup %s is complete: %d parts", res.Backup, len(rec.Parts))
	// The backup is whole whatever pruning does; a failure is only logged,
	// and the next run tries again.
	if err := Prune(ctx, d, plan, rec); err != nil {
		d.Logf("Pruning by retention failed: %v", err)
	}
	return res, nil
}

// partFailure is a part that failed by itself, and why.
type partFailure struct {
	part contract.BackupPart
	err  error
}

// runParts uploads the plan's databases, then its sites' files, then the
// panel's database, adding each part to rec as it passes and to failed when
// it fails by itself or takes longer than its share of ctx's time. The end of
// ctx, or an object that can't be deleted, ends the run with err: a backup
// must hold nothing its manifest doesn't list. uploaded says whether anything
// may be on the destination. The id must be new there: a clock set back must
// not mix two backups.
func runParts(ctx context.Context, d sysexec.Deps, env RunEnv, plan contract.BackupPlanParams, id contract.BackupID, rec *contract.BackupRunRecord) (failed []partFailure, uploaded bool, err error) {
	found, err := listBackups(ctx, d, plan.Destination, plan.ID)
	if err != nil {
		return nil, false, err
	}
	if _, ok := found[id]; ok {
		return nil, false, fmt.Errorf("the destination already has backup %s of %s: is the clock right?", id, plan.ID)
	}
	dir := backupDir(plan.Destination, plan.ID, id)
	parts := len(plan.Databases) + len(plan.Sites)
	if plan.Panel {
		parts++
	}
	end, limited := ctx.Deadline()
	end = end.Add(-endReserve)
	total, after := time.Until(end), parts
	run := func(part contract.BackupPart, source func(context.Context) (Source, error)) error {
		after--
		pctx := ctx
		if limited {
			limit := partLimit(time.Until(end), total, after, parts)
			var cancel context.CancelFunc
			pctx, cancel = context.WithTimeoutCause(ctx, limit, fmt.Errorf("it took longer than the %s this run had for it", limit.Round(time.Second)))
			defer cancel()
		}
		src, err := source(pctx)
		var info contract.BackupPartInfo
		if err == nil {
			uploaded = true
			info, err = Pipe(pctx, d, src, dir+ObjectName(part))
		} else if pctx.Err() != nil {
			err = fmt.Errorf("%s: %w", part, context.Cause(pctx))
		}
		if err == nil {
			rec.Parts = append(rec.Parts, info)
			return saveRecord(d.Paths, *rec)
		}
		if ctx.Err() != nil || errors.As(err, new(leftoverError)) {
			return err
		}
		d.Logf("Left %s out of the backup: %v", part, err)
		failed = append(failed, partFailure{part, err})
		return nil
	}
	for _, db := range plan.Databases {
		if err := run(contract.BackupPart("db-"+db), func(ctx context.Context) (Source, error) { return databasePart(ctx, d, db) }); err != nil {
			return failed, uploaded, err
		}
	}
	for _, site := range plan.Sites {
		if err := run(contract.BackupPart("files-"+site), func(ctx context.Context) (Source, error) { return filesPart(ctx, env, site) }); err != nil {
			return failed, uploaded, err
		}
	}
	if plan.Panel {
		err := run(contract.PanelPart, func(context.Context) (Source, error) {
			a, err := env.Lookup("zimam")
			if err != nil {
				return Source{}, fmt.Errorf("panel: %w", err)
			}
			return PanelSource(d, env.Helper, a), nil
		})
		if err != nil {
			return failed, uploaded, err
		}
	}
	return failed, uploaded, nil
}

// endReserve is the part of a run's time that no part gets: it is for
// deleting the last part's object and for the manifest. Tests replace it.
var endReserve = cleanupTimeout + time.Minute

// partLimit is how long a part may take: the time left, less a share for each
// of the parts after it. A share is half of what each part would get if the
// run's total were split evenly, so every part is sure of that much, and a
// big one can use what the others don't.
func partLimit(left, total time.Duration, after, parts int) time.Duration {
	return max(0, left-time.Duration(after)*total/time.Duration(2*parts))
}

// databasePart is the source of a database's part. mysqldump never ends on
// an event with ;; in its code, name or comment (v0.8.2 design, "Found on
// the way"), and would use up the part's time, so the database is asked
// first. An event made after this check can still do it.
func databasePart(ctx context.Context, d sysexec.Deps, db contract.DatabaseName) (Source, error) {
	n, err := mysql.UndumpableEventCount(ctx, d, db)
	switch {
	case mysql.IsDown(err):
		return Source{}, conflict("MySQL isn't running. Start it and try again.")
	case err != nil:
		return Source{}, fmt.Errorf("db-%s: %w", db, err)
	case n > 0:
		return Source{}, conflict("the database %s has %d event(s) whose code, name or comment has ;;, which mysqldump never finishes dumping: change or drop the event, then run the backup again", db, n)
	}
	return DatabaseSource(d, db), nil
}

// filesPart is the source of a site's files part.
func filesPart(ctx context.Context, env RunEnv, site contract.SiteName) (Source, error) {
	part := contract.BackupPart("files-" + site)
	a, err := env.Lookup("s_" + string(site))
	if err != nil {
		return Source{}, fmt.Errorf("%s: %w", part, err)
	}
	files, err := SiteFiles(ctx, env.Helper, a)
	if err != nil {
		return Source{}, fmt.Errorf("%s: %w", part, err)
	}
	return ArchiveSource(env.Helper, a, part, files...), nil
}

// maxReasons is how many failed parts' reasons a run's error gives. The
// run's log has them all.
const maxReasons = 3

// partsError is the error of a run whose failed parts are failed, and passed
// others passed. Every failed part's name comes before the first reason,
// since a notification cuts a long text. A plan's only part fails with its
// own error.
func partsError(failed []partFailure, passed int) error {
	if len(failed) == 1 && passed == 0 {
		return failed[0].err
	}
	names, reasons := make([]string, len(failed)), []string{}
	for i, f := range failed {
		names[i] = string(f.part)
		reason := f.err.Error()
		var ae *contract.AgentError
		if errors.As(f.err, &ae) {
			reason = ae.Message
		}
		if reason = strings.TrimRight(reason, ".\n "); !slices.Contains(reasons, reason) {
			reasons = append(reasons, reason)
		}
	}
	label := "Reason"
	if len(reasons) > 1 {
		label = "Reasons"
	}
	if len(reasons) > maxReasons {
		reasons = append(reasons[:maxReasons], "the run's log has the others")
	}
	which := fmt.Sprintf("All %d parts failed: %s.", len(failed), strings.Join(names, ", "))
	if passed > 0 {
		which = fmt.Sprintf("%d of %d parts failed: %s. The rest was backed up.", len(failed), len(failed)+passed, strings.Join(names, ", "))
	}
	return fmt.Errorf("%s %s: %s.", which, label, strings.Join(reasons, "; "))
}

// purgeBackup deletes a failed backup's folder, even after the run was
// cancelled. Retention deletes it a day later if this fails.
func purgeBackup(ctx context.Context, d sysexec.Deps, dest contract.DestinationID, plan contract.PlanID, id contract.BackupID) {
	ctx, cancel := context.WithTimeout(context.WithoutCancel(ctx), cleanupTimeout)
	defer cancel()
	if err := deleteBackup(ctx, d, dest, plan, id); err != nil {
		d.Logf("Could not delete the failed backup %s (retention deletes it after a day): %v", id, err)
		return
	}
	d.Logf("Deleted the failed backup %s", id)
}

// failStaleRecords marks failed the plan's records still saying running:
// the caller holds the plan's lock, so their runs died (killed, or the
// server stopped). What they uploaded has no manifest, so it can't be
// restored and the records list no parts.
func failStaleRecords(d sysexec.Deps, plan contract.PlanID) error {
	rs, err := planRecords(d.Paths, plan)
	if err != nil {
		return err
	}
	for _, r := range rs {
		if r.Status != contract.BackupRunning {
			continue
		}
		r.Status, r.Error, r.Parts = contract.BackupFailed, "the run stopped before it finished", []contract.BackupPartInfo{}
		if err := saveRecord(d.Paths, r); err != nil {
			return err
		}
	}
	return nil
}

// openRunLog creates a run's log, root:zimam-agent 0640 like a job log, in
// folders the group can read (R05-D9).
func openRunLog(p paths.Paths, plan contract.PlanID, id contract.BackupID, gid int) (*os.File, error) {
	path := p.BackupLog(plan, id)
	for _, dir := range []string{p.BackupLogsDir(), filepath.Dir(path)} {
		if err := os.MkdirAll(dir, 0o750); err != nil {
			return nil, err
		}
		if gid >= 0 {
			if err := os.Chown(dir, -1, gid); err != nil {
				return nil, err
			}
		}
	}
	f, err := os.OpenFile(path, os.O_WRONLY|os.O_APPEND|os.O_CREATE|unix.O_NOFOLLOW, 0o640)
	if err != nil {
		return nil, err
	}
	err = f.Chmod(0o640) // whatever the umask was
	if err == nil && gid >= 0 {
		err = f.Chown(-1, gid)
	}
	if err != nil {
		f.Close()
		return nil, err
	}
	return f, nil
}
