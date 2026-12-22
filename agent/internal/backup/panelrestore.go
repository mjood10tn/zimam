package backup

import (
	"archive/tar"
	"compress/gzip"
	"context"
	"errors"
	"fmt"
	"io"
	"io/fs"
	"os"
	"path/filepath"
	"slices"
	"strconv"
	"strings"
	"time"

	"golang.org/x/sys/unix"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/bootstrap"
	"github.com/mjood10tn/zimam/agent/internal/helper"
	"github.com/mjood10tn/zimam/agent/internal/jobs"
	"github.com/mjood10tn/zimam/agent/internal/paths"
	"github.com/mjood10tn/zimam/agent/internal/release"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
	"github.com/mjood10tn/zimam/agent/internal/systemd"
	"github.com/mjood10tn/zimam/agent/internal/upgrade"
)

// A panel restore's files, relative to zimam's home, where the helper
// works (paths.PanelDatabase and PanelRestoreDir are the same places).
const (
	panelDatabase   = "panel/shared/database.sqlite"
	panelRestoreDir = "panel/shared/restore"
	// copyName is the downloaded database in its backup's folder.
	copyName = "database.sqlite"
	// A kept database is before-<UTC time>.sqlite in the restore folder.
	keptPrefix, keptSuffix = "before-", ".sqlite"
)

// The outcomes a panel restore's record holds.
const (
	outcomePending = "pending" // the swap is under way: a crash leaves it so
	outcomeDone    = "done"
	outcomeUndone  = "undone"
	outcomeFailed  = "failed"
)

// PanelRestoreRecord is /var/lib/zimam/panel-restore.json, root 0600
// (v0.9.0 D9 step 10): the last panel restore, and the database it kept.
type PanelRestoreRecord struct {
	Backup  contract.BackupID `json:"backup,omitempty"` // empty for an undo
	At      time.Time         `json:"at"`
	Outcome string            `json:"outcome"`
	// Kept is the kept database in the restore folder, the one an undo puts
	// back; empty when there is none.
	Kept string `json:"kept,omitempty"`
	// Source is the file a pending swap puts live, in the restore folder:
	// the copy, or for an undo the kept file.
	Source string `json:"source,omitempty"`
	// Previous is, while pending, the kept database from before this run,
	// which a failed run keeps.
	Previous string `json:"previous,omitempty"`
	// Aside are the live databases that putting things back moved aside, as
	// before-<UTC time>.sqlite: nothing that was live is ever deleted.
	Aside []string `json:"aside,omitempty"`
}

// putBackTimeout bounds putting the database from before back, health
// check included, which runs even when the job was stopped. The job's unit
// gives it time to (jobs' TimeoutStopSec for panel.restore).
const putBackTimeout = 3 * time.Minute

// The done record is saved this many times before the job gives up.
const recordTries = 3

var (
	// freeSpace is the space unprivileged users may still use on path's
	// file system; tests replace it.
	freeSpace = func(path string) (uint64, error) {
		var st unix.Statfs_t
		if err := unix.Statfs(path, &st); err != nil {
			return 0, err
		}
		return st.Bavail * uint64(st.Bsize), nil
	}
	// panelHealthy waits for the panel to answer, as an upgrade does; tests
	// replace it.
	panelHealthy = func(ctx context.Context, d sysexec.Deps) error {
		return upgrade.Retry(ctx, func() error { return bootstrap.PanelAnswers(ctx, d) })
	}
	// saveRestoreRecord writes the record; recordRetry is the wait between
	// tries of the done record. Tests replace both.
	saveRestoreRecord = func(d sysexec.Deps, rec PanelRestoreRecord) error {
		return saveJSON(d.Paths, d.Paths.PanelRestoreRecord(), rec)
	}
	recordRetry = time.Second
)

// CheckPanelRestoreFinished refuses an upgrade or rollback while a panel
// restore's record says pending: the swap that recovery undoes must not
// meet a new panel release.
func CheckPanelRestoreFinished(p paths.Paths) error {
	var rec PanelRestoreRecord
	if err := loadJSON(p.PanelRestoreRecord(), &rec); err != nil {
		return err
	}
	if rec.Outcome == outcomePending {
		return conflict("A panel restore didn't finish; the agent puts the previous database back first. Try again in a few minutes. If it keeps failing, see Recovery in the docs.")
	}
	return nil
}

// checkRefusals are zimam:check-restore's refusals, by the key it prints,
// as the job says them (spec D8).
var checkRefusals = map[string]string{
	"zimam.panel_restore.foreign":  "This backup was made by another Zimam install (its secrets don't open with this panel's key). Restoring it here isn't supported; see Recovery.",
	"zimam.panel_restore.no_2fa":   "This backup can't be checked: it was made before 2FA was set up, so nothing in it proves it came from this panel. Restore a newer backup.",
	"zimam.panel_restore.no_admin": "This backup can't be used: it holds no admin account. Restore a newer backup.",
	"zimam.panel_restore.corrupt":  "This backup can't be used: the database file in it is damaged or isn't a database. Restore another backup.",
}

// CheckPanelRestore is panel.restore's precheck, run again by the job (D9
// step 1, the refusals that need no download): no upgrade or earlier
// restore is mid-swap, and there is a kept database to put back, or the
// backup's run record lists the panel's part. It returns the last
// restore's record.
func CheckPanelRestore(d sysexec.Deps, p *contract.PanelRestoreParams) (PanelRestoreRecord, error) {
	var rec PanelRestoreRecord
	st, err := release.LoadState(d.Paths, release.Version)
	if err != nil {
		return rec, err
	}
	if st.Pending != nil {
		return rec, conflict("An upgrade of Zimam to %s is under way; wait for it to finish", st.Pending.To)
	}
	if err := loadJSON(d.Paths.PanelRestoreRecord(), &rec); err != nil {
		return rec, err
	}
	if rec.Outcome == outcomePending {
		return rec, conflict("The last panel restore was cut short; the agent puts the database from before it back when it starts and in maintenance. If it keeps failing, see Recovery in the docs.")
	}
	if p.Undo {
		if rec.Kept == "" {
			return rec, &contract.AgentError{Code: contract.ErrNotFound, Message: "There is no kept panel database to put back"}
		}
		return rec, nil
	}
	if _, err := planDestination(p.Plan, d); err != nil {
		return rec, err
	}
	path := d.Paths.BackupRunRecord(p.Plan, p.Backup)
	if _, err := os.Stat(path); errors.Is(err, fs.ErrNotExist) {
		return rec, &contract.AgentError{Code: contract.ErrNotFound, Message: fmt.Sprintf("backup %s of %s doesn't exist on this server", p.Backup, p.Plan)}
	}
	var run contract.BackupRunRecord
	if err := loadJSON(path, &run); err != nil {
		return rec, err
	}
	hasPanel := slices.ContainsFunc(run.Parts, func(x contract.BackupPartInfo) bool { return x.Part == contract.PanelPart })
	if run.Status != contract.BackupSucceeded || !hasPanel {
		return rec, conflict("backup %s of %s doesn't hold the panel's database", p.Backup, p.Plan)
	}
	return rec, nil
}

// RestorePanel answers panel.restore (v0.9.0 D9). It holds the upgrade
// lock, so no upgrade, rollback or interrupted-upgrade recovery runs
// meanwhile, and the panel restore lock, which the panel part of a backup
// run, bootstrap and panel setup-link wait for. Everything that can refuse
// comes before the panel stops: the download, the checks and the
// migration touch only the copy. The current database is kept, then the
// swap starts with the record saying pending; a failure from there puts
// the database from before back.
func RestorePanel(ctx context.Context, d sysexec.Deps, env RestoreEnv, p contract.PanelRestoreParams) (contract.PanelRestoreResult, error) {
	res := contract.PanelRestoreResult{Backup: p.Backup}
	unlockUpgrade, ok, err := sysexec.TryLock(d.Paths.UpgradeLock())
	if err != nil {
		return res, err
	}
	if !ok {
		return res, &contract.AgentError{Code: contract.ErrBusy, Message: "An upgrade or rollback of Zimam is running; wait for it to finish"}
	}
	defer unlockUpgrade()
	unlock, err := sysexec.Lock(ctx, d.Paths.PanelRestoreLock())
	if err != nil {
		return res, err
	}
	defer unlock()
	rec, err := CheckPanelRestore(d, &p)
	if err != nil {
		return res, err
	}
	a, err := env.Lookup("zimam")
	if err != nil {
		return res, err
	}
	r := &panelRestore{d: d, h: env.Helper, a: a, job: env.Job, kept: rec.Kept}
	if err := r.h.Mkdir(ctx, a, panelRestoreDir, 0o700); err != nil {
		return res, err
	}
	in := rec.Kept
	if p.Undo {
		d.Logf("Putting back the panel's database kept as %s", in)
		if _, err := r.h.Stat(ctx, a, inRestore(in)); errors.Is(err, fs.ErrNotExist) {
			return res, &contract.AgentError{Code: contract.ErrNotFound, Message: fmt.Sprintf("The kept panel database %s is gone", in)}
		} else if err != nil {
			return res, err
		}
		if err := r.roomFor(ctx, 0); err != nil {
			return res, err
		}
	} else {
		in = string(p.Backup) + "/" + copyName
		dest, err := planDestination(p.Plan, d)
		if err != nil {
			return res, err
		}
		if err := r.unpack(ctx, dest, p.Plan, p.Backup); err != nil {
			r.removeCopy(ctx, p.Backup)
			return res, err
		}
	}
	kept, err := r.prepare(ctx, in)
	if err != nil {
		r.removeCopy(ctx, p.Backup)
		return res, err
	}
	pending := PanelRestoreRecord{Backup: p.Backup, At: d.Now().UTC(), Outcome: outcomePending, Kept: kept, Source: in, Previous: rec.Kept, Aside: rec.Aside}
	if err := saveRestoreRecord(d, pending); err != nil {
		r.remove(ctx, kept)
		r.removeCopy(ctx, p.Backup)
		return res, err
	}
	if err := r.swap(ctx, in, kept, p.Backup); err != nil {
		ctx, cancel := context.WithTimeout(context.WithoutCancel(ctx), putBackTimeout)
		defer cancel()
		err = r.putBack(ctx, pending, err)
		if r.settled {
			if herr := panelHealthy(ctx, d); herr != nil {
				err = fmt.Errorf("%w; the panel doesn't answer: %v. See Recovery in the docs", err, herr)
			}
		}
		return res, err
	}
	done := PanelRestoreRecord{Backup: p.Backup, At: pending.At, Outcome: outcomeDone, Kept: kept}
	if p.Undo {
		done.Outcome = outcomeUndone
	}
	res.Kept = kept
	err = saveRestoreRecord(d, done)
	for try := 1; err != nil && try < recordTries; try++ {
		time.Sleep(recordRetry)
		err = saveRestoreRecord(d, done)
	}
	if err != nil {
		// Left pending, recovery puts the database from before back and
		// keeps the restored one aside: the restore is in place, so the
		// panel learns it.
		return res, &jobs.Landed{Err: fmt.Errorf("the panel's database is restored, but its record couldn't be saved, so the agent puts the database from before back when it next starts or runs maintenance, and keeps the restored one in the restore folder: %w", err)}
	}
	r.prune(ctx, kept)
	d.Logf("The panel's database is restored; the one from before is kept as %s", kept)
	return res, nil
}

// RecoverPanelRestore finishes a panel restore a crash cut short in its
// swap: the record says pending and no restore holds its lock. It puts the
// database from before back as a failed restore does, and says whether it
// did anything. The agent runs it as it starts, and maintenance runs it too
// (the pattern of upgrade.Recover).
func RecoverPanelRestore(ctx context.Context, d sysexec.Deps, env RestoreEnv) (bool, error) {
	var rec PanelRestoreRecord
	if err := loadJSON(d.Paths.PanelRestoreRecord(), &rec); err != nil || rec.Outcome != outcomePending {
		return false, err
	}
	unlock, ok, err := sysexec.TryLock(d.Paths.PanelRestoreLock())
	if err != nil || !ok {
		return false, err
	}
	defer unlock()
	// Again under the lock: the restore may have ended since.
	if err := loadJSON(d.Paths.PanelRestoreRecord(), &rec); err != nil || rec.Outcome != outcomePending {
		return false, err
	}
	a, err := env.Lookup("zimam")
	if err != nil {
		return false, err
	}
	r := &panelRestore{d: d, h: env.Helper, a: a}
	d.Logf("A panel restore was cut short; putting the panel's database from before it back")
	err = r.putBack(ctx, rec, errors.New("the panel restore was cut short"))
	if !r.settled {
		return false, err
	}
	d.Logf("%v", err)
	return true, nil
}

// WaitPanelRestore takes the panel restore lock, waiting while a panel
// restore holds it, for what writes the panel's database or starts its
// units outside the job queue: a backup run's panel part, bootstrap
// --repair and panel setup-link (v0.9.0 D9).
func WaitPanelRestore(ctx context.Context, d sysexec.Deps) (unlock func(), err error) {
	unlock, ok, err := sysexec.TryLock(d.Paths.PanelRestoreLock())
	if err != nil || ok {
		return unlock, err
	}
	d.Logf("Waiting for the panel's database restore to finish")
	return sysexec.Lock(ctx, d.Paths.PanelRestoreLock())
}

// panelRestore is one restore's view of zimam's home.
type panelRestore struct {
	d   sysexec.Deps
	h   RestoreHelper
	a   helper.Account
	job contract.JobID
	// kept is the kept file the record names when the run starts, which
	// an undo needs.
	kept string
	// settled says putBack left the files as they should be and the record
	// saying failed.
	settled bool
}

// inRestore is a file of the restore folder, relative to zimam's home.
func inRestore(name string) string { return panelRestoreDir + "/" + name }

// abs is a file of the restore folder by its full path, for artisan.
func (r *panelRestore) abs(name string) string { return r.d.Paths.PanelRestoreDir() + "/" + name }

func (r *panelRestore) artisan(ctx context.Context, args ...string) (sysexec.Result, error) {
	return bootstrap.Artisan(ctx, r.d, r.d.Paths.PanelCurrent()+"/artisan", args...)
}

// unpack downloads the panel part into the restore spool, checks it holds
// one database file and nothing else (no link, device, fifo or second
// file), that /home/zimam has room for it and the kept database, and
// unpacks it through the helper, as zimam, to <backup>/database.sqlite in
// the restore folder (D9 step 2). A backup made by a newer release is
// refused before the download.
func (r *panelRestore) unpack(ctx context.Context, dest contract.DestinationID, plan contract.PlanID, id contract.BackupID) error {
	m, err := readManifest(ctx, r.d, dest, plan, id)
	if err != nil {
		return err
	}
	if release.CompareVersions(m.AgentVersion, release.Version) > 0 {
		return conflict("Upgrade Zimam to %s or later first", m.AgentVersion)
	}
	spool, done, err := download(ctx, r.d, dest, plan, id, m, contract.PanelPart)
	if err != nil {
		return err
	}
	defer done()
	size, err := databaseSize(spool, id)
	if err != nil {
		return err
	}
	if err := r.roomFor(ctx, size); err != nil {
		return err
	}
	if _, err := spool.Seek(0, io.SeekStart); err != nil {
		return err
	}
	dir := inRestore(string(id))
	if err := r.h.RemoveTree(ctx, r.a, dir); err != nil && !errors.Is(err, fs.ErrNotExist) {
		return err
	}
	if err := r.h.Mkdir(ctx, r.a, dir, 0o700); err != nil {
		return err
	}
	pr, pw := io.Pipe()
	go func() { pw.CloseWithError(databaseTar(spool, pw)) }()
	err = r.h.ExtractTar(ctx, r.a, dir, pr, restoreLimits)
	pr.CloseWithError(errUploadEnded)
	if err != nil {
		return fmt.Errorf("unpacking the panel's database: %w", err)
	}
	return r.h.Chmod(ctx, r.a, dir+"/"+copyName, 0o600)
}

// databaseSize checks that the panel part's archive holds folders and one
// regular .sqlite file only, and returns that file's size.
func databaseSize(r io.Reader, id contract.BackupID) (int64, error) {
	zr, err := gzip.NewReader(r)
	if err != nil {
		return 0, fmt.Errorf("reading the panel part: %w", err)
	}
	tr := tar.NewReader(zr)
	size := int64(-1)
	for {
		h, err := tr.Next()
		if err == io.EOF {
			break
		}
		if err != nil {
			return 0, fmt.Errorf("reading the panel part: %w", err)
		}
		switch {
		case h.Typeflag == tar.TypeDir:
		case h.Typeflag == tar.TypeReg && size < 0 && strings.HasSuffix(h.Name, ".sqlite"):
			size = h.Size
		default:
			return 0, conflict("the panel part of backup %s may hold one database file and nothing else, but it holds %q; nothing was restored", id, h.Name)
		}
	}
	if size < 0 {
		return 0, conflict("the panel part of backup %s holds no database file; nothing was restored", id)
	}
	return size, nil
}

// databaseTar writes a gzip tarball of the one database file of the
// checked archive r, named copyName, for extract-tar.
func databaseTar(r io.Reader, w io.Writer) error {
	zr, err := gzip.NewReader(r)
	if err != nil {
		return err
	}
	tr := tar.NewReader(zr)
	for {
		h, err := tr.Next()
		if err != nil {
			return err // io.EOF too: databaseSize found the file
		}
		if h.Typeflag != tar.TypeReg {
			continue
		}
		zw := gzip.NewWriter(w)
		tw := tar.NewWriter(zw)
		if err := tw.WriteHeader(&tar.Header{Name: copyName, Typeflag: tar.TypeReg, Mode: 0o600, Size: h.Size, ModTime: h.ModTime}); err != nil {
			return err
		}
		if _, err := io.Copy(tw, tr); err != nil {
			return err
		}
		if err := tw.Close(); err != nil {
			return err
		}
		return zw.Close()
	}
}

// roomFor refuses when /home/zimam has less free space than the copy
// (extra) and the kept database, a copy of the live one, need (Review
// Focus 3).
func (r *panelRestore) roomFor(ctx context.Context, extra int64) error {
	live, err := r.h.Stat(ctx, r.a, panelDatabase)
	if err != nil {
		return fmt.Errorf("the panel's database: %w", err)
	}
	free, err := freeSpace(r.d.Paths.PanelHome())
	if err != nil {
		return err
	}
	const mb = 1 << 20
	need := uint64(extra + live.Size)
	if free >= need {
		return nil
	}
	msg := fmt.Sprintf("The panel's restore needs %d MB free in /home/zimam; %d MB are free.", (need+mb-1)/mb, free/mb)
	// Databases earlier failures moved aside stay until a restore succeeds.
	// The kept file the record names isn't counted: it is the undo's, not
	// one to delete.
	var held int64
	if l, err := r.h.List(ctx, r.a, panelRestoreDir); err == nil {
		for _, e := range l.Entries {
			if e.Mode.IsRegular() && e.Name != r.kept {
				held += e.Size
			}
		}
	}
	if held > 0 {
		msg += fmt.Sprintf(" /home/zimam/%s holds %d MB of earlier databases.", panelRestoreDir, (held+mb-1)/mb)
	}
	return conflict("%s", msg)
}

// newKeptName is a name for a new database in the restore folder,
// before-<UTC time>.sqlite, with a counter when that is a file already or a
// name in taken: a rename onto it would replace that database.
func (r *panelRestore) newKeptName(ctx context.Context, taken ...string) (string, error) {
	stamp := keptPrefix + r.d.Now().UTC().Format(idLayout)
	for n := 1; ; n++ {
		name := stamp + keptSuffix
		if n > 1 {
			name = fmt.Sprintf("%s-%d%s", stamp, n, keptSuffix)
		}
		if slices.Contains(taken, name) {
			continue
		}
		switch _, err := r.h.Stat(ctx, r.a, inRestore(name)); {
		case errors.Is(err, fs.ErrNotExist):
			return name, nil
		case err != nil:
			return "", err
		}
	}
}

// prepare checks the file in (D8, D9 step 3), migrates and cleans it (step
// 4; for an undo's kept file too, which an upgrade since may have left
// behind the panel's migrations), and keeps the current database (step 5).
// It returns the kept file's name.
func (r *panelRestore) prepare(ctx context.Context, in string) (string, error) {
	r.d.Logf("Checking that the database was made by this panel")
	res, err := r.artisan(ctx, "zimam:check-restore", r.abs(in))
	out := strings.TrimSpace(string(res.Stdout))
	var exit *sysexec.ExitError
	switch msg, refused := checkRefusals[out]; {
	case err == nil && out == "Accepted.":
	case refused && errors.As(err, &exit) && exit.Code == 1:
		return "", conflict("%s", msg)
	default:
		return "", fmt.Errorf("zimam:check-restore didn't accept the database: %s", outcomeText(out, err))
	}
	r.d.Logf("Migrating the database and emptying its queue, cache and sessions")
	res, err = r.artisan(ctx, "zimam:prepare-restore", r.abs(in))
	if out := strings.TrimSpace(string(res.Stdout)); err != nil || out != "Prepared." {
		return "", fmt.Errorf("preparing the database failed: %s", outcomeText(out, err))
	}
	kept, err := r.newKeptName(ctx, in)
	if err != nil {
		return "", err
	}
	r.d.Logf("Keeping the current database as %s", kept)
	if _, err := r.artisan(ctx, "zimam:snapshot-db", r.abs(kept)); err != nil {
		r.remove(ctx, kept)
		return "", fmt.Errorf("keeping the current database: %w", err)
	}
	if err := r.h.Chmod(ctx, r.a, inRestore(kept), 0o600); err != nil {
		r.remove(ctx, kept)
		return "", err
	}
	return kept, nil
}

// outcomeText is a command's first output line, without control
// characters and at most 300 bytes, or its error when it printed nothing.
func outcomeText(out string, err error) string {
	line, _, _ := strings.Cut(out, "\n")
	line = strings.Map(func(c rune) rune {
		if c < 0x20 || c == 0x7f {
			return -1
		}
		return c
	}, line)
	if len(line) > 300 {
		line = line[:300]
	}
	switch {
	case line == "" && err != nil:
		return err.Error()
	case line == "":
		return "it printed nothing"
	}
	return line
}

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
	if err := step("taking the panel down", artisan("down")); err != nil {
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
	for _, e := range l.Entries {
		if e.Name == kept {
			continue
		}
		if err := r.h.RemoveTree(context.WithoutCancel(ctx), r.a, inRestore(e.Name)); err != nil && !errors.Is(err, fs.ErrNotExist) {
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
	ctx = context.WithoutCancel(ctx)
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
	if err := r.h.RemoveTree(context.WithoutCancel(ctx), r.a, inRestore(string(id))); err != nil && !errors.Is(err, fs.ErrNotExist) {
		r.d.Logf("Couldn't remove the downloaded copy: %v", err)
	}
}
