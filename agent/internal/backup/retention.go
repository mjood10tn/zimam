package backup

import (
	"context"
	"errors"
	"fmt"
	"io/fs"
	"maps"
	"os"
	"slices"
	"strings"
	"time"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
)

// staleIncomplete is how old a backup without its manifest must be before
// retention deletes it: a younger one may still be uploading (R05-D8).
const staleIncomplete = 24 * time.Hour

const idLayout = "20060102T150405Z"

// listBackups lists a plan's folder on its destination: each backup id
// found, and the objects in it, the manifest too when it is there. Names
// that aren't backup ids are left out, so nothing else is ever touched. A
// folder that doesn't exist yet (rclone's exit 3) holds none.
func listBackups(ctx context.Context, d sysexec.Deps, dest contract.DestinationID, plan contract.PlanID) (map[contract.BackupID][]string, error) {
	res, err := rcloneRun(ctx, d, nil, "lsf", "--max-depth", "2", string(dest)+":"+string(plan))
	var exit *sysexec.ExitError
	if errors.As(err, &exit) && exit.Code == 3 {
		return map[contract.BackupID][]string{}, nil
	}
	if err != nil {
		return nil, fmt.Errorf("listing the backups of %s: %w", plan, err)
	}
	out := map[contract.BackupID][]string{}
	for line := range strings.SplitSeq(strings.TrimSpace(string(res.Stdout)), "\n") {
		dir, rest, _ := strings.Cut(line, "/")
		id := contract.BackupID(dir)
		if id.Validate() != nil {
			continue
		}
		out[id] = append(out[id], rest)
	}
	return out, nil
}

// keep is what the retention rules keep among complete backups (R05-D8):
// the newest keep_last, and the newest backup of each of the newest
// keep_daily days, keep_weekly ISO weeks and keep_monthly months that have
// one. Periods are in UTC, the ids' zone.
func keep(complete []contract.BackupID, r contract.Retention) map[contract.BackupID]bool {
	ids := slices.Clone(complete)
	slices.Sort(ids)
	slices.Reverse(ids)
	kept := map[contract.BackupID]bool{}
	for i, id := range ids {
		if i < r.KeepLast {
			kept[id] = true
		}
	}
	rule := func(n int, period func(time.Time) string) {
		seen := map[string]bool{}
		for _, id := range ids {
			t, err := time.Parse(idLayout, string(id))
			if err != nil || len(seen) >= n {
				continue
			}
			if p := period(t); !seen[p] {
				seen[p] = true
				kept[id] = true
			}
		}
	}
	rule(r.KeepDaily, func(t time.Time) string { return t.Format("2006-01-02") })
	rule(r.KeepWeekly, func(t time.Time) string { y, w := t.ISOWeek(); return fmt.Sprint(y, "-", w) })
	rule(r.KeepMonthly, func(t time.Time) string { return t.Format("2006-01") })
	return kept
}

// Prune deletes the plan's backups no rule keeps, and incomplete ones older
// than a day, for valid ids only (R05-D8). It is called once run has ended
// with every part passed, under the plan's lock; that run's own backup always
// stays. Other backups can lack the parts that failed in their runs, so the
// rules also count for each part of run among the backups that hold it: a
// part that failed for a while keeps its older copies. A whole backup with a
// later id than run's was made while the clock was ahead: it takes no place in
// the rules, and stays until runs have passed its id. The old records of
// backups that are gone go too.
func Prune(ctx context.Context, d sysexec.Deps, plan contract.BackupPlanParams, run contract.BackupRunRecord) error {
	found, err := listBackups(ctx, d, plan.Destination, plan.ID)
	if err != nil {
		return err
	}
	var complete, doomed []contract.BackupID
	for id, objects := range found {
		if slices.Contains(objects, manifestName) {
			if id <= run.Backup {
				complete = append(complete, id)
			}
			continue
		}
		// An id that matches but isn't a real time has no age: it stays.
		if t, err := time.Parse(idLayout, string(id)); err == nil && d.Now().Sub(t) > staleIncomplete {
			doomed = append(doomed, id)
		}
	}
	kept := keep(complete, plan.Retention)
	kept[run.Backup] = true
	for _, p := range run.Parts {
		holders := slices.DeleteFunc(slices.Clone(complete), func(id contract.BackupID) bool { return !slices.Contains(found[id], ObjectName(p.Part)) })
		maps.Copy(kept, keep(holders, plan.Retention))
	}
	for _, id := range complete {
		if !kept[id] {
			doomed = append(doomed, id)
		}
	}
	slices.Sort(doomed)
	slices.Reverse(doomed)
	var errs []error
	for _, id := range doomed {
		if err := deleteBackup(ctx, d, plan.Destination, plan.ID, id); err != nil {
			errs = append(errs, fmt.Errorf("deleting backup %s: %w", id, err))
			continue
		}
		d.Logf("Deleted backup %s of %s", id, plan.ID)
		delete(found, id)
	}
	// A list without the backup just made isn't the plan's whole folder.
	if _, ok := found[run.Backup]; ok {
		errs = append(errs, pruneRecords(d, plan.ID, found))
	}
	return errors.Join(errs...)
}

// pruneRecords deletes the plan's run records that are older than the log
// retention and whose backup isn't among found, whoever deleted it. For the
// records that list the panel's part nothing else does: maintenance keeps
// them while the plan exists, and can't tell whether the backup still does.
// Maintenance deletes the logs.
func pruneRecords(d sysexec.Deps, plan contract.PlanID, found map[contract.BackupID][]string) error {
	rs, err := planRecords(d.Paths, plan)
	if err != nil {
		return err
	}
	before := contract.BackupID(d.Now().UTC().Add(-time.Duration(d.Config.LogRetentionDays) * 24 * time.Hour).Format(idLayout))
	var errs []error
	for _, r := range rs {
		if _, ok := found[r.Backup]; ok || r.Backup >= before {
			continue
		}
		// Maintenance may have deleted it since the folder was read.
		if err := os.Remove(d.Paths.BackupRunRecord(plan, r.Backup)); err != nil && !errors.Is(err, fs.ErrNotExist) {
			errs = append(errs, err)
		}
	}
	return errors.Join(errs...)
}

// deleteBackup deletes a backup, or what is left of one, from its
// destination. The manifest goes first: a purge that is cut short then leaves
// an incomplete backup, never one that is listed as whole and lacks parts.
func deleteBackup(ctx context.Context, d sysexec.Deps, dest contract.DestinationID, plan contract.PlanID, id contract.BackupID) error {
	dir := string(dest) + ":" + string(plan) + "/" + string(id)
	if _, err := rcloneRun(ctx, d, nil, "deletefile", dir+"/"+manifestName); err != nil && !missing(err) {
		return fmt.Errorf("its manifest: %w", err)
	}
	if _, err := rcloneRun(ctx, d, nil, "purge", dir); err != nil && !missing(err) {
		return err
	}
	return nil
}
