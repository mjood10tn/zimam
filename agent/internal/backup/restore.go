package backup

import (
	"archive/tar"
	"bytes"
	"cmp"
	"compress/gzip"
	"context"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"io/fs"
	"os"
	"path"
	"slices"
	"strings"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/helper"
	"github.com/mjood10tn/zimam/agent/internal/mysql"
	"github.com/mjood10tn/zimam/agent/internal/rclone"
	"github.com/mjood10tn/zimam/agent/internal/sites"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
)

// rcloneCat streams an rclone cat to w; tests replace it.
var rcloneCat = rclone.RunOutput

const mysqlPath = "/usr/bin/mysql"

// restoreLimits bound a files restore. The archive is the agent's own,
// its hash checked, so these only stop a runaway, not an attack.
var restoreLimits = helper.ExtractLimits{MaxBytes: 1 << 40, MaxEntries: 10_000_000}

// RestoreHelper is what a files restore asks of the helper (D5).
type RestoreHelper interface {
	Stat(ctx context.Context, a helper.Account, name string) (helper.FileInfo, error)
	Mkdir(ctx context.Context, a helper.Account, name string, mode fs.FileMode) error
	ExtractTar(ctx context.Context, a helper.Account, dest string, tarball io.Reader, lim helper.ExtractLimits) error
	RemoveTree(ctx context.Context, a helper.Account, name string) error
	// A panel restore also moves and lists files in zimam's home (v0.9.0 D9).
	Rename(ctx context.Context, a helper.Account, from, to string) error
	Chmod(ctx context.Context, a helper.Account, name string, mode fs.FileMode) error
	List(ctx context.Context, a helper.Account, dir string) (helper.Listing, error)
}

// RestoreEnv is what a restore needs besides Deps. A new database is made
// and dropped the way db.create and db.drop do it: CheckNew is db.create's
// check, run before anything is downloaded.
type RestoreEnv struct {
	Helper   RestoreHelper
	Lookup   func(username string) (helper.Account, error)
	CheckNew func(db contract.DatabaseName) error
	Create   func(ctx context.Context, db contract.DatabaseName) error
	Drop     func(ctx context.Context, db contract.DatabaseName) error
	// Job is the running job, which a panel restore names to
	// zimam:after-restore (v0.9.0 D9 step 7).
	Job contract.JobID
}

// planDestination is a plan's destination, or not_found.
func planDestination(p contract.PlanID, d sysexec.Deps) (contract.DestinationID, error) {
	plans, err := loadPlans(d.Paths)
	if err != nil {
		return "", err
	}
	i := findPlan(plans, p)
	if i < 0 {
		return "", planNotFound(p)
	}
	return plans[i].Destination, nil
}

// missing reports rclone's "directory not found" (3) and "file not found"
// (4) exits.
func missing(err error) bool {
	var exit *sysexec.ExitError
	return errors.As(err, &exit) && (exit.Code == 3 || exit.Code == 4)
}

// List answers backup.list: the plan's complete backups, oldest first, read
// from their manifests in one rclone cat. A backup without a manifest is
// incomplete and never listed (R05-D5). When there are more than fit in an
// answer, the oldest are left out and logged.
func List(ctx context.Context, d sysexec.Deps, plan contract.PlanID) (contract.BackupListResult, error) {
	res := contract.BackupListResult{Backups: []contract.BackupInfo{}}
	dest, err := planDestination(plan, d)
	if err != nil {
		return res, err
	}
	var buf bytes.Buffer
	err = rcloneCat(ctx, d, &buf, "cat", "--include", "/*/"+manifestName, string(dest)+":"+string(plan))
	if missing(err) {
		return res, nil
	}
	if err != nil {
		return res, fmt.Errorf("reading the manifests of %s: %w", plan, err)
	}
	dec := json.NewDecoder(&buf)
	dec.DisallowUnknownFields()
	for {
		var m Manifest
		if err := dec.Decode(&m); err == io.EOF {
			break
		} else if err != nil {
			return res, fmt.Errorf("reading the manifests of %s: %w", plan, err)
		}
		if m.Plan == plan && m.Backup.Validate() == nil {
			res.Backups = append(res.Backups, m.BackupInfo)
		}
	}
	slices.SortFunc(res.Backups, func(a, b contract.BackupInfo) int { return cmp.Compare(b.Backup, a.Backup) })
	if n := fits(res.Backups); n < len(res.Backups) {
		d.Logf("The list of %s's backups leaves out the %d older backups: they don't fit in one answer", plan, len(res.Backups)-n)
		res.Backups = res.Backups[:n]
	}
	slices.Reverse(res.Backups)
	return res, nil
}

// Restore answers backup.restore (R05-D10). Everything that can refuse is
// checked first; then the part is downloaded and its hash checked against
// the manifest, and only then is anything written. A database part goes
// into a new database of the site, which a failure drops again, or with
// overwrite into one the site has. A files part goes into
// ~/restores/<backup>/ through the helper, never over the live site (OQ6).
func Restore(ctx context.Context, d sysexec.Deps, env RestoreEnv, p *contract.BackupRestoreParams) (contract.BackupRestoreResult, error) {
	res := contract.BackupRestoreResult{Site: p.Site, Part: p.Part}
	st, err := sites.Load(d.Paths, p.Site)
	if errors.Is(err, fs.ErrNotExist) {
		return res, &contract.AgentError{Code: contract.ErrNotFound, Message: fmt.Sprintf("site %s doesn't exist", p.Site)}
	}
	if err != nil {
		return res, err
	}
	dest, err := planDestination(p.Plan, d)
	if err != nil {
		return res, err
	}
	db, isDB := p.Part.Database()
	var acct helper.Account
	folder := "restores/" + string(p.Backup)
	if isDB {
		res.Database = p.Database
		if err := checkDatabaseRestore(ctx, d, env, st, db, p); err != nil {
			return res, err
		}
	} else {
		if acct, err = env.Lookup("s_" + string(p.Site)); err != nil {
			return res, err
		}
		switch _, err := env.Helper.Stat(ctx, acct, folder); {
		case err == nil:
			return res, conflict("~/%s already exists in site %s's home; move or delete it first", folder, p.Site)
		case !errors.Is(err, fs.ErrNotExist):
			return res, err
		}
	}
	spool, done, err := fetch(ctx, d, dest, p.Plan, p.Backup, p.Part)
	if err != nil {
		return res, err
	}
	defer done()
	if isDB {
		return res, restoreDatabase(ctx, d, env, spool, p)
	}
	res.Folder = acct.Home + "/" + folder
	res.SkippedLinks, err = restoreFiles(ctx, d, env.Helper, acct, spool, folder)
	return res, err
}

func conflict(format string, args ...any) error {
	return &contract.AgentError{Code: contract.ErrConflict, Message: fmt.Sprintf(format, args...)}
}

// checkDatabaseRestore refuses a database restore before anything is
// downloaded: the part must be this site's database, and the target a new
// name db.create accepts, or with overwrite one the site has and that holds
// no views, routines or events by MySQL's root, which the restore couldn't
// replace (spec D6).
func checkDatabaseRestore(ctx context.Context, d sysexec.Deps, env RestoreEnv, st sites.State, db contract.DatabaseName, p *contract.BackupRestoreParams) error {
	all, err := sites.All(d.Paths)
	if err != nil {
		return err
	}
	names := make([]contract.SiteName, len(all))
	for i, s := range all {
		names[i] = s.Name
	}
	switch owner, ok := db.OwnerAmong(names); {
	case !ok:
		return conflict("the part %s belongs to no site now; only a site's own databases are restored into it", p.Part)
	case owner != p.Site:
		return conflict("the part %s is site %s's database; restore it into a database of %s", p.Part, owner, owner)
	}
	switch {
	case p.Overwrite && !st.HasDatabase(p.Database):
		return &contract.AgentError{Code: contract.ErrNotFound, Message: fmt.Sprintf("site %s has no database %s to overwrite", p.Site, p.Database)}
	case p.Overwrite:
		ok, err := mysql.Installed(d)
		if err != nil {
			return err
		}
		if !ok {
			return conflict("MySQL isn't installed on this server")
		}
		n, err := mysql.RootObjectCount(ctx, d, p.Database)
		switch {
		case mysql.IsDown(err):
			return conflict("MySQL isn't running. Start it and try again.")
		case err != nil:
			return err
		case n > 0:
			return conflict("the database %s holds %d view(s), routine(s) or event(s) made by MySQL's root (or another account with SYSTEM_USER), which a restore can't replace; restore into a new name, or drop them as root first", p.Database, n)
		}
		return nil
	case st.HasDatabase(p.Database):
		return conflict("site %s already has the database %s; restore into a new name, or overwrite it", p.Site, p.Database)
	}
	return env.CheckNew(p.Database)
}

// fetch downloads a part of a complete backup into a root-only spool file
// and checks its size and SHA-256 against the manifest. done closes and
// removes the file.
func fetch(ctx context.Context, d sysexec.Deps, dest contract.DestinationID, plan contract.PlanID, id contract.BackupID, part contract.BackupPart) (*os.File, func(), error) {
	m, err := readManifest(ctx, d, dest, plan, id)
	if err != nil {
		return nil, nil, err
	}
	return download(ctx, d, dest, plan, id, m, part, "its manifest records")
}

// readManifest reads a complete backup's manifest.
func readManifest(ctx context.Context, d sysexec.Deps, dest contract.DestinationID, plan contract.PlanID, id contract.BackupID) (Manifest, error) {
	var buf bytes.Buffer
	err := rcloneCat(ctx, d, &buf, "cat", backupDir(dest, plan, id)+manifestName)
	if missing(err) {
		return Manifest{}, &contract.AgentError{Code: contract.ErrNotFound, Message: fmt.Sprintf("backup %s of %s doesn't exist or isn't complete", id, plan)}
	}
	if err != nil {
		return Manifest{}, fmt.Errorf("reading the manifest of %s: %w", id, err)
	}
	var m Manifest
	if err := contract.DecodeStrict(buf.Bytes(), &m); err != nil {
		return Manifest{}, fmt.Errorf("the manifest of %s: %w", id, err)
	}
	return m, nil
}

// download is fetch's second half, for the manifest of backup id of plan.
// source says in the messages where m's sizes and hashes come from.
func download(ctx context.Context, d sysexec.Deps, dest contract.DestinationID, plan contract.PlanID, id contract.BackupID, m Manifest, part contract.BackupPart, source string) (*os.File, func(), error) {
	dir := backupDir(dest, plan, id)
	i := slices.IndexFunc(m.Parts, func(x contract.BackupPartInfo) bool { return x.Part == part })
	if m.Plan != plan || m.Backup != id || i < 0 {
		return nil, nil, &contract.AgentError{Code: contract.ErrNotFound, Message: fmt.Sprintf("backup %s of %s has no part %s", id, plan, part)}
	}
	want := m.Parts[i]
	if err := os.MkdirAll(d.Paths.RestoreSpoolDir(), 0o700); err != nil {
		return nil, nil, err
	}
	f, err := os.CreateTemp(d.Paths.RestoreSpoolDir(), "part-*")
	if err != nil {
		return nil, nil, err
	}
	done := func() {
		f.Close()
		os.Remove(f.Name())
	}
	sum := sha256.New()
	var n counter
	d.Logf("Downloading %s of backup %s", part, id)
	if err := rcloneCat(ctx, d, io.MultiWriter(f, sum, &n), "cat", dir+ObjectName(part)); err != nil {
		done()
		return nil, nil, fmt.Errorf("downloading %s: %w", part, err)
	}
	if got := hex.EncodeToString(sum.Sum(nil)); int64(n) != int64(want.Bytes) || got != want.SHA256 {
		done()
		return nil, nil, conflict("%s of backup %s doesn't match the size and SHA-256 %s: it was changed or damaged on the destination; nothing was restored", part, id, source)
	}
	d.Logf("%s matches the size and SHA-256 %s: %d bytes, %s", part, source, n, want.SHA256)
	if _, err := f.Seek(0, io.SeekStart); err != nil {
		done()
		return nil, nil, err
	}
	return f, done, nil
}

// restoreDatabase loads the dump into the database as the database's
// definer account (mysql.DefinerUser), made afresh for it, so that account
// owns the views, triggers, routines and events the dump makes (spec D2).
// The site's old restore account, which an earlier release can have left,
// is dropped first, and before the create, whose grant check would refuse a
// database it holds a grant on. A new database is made first and dropped
// again, with its definer account, when the restore fails; a database that
// stays has its definer account settled (settleDefiner).
func restoreDatabase(ctx context.Context, d sysexec.Deps, env RestoreEnv, spool io.Reader, p *contract.BackupRestoreParams) error {
	zr, err := gzip.NewReader(spool)
	if err != nil {
		return fmt.Errorf("reading %s: %w", p.Part, err)
	}
	if _, err := mysql.Exec(ctx, d, mysql.DropRestoreUser(p.Site)); mysql.IsDown(err) {
		return conflict("MySQL isn't running. Start it and try again.")
	} else if err != nil {
		return err
	}
	if !p.Overwrite {
		if err := env.Create(ctx, p.Database); err != nil {
			return err
		}
	}
	makeErr := makeDefiner(ctx, d, p.Database)
	accountMade := makeErr == nil
	if accountMade {
		err = loadDump(ctx, d, zr, p)
	} else {
		err = fmt.Errorf("making the definer account %s failed, so nothing was loaded: %w", mysql.DefinerUser(p.Database), makeErr)
	}
	if err == nil {
		d.Logf("Restored %s into %s", p.Part, p.Database)
		settleDefiner(ctx, d, p.Database, true)
		return nil
	}
	if !p.Overwrite {
		uctx, cancel := context.WithTimeout(context.WithoutCancel(ctx), cleanupTimeout)
		defer cancel()
		derr := env.Drop(uctx, p.Database)
		if derr == nil {
			d.Logf("Dropped the new database %s again", p.Database)
			return fmt.Errorf("restoring into %s failed, and the new database was dropped, so nothing was kept: %w", p.Database, err)
		}
		// Drop can have dropped the definer account before it failed, so it
		// is made again.
		if rerr := settleDefiner(ctx, d, p.Database, false); rerr != nil {
			d.Logf("Could not make the definer account %s again: %v", mysql.DefinerUser(p.Database), rerr)
		}
		return fmt.Errorf("restoring into %s failed: %w; dropping it again failed too, drop it with db.drop: %v", p.Database, err, derr)
	}
	if accountMade {
		err = fmt.Errorf("restoring into %s failed; it may hold part of the backup: %w", p.Database, err)
	}
	if rerr := settleDefiner(ctx, d, p.Database, accountMade); rerr != nil {
		return fmt.Errorf("%w; objects from an earlier restore don't work until the restore is run again: making the definer account %s again failed: %v", err, mysql.DefinerUser(p.Database), rerr)
	}
	return err
}

// makeDefiner drops the database's definer account if it exists, creates it
// and grants it the database. Over an existing database, objects from an
// earlier restore don't work from the drop until the grant, so nothing else
// sits between them, and they run to the end even when the job is stopped.
func makeDefiner(ctx context.Context, d sysexec.Deps, db contract.DatabaseName) error {
	ctx, cancel := context.WithTimeout(context.WithoutCancel(ctx), cleanupTimeout)
	defer cancel()
	_, err := mysql.Exec(ctx, d, mysql.DropDefinerUser(db), mysql.CreateDefinerUser(db), mysql.GrantDefiner(db))
	return err
}

// settleDefiner leaves the definer account of a database that stays as it
// should be, even when the job was stopped: made again unless accountMade,
// then locked, and dropped if it owns nothing. A failed lock or count leaves
// it and is only logged: only OS root can log in as it, and the next restore
// or the database's drop cleans up. Its error is a failed making again,
// after which objects of an earlier restore don't work.
func settleDefiner(ctx context.Context, d sysexec.Deps, db contract.DatabaseName, accountMade bool) error {
	var rerr error
	if !accountMade {
		rerr = makeDefiner(ctx, d, db)
	}
	ctx, cancel := context.WithTimeout(context.WithoutCancel(ctx), cleanupTimeout)
	defer cancel()
	user := mysql.DefinerUser(db)
	later := fmt.Sprintf("the next restore into %s or its drop cleans it up", db)
	if _, err := mysql.Exec(ctx, d, mysql.LockDefinerUser(db)); err != nil {
		d.Logf("Could not lock the definer account %s of %s (only OS root can log in as it); %s: %v", user, db, later, err)
		return rerr
	}
	objects, events, err := mysql.DefinerObjectCount(ctx, d, db)
	switch {
	case err != nil:
		d.Logf("Could not count what the definer account %s owns in %s, so it stays, locked; %s: %v", user, db, later, err)
	case objects == 0:
		if _, err := mysql.Exec(ctx, d, mysql.DropDefinerUser(db)); err != nil {
			d.Logf("Could not drop the definer account %s, which owns nothing in %s and is locked; %s: %v", user, db, later, err)
		}
	default:
		ev := "1 event"
		if events != 1 {
			ev = fmt.Sprintf("%d events", events)
		}
		d.Logf("Kept the definer account %s, locked: it owns %d views, triggers, routines or events in %s, %s among them. A restored event that is on runs at once.", user, objects, db, ev)
	}
	return rerr
}

// restoreClientArgs run the client as the database's definer account with
// the client's commands off, so the dump is read as SQL only: --binary-mode
// keeps only DELIMITER and \C (mysqldump's routines and triggers need
// DELIMITER), --commands=OFF and --system-command=OFF turn client commands
// and \! off as well, and --local-infile=0 refuses LOAD DATA LOCAL.
func restoreClientArgs(db contract.DatabaseName) []string {
	return []string{"--protocol=socket", "--user=" + mysql.DefinerUser(db), "--binary-mode", "--commands=OFF",
		"--system-command=OFF", "--local-infile=0", string(db)}
}

// reachOut are MySQL's refusals of a table, a column or a database the
// definer account has no rights on: a statement or object of the dump that
// uses another database (spec D7).
var reachOut = [][]byte{[]byte("ERROR 1044 "), []byte("ERROR 1142 "), []byte("ERROR 1143 ")}

// loadDump pipes the dump into the client as the database's definer
// account, which holds privileges on that database only and nothing global.
// Its DEFINER clauses are removed on the way (newDefinerFilter, spec D3), so
// the account defines what the dump makes. The filter is not a security
// check: MySQL refuses whatever the account may not do, a definer the filter
// missed included.
func loadDump(ctx context.Context, d sysexec.Deps, dump io.Reader, p *contract.BackupRestoreParams) error {
	d.Logf("Restoring %s into %s as %s, its definer account, limited to that database", p.Part, p.Database, mysql.DefinerUser(p.Database))
	_, err := d.Run.Run(ctx, sysexec.Cmd{Path: mysqlPath, Args: restoreClientArgs(p.Database), Stdin: newDefinerFilter(dump)})
	var exit *sysexec.ExitError
	switch {
	case !errors.As(err, &exit):
	case bytes.Contains(exit.Stderr, []byte("SET_ANY_DEFINER")):
		err = fmt.Errorf("the backup holds views, triggers, routines or events defined by another MySQL account in a form the restore doesn't recognise: %w", err)
	case slices.ContainsFunc(reachOut, func(code []byte) bool { return bytes.Contains(exit.Stderr, code) }):
		err = fmt.Errorf("the backup holds something that reaches outside the database, which a restore can't recreate: %w", err)
	}
	return err
}

// restoreFiles extracts the archive into folder through the helper, as
// the site user. extract-tar refuses a link pointing out of the archive or
// through another link, and archive-tree stores links as they are (an
// absolute public/storage from storage:link, say), so such links are left
// out and named instead of failing the whole restore. A failed extract
// removes the half-made folder.
func restoreFiles(ctx context.Context, d sysexec.Deps, h RestoreHelper, a helper.Account, spool *os.File, folder string) ([]string, error) {
	links, err := tarLinks(spool)
	if err != nil {
		return nil, err
	}
	skip := map[string]bool{}
	var skipped []string
	for name, target := range links {
		if helper.LinkRefused(name, target, links) != nil {
			skip[name] = true
			skipped = append(skipped, name)
		}
	}
	slices.Sort(skipped)
	for _, name := range skipped {
		d.Logf("Leaving out the link %q -> %q: it points outside the restore folder or through another link", name, links[name])
	}
	if _, err := spool.Seek(0, io.SeekStart); err != nil {
		return nil, err
	}
	if err := h.Mkdir(ctx, a, "restores", 0o700); err != nil {
		return nil, err
	}
	pr, pw := io.Pipe()
	go func() { pw.CloseWithError(filterTar(spool, pw, skip)) }()
	err = h.ExtractTar(ctx, a, folder, pr, restoreLimits)
	pr.CloseWithError(errUploadEnded)
	if err != nil {
		ctx, cancel := removeContext(ctx)
		defer cancel()
		if rerr := h.RemoveTree(ctx, a, folder); rerr != nil && !errors.Is(rerr, fs.ErrNotExist) {
			d.Logf("Could not remove the half-restored ~/%s: %v", folder, rerr)
		}
		return nil, fmt.Errorf("extracting into ~/%s: %w", folder, err)
	}
	d.Logf("Restored the files into ~/%s", folder)
	if len(skipped) > contract.MaxSkippedLinks {
		skipped = skipped[:contract.MaxSkippedLinks]
	}
	for i, name := range skipped {
		if len(name) > maxLinkName {
			skipped[i] = strings.ToValidUTF8(name[:maxLinkName], "") + "…"
		}
	}
	return skipped, nil
}

// maxLinkName is how much of a skipped link's name the result keeps, in
// bytes. The panel refuses an answer over 1 MiB, and JSON can write one byte
// as six, so this times contract.MaxSkippedLinks stays well below it. The
// job log has the whole names.
const maxLinkName = 1024

// tarLinks are an archive's symlink members and their targets, by clean
// name as extract-tar keys them.
func tarLinks(r io.Reader) (map[string]string, error) {
	zr, err := gzip.NewReader(r)
	if err != nil {
		return nil, err
	}
	tr := tar.NewReader(zr)
	links := map[string]string{}
	for {
		h, err := tr.Next()
		if err == io.EOF {
			return links, nil
		}
		if err != nil {
			return nil, err
		}
		if h.Typeflag == tar.TypeSymlink {
			links[path.Clean(h.Name)] = h.Linkname
		}
	}
}

// filterTar copies the gzip tarball r to w without the symlinks in skip.
func filterTar(r io.Reader, w io.Writer, skip map[string]bool) error {
	zr, err := gzip.NewReader(r)
	if err != nil {
		return err
	}
	tr := tar.NewReader(zr)
	zw := gzip.NewWriter(w)
	tw := tar.NewWriter(zw)
	for {
		h, err := tr.Next()
		if err == io.EOF {
			break
		}
		if err != nil {
			return err
		}
		if h.Typeflag == tar.TypeSymlink && skip[path.Clean(h.Name)] {
			continue
		}
		if err := tw.WriteHeader(h); err != nil {
			return err
		}
		if _, err := io.Copy(tw, tr); err != nil {
			return err
		}
	}
	if err := tw.Close(); err != nil {
		return err
	}
	return zw.Close()
}
