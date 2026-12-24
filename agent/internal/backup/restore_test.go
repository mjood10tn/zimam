package backup

import (
	"archive/tar"
	"bytes"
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
	"slices"
	"strings"
	"testing"
	"time"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/helper"
	"github.com/mjood10tn/zimam/agent/internal/mysql"
	"github.com/mjood10tn/zimam/agent/internal/services"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
)

const restoreID = contract.BackupID("20261122T033000Z")

func gz(t *testing.T, b []byte) []byte {
	t.Helper()
	var out bytes.Buffer
	w := gzip.NewWriter(&out)
	w.Write(b)
	if err := w.Close(); err != nil {
		t.Fatal(err)
	}
	return out.Bytes()
}

// siteTar is a files part with links of every kind: two inside the archive,
// one absolute (Laravel's storage:link makes those), one that climbs out,
// and one through another link.
func siteTar(t *testing.T) []byte {
	t.Helper()
	var b bytes.Buffer
	tw := tar.NewWriter(&b)
	add := func(h *tar.Header, body string) {
		h.Size = int64(len(body))
		if h.Mode == 0 {
			h.Mode = 0o640
		}
		if err := tw.WriteHeader(h); err != nil {
			t.Fatal(err)
		}
		io.WriteString(tw, body)
	}
	add(&tar.Header{Name: "site/shared/", Typeflag: tar.TypeDir, Mode: 0o750}, "")
	add(&tar.Header{Name: "site/shared/.env", Typeflag: tar.TypeReg}, "APP_KEY=x\n")
	add(&tar.Header{Name: "site/releases/initial/", Typeflag: tar.TypeDir, Mode: 0o750}, "")
	add(&tar.Header{Name: "site/releases/initial/index.html", Typeflag: tar.TypeReg}, "<h1>shop</h1>\n")
	for name, target := range map[string]string{
		".env": "../../shared/.env", "storage": "../../shared/storage",
		"public-storage": "/home/s_shop/site/shared/storage/app/public", "up": "../../../../etc", "through": "storage/app",
	} {
		add(&tar.Header{Name: "site/releases/initial/" + name, Typeflag: tar.TypeSymlink, Linkname: target, Mode: 0o777}, "")
	}
	if err := tw.Close(); err != nil {
		t.Fatal(err)
	}
	return gz(t, b.Bytes())
}

func partInfo(part contract.BackupPart, data []byte) contract.BackupPartInfo {
	sum := sha256.Sum256(data)
	return contract.BackupPartInfo{Part: part, Bytes: contract.DatabaseSize(len(data)), SHA256: hex.EncodeToString(sum[:])}
}

func manifestJSON(t *testing.T, id contract.BackupID, parts ...contract.BackupPartInfo) []byte {
	t.Helper()
	at, _ := time.Parse(idLayout, string(id))
	b, err := json.MarshalIndent(Manifest{Plan: "nightly", BackupInfo: contract.BackupInfo{Backup: id, StartedAt: at, FinishedAt: at.Add(time.Minute), Parts: parts},
		AgentVersion: "0.5.0", RcloneVersion: "1.76.0"}, "", "  ")
	if err != nil {
		t.Fatal(err)
	}
	return append(b, '\n')
}

// fakeCat answers rclone cat from objects, and records each call.
type fakeCat struct {
	objects map[string][]byte
	calls   [][]string
}

func (f *fakeCat) run(_ context.Context, _ sysexec.Deps, w io.Writer, args ...string) error {
	f.calls = append(f.calls, slices.Clone(args))
	b, ok := f.objects[strings.Join(args, " ")]
	if !ok {
		return &sysexec.ExitError{Path: "rclone", Code: 3, Stderr: []byte("directory not found")}
	}
	_, err := w.Write(b)
	return err
}

type restoreFixture struct {
	e       env
	re      RestoreEnv
	h       *fakeHelper
	cat     *fakeCat
	created []contract.DatabaseName
	dropped []contract.DatabaseName
	checked []contract.DatabaseName
	// stepsAtCreate are the MySQL steps taken before the new database was
	// made.
	stepsAtCreate []string
}

// newRestore has planEnv's sites (shop with s_shop_main, blog with
// s_blog_main), MySQL installed, the nightly plan, and backup restoreID of
// it with shop's database and files.
func newRestore(t *testing.T, scripts ...sysexec.Script) *restoreFixture {
	t.Helper()
	e := planEnv(t, append(scripts, rootSQL("0\t0"))...)
	addSite(t, e, "blog", "s_blog_main")
	if err := savePlans(e.d.Paths, []contract.BackupPlanParams{*nightlyPlan()}); err != nil {
		t.Fatal(err)
	}
	if err := services.Update(e.d.Paths, func(s *services.State) { s.MySQL = services.Entry{Installed: true, Version: "8.4.13"} }); err != nil {
		t.Fatal(err)
	}
	dump, files := gz(t, []byte(goodDump)), siteTar(t)
	dir := "offsite:nightly/" + string(restoreID) + "/"
	f := &restoreFixture{e: e, h: &fakeHelper{}, cat: &fakeCat{objects: map[string][]byte{
		"cat " + dir + "manifest.json":         manifestJSON(t, restoreID, partInfo("db-s_shop_main", dump), partInfo("files-shop", files)),
		"cat " + dir + "db-s_shop_main.sql.gz": dump,
		"cat " + dir + "files-shop.tar.gz":     files,
	}}}
	old := rcloneCat
	rcloneCat = f.cat.run
	t.Cleanup(func() { rcloneCat = old })
	f.re = RestoreEnv{
		Helper: f.h,
		Lookup: func(name string) (helper.Account, error) {
			return helper.Account{Name: name, UID: 1001, GID: 1001, Home: "/home/" + name}, nil
		},
		CheckNew: func(db contract.DatabaseName) error { f.checked = append(f.checked, db); return nil },
		Create: func(_ context.Context, db contract.DatabaseName) error {
			f.created = append(f.created, db)
			f.stepsAtCreate = steps(f.e, string(db))
			return nil
		},
		Drop: func(_ context.Context, db contract.DatabaseName) error { f.dropped = append(f.dropped, db); return nil },
	}
	return f
}

// The client a dump is loaded with: the database's definer account, not root,
// with the client's own commands and LOAD DATA LOCAL off.
func restoreClient(db string) []string {
	return []string{"--protocol=socket", "--user=" + mysql.DefinerUser(contract.DatabaseName(db)), "--binary-mode", "--commands=OFF", "--system-command=OFF", "--local-infile=0", db}
}

func mysqlRestore(db string, exit int) sysexec.Script {
	return mysqlRestoreErr(db, exit, "ERROR 1064 (42000) at line 2: You have an error in your SQL syntax")
}

func mysqlRestoreErr(db string, exit int, stderr string) sysexec.Script {
	s := sysexec.Script{Path: "/usr/bin/mysql", Args: restoreClient(db)}
	if exit != 0 {
		s.Result = sysexec.Result{ExitCode: exit, Stderr: []byte(stderr)}
	}
	return s
}

// rootSQL answers one statement the agent runs as MySQL's root (mysql.Exec)
// with out as its rows.
func rootSQL(out string) sysexec.Script {
	return sysexec.Script{Path: "/usr/bin/mysql", Args: []string{"--protocol=socket", "--user=root", "--batch", "--skip-column-names"},
		Result: sysexec.Result{Stdout: []byte(out + "\n")}}
}

func rootSQLFails() sysexec.Script {
	s := rootSQL("")
	s.Result = sysexec.Result{ExitCode: 1, Stderr: []byte("ERROR 1396 (HY000): Operation CREATE USER failed")}
	return s
}

// countAfter answers n root statements with nothing, then the count of the
// account's objects with out.
func countAfter(n int, out string) []sysexec.Script {
	s := make([]sysexec.Script, n, n+1)
	for i := range s {
		s[i] = rootSQL("")
	}
	return append(s, rootSQL(out))
}

// noRootObjects answers an overwrite's first statement, the count of the
// target's objects that MySQL's root made, with none, then runs scripts.
func noRootObjects(scripts ...sysexec.Script) []sysexec.Script {
	return append([]sysexec.Script{rootSQL("0")}, scripts...)
}

// stepNames names the statements of a restore into db: the drop of shop's
// old restore account is "old", the statements on db's definer account are
// "drop", "create", "grant" and "lock".
func stepNames(db string) map[string]string {
	a := "'" + mysql.DefinerUser(contract.DatabaseName(db)) + "'@'localhost'"
	return map[string]string{
		"DROP USER IF EXISTS 'zimam_r_shop'@'localhost';": "old",
		"DROP USER IF EXISTS " + a + ";":                  "drop",
		"CREATE USER " + a + " IDENTIFIED WITH auth_socket AS 'root' COMMENT 'Zimam: owns what a restore made in " + db + "';": "create",
		"GRANT ALL PRIVILEGES ON `" + strings.ReplaceAll(db, "_", `\_`) + "`.* TO " + a + ";":                                  "grant",
		"ALTER USER " + a + " ACCOUNT LOCK;": "lock",
	}
}

// steps are the MySQL runs so far, in order: a root statement by its name
// in stepNames, or as its SQL, the count of root's objects as "roots", the
// count of the account's objects as "count", and the restore client as
// "client".
func steps(e env, db string) []string {
	names := stepNames(db)
	var out []string
	for _, c := range mysqlCalls(e) {
		sql := strings.TrimSpace(string(c.Stdin))
		switch {
		case !slices.Contains(c.Args, "--user=root"):
			out = append(out, "client")
		case strings.Contains(sql, "global_grants"):
			out = append(out, "roots")
		case strings.Contains(sql, "information_schema.views"):
			out = append(out, "count")
		case names[sql] != "":
			out = append(out, names[sql])
		default:
			out = append(out, sql)
		}
	}
	return out
}

// restoreClientCalls are the runs of the client that loads the dump.
func restoreClientCalls(e env) []sysexec.Call {
	return slices.DeleteFunc(mysqlCalls(e), func(c sysexec.Call) bool { return slices.Contains(c.Args, "--user=root") })
}

func restoreParams(part contract.BackupPart, db contract.DatabaseName, overwrite bool) *contract.BackupRestoreParams {
	return &contract.BackupRestoreParams{Plan: "nightly", Backup: restoreID, Part: part, Site: "shop", Database: db, Overwrite: overwrite}
}

func mysqlCalls(e env) []sysexec.Call {
	return slices.DeleteFunc(e.fake.Calls(), func(c sysexec.Call) bool { return c.Path != "/usr/bin/mysql" })
}

func spoolEmpty(t *testing.T, e env) {
	t.Helper()
	entries, _ := os.ReadDir(e.d.Paths.RestoreSpoolDir())
	if len(entries) != 0 {
		t.Errorf("the spool holds %d files after the restore", len(entries))
	}
}

func TestListOffersOnlyCompleteBackups(t *testing.T) {
	f := newRestore(t)
	older := contract.BackupID("20261121T033000Z")
	f.cat.objects["cat --include /*/manifest.json offsite:nightly"] = append(manifestJSON(t, restoreID, partInfo("db-s_shop_main", []byte("x"))),
		manifestJSON(t, older, partInfo("db-s_shop_main", []byte("y")))...)
	res, err := List(context.Background(), f.e.d, "nightly")
	if err != nil {
		t.Fatal(err)
	}
	if len(res.Backups) != 2 || res.Backups[0].Backup != older || res.Backups[1].Backup != restoreID || len(res.Backups[1].Parts) != 1 {
		t.Errorf("backups %+v, want both, oldest first", res.Backups)
	}
	// Only manifests are read: a backup without one never shows.
	if !slices.Equal(f.cat.calls[0], []string{"cat", "--include", "/*/manifest.json", "offsite:nightly"}) {
		t.Errorf("rclone %q", f.cat.calls[0])
	}
	delete(f.cat.objects, "cat --include /*/manifest.json offsite:nightly")
	if res, err := List(context.Background(), f.e.d, "nightly"); err != nil || res.Backups == nil || len(res.Backups) != 0 {
		t.Errorf("a plan without a folder: %+v, %v; want an empty list", res, err)
	}
	var ae *contract.AgentError
	if _, err := List(context.Background(), f.e.d, "gone"); !errors.As(err, &ae) || ae.Code != contract.ErrNotFound {
		t.Errorf("a missing plan: %v", err)
	}
}

// More backups than fit in an answer: the newest are listed, and the log
// says how many aren't.
func TestListKeepsTheNewestBackupsThatFit(t *testing.T) {
	f := newRestore(t)
	var logs []string
	f.e.d.Logf = func(format string, a ...any) { logs = append(logs, fmt.Sprintf(format, a...)) }
	start := time.Date(2026, 1, 1, 3, 30, 0, 0, time.UTC)
	var manifests []byte
	var ids []contract.BackupID
	for i := range 60 {
		ids = append(ids, contract.BackupID(start.AddDate(0, 0, i).Format(idLayout)))
		manifests = append(manifests, manifestJSON(t, ids[i], bigParts()...)...)
	}
	f.cat.objects["cat --include /*/manifest.json offsite:nightly"] = manifests
	res, err := List(context.Background(), f.e.d, "nightly")
	if err != nil {
		t.Fatal(err)
	}
	b, err := json.Marshal(res)
	if err != nil {
		t.Fatal(err)
	}
	if len(b) > maxReply-64<<10 {
		t.Errorf("an answer of %d bytes", len(b))
	}
	n := len(res.Backups)
	if n == 0 || n == 60 || res.Backups[n-1].Backup != ids[59] || res.Backups[0].Backup != ids[60-n] {
		t.Fatalf("%d backups, not the newest ones", n)
	}
	if want := fmt.Sprintf("the %d older backups", 60-n); len(logs) != 1 || !strings.Contains(logs[0], want) {
		t.Errorf("log %q, want %q", logs, want)
	}
}

// setDump replaces the backup's database part with dump, as it is on the
// destination, and the manifest with one that matches it.
func (f *restoreFixture) setDump(t *testing.T, dump []byte) {
	t.Helper()
	dir := "cat offsite:nightly/" + string(restoreID) + "/"
	f.cat.objects[dir+"db-s_shop_main.sql.gz"] = dump
	f.cat.objects[dir+"manifest.json"] = manifestJSON(t, restoreID, partInfo("db-s_shop_main", dump), partInfo("files-shop", f.cat.objects[dir+"files-shop.tar.gz"]))
}

func TestRestoreDatabaseIntoNewDatabase(t *testing.T) {
	f := newRestore(t, mysqlRestore("s_shop_copy", 0))
	res, err := Restore(context.Background(), f.e.d, f.re, restoreParams("db-s_shop_main", "s_shop_copy", false))
	if err != nil {
		t.Fatal(err)
	}
	if res.Database != "s_shop_copy" || res.Part != "db-s_shop_main" || res.Site != "shop" {
		t.Errorf("result %+v", res)
	}
	if !slices.Equal(f.checked, []contract.DatabaseName{"s_shop_copy"}) || !slices.Equal(f.created, f.checked) || len(f.dropped) != 0 {
		t.Errorf("checked %v, created %v, dropped %v", f.checked, f.created, f.dropped)
	}
	if calls := restoreClientCalls(f.e); len(calls) != 1 || string(calls[0].Stdin) != goodDump {
		t.Errorf("the client got %d runs, stdin %q", len(calls), calls)
	}
	// The old restore account goes before the database is made. The
	// database's definer account is made afresh with only the database's grant
	// before the client runs, then locked, and dropped as it owns nothing.
	if !slices.Equal(f.stepsAtCreate, []string{"old"}) {
		t.Errorf("before the create: %q", f.stepsAtCreate)
	}
	want := []string{"old", "drop", "create", "grant", "client", "lock", "count", "drop"}
	if got := steps(f.e, "s_shop_copy"); !slices.Equal(got, want) {
		t.Errorf("steps:\n got %q\nwant %q", got, want)
	}
	spoolEmpty(t, f.e)
}

// An account that owns objects after the restore stays, locked, and the log
// says what it owns.
func TestRestoreKeepsTheAccountThatOwnsObjects(t *testing.T) {
	f := newRestore(t, append(countAfter(5, "4\t1"), mysqlRestore("s_shop_copy", 0))...)
	if _, err := Restore(context.Background(), f.e.d, f.re, restoreParams("db-s_shop_main", "s_shop_copy", false)); err != nil {
		t.Fatal(err)
	}
	if got, want := steps(f.e, "s_shop_copy"), []string{"old", "drop", "create", "grant", "client", "lock", "count"}; !slices.Equal(got, want) {
		t.Errorf("steps:\n got %q\nwant %q", got, want)
	}
	for _, want := range []string{mysql.DefinerUser("s_shop_copy"), "4 ", "1 event"} {
		if !strings.Contains(f.e.logs.String(), want) {
			t.Errorf("the log lacks %q:\n%s", want, f.e.logs)
		}
	}
}

// An overwritten database stays whether the load passed or failed, and the
// account that owns objects in it stays, locked.
func TestOverwriteKeepsTheAccountThatOwnsObjects(t *testing.T) {
	for name, exit := range map[string]int{"loaded": 0, "failed": 1} {
		t.Run(name, func(t *testing.T) {
			f := newRestore(t, noRootObjects(append(countAfter(5, "2\t0"), mysqlRestore("s_shop_main", exit))...)...)
			_, err := Restore(context.Background(), f.e.d, f.re, restoreParams("db-s_shop_main", "s_shop_main", true))
			if exit == 0 && err != nil {
				t.Fatal(err)
			}
			if exit != 0 && (err == nil || !strings.Contains(err.Error(), "may hold part of the backup") || !strings.Contains(err.Error(), "1064")) {
				t.Fatalf("err = %v", err)
			}
			if len(f.dropped) != 0 || len(f.created) != 0 {
				t.Errorf("an overwrite created %v, dropped %v", f.created, f.dropped)
			}
			if got, want := steps(f.e, "s_shop_main"), []string{"roots", "old", "drop", "create", "grant", "client", "lock", "count"}; !slices.Equal(got, want) {
				t.Errorf("steps:\n got %q\nwant %q", got, want)
			}
			if !strings.Contains(f.e.logs.String(), mysql.DefinerUser("s_shop_main")) {
				t.Errorf("the log doesn't name the account:\n%s", f.e.logs)
			}
		})
	}
}

// A restore into a new database that MySQL rejects halfway drops that
// database, and its account with it, so nothing stays.
func TestFailedRestoreDropsNewDatabase(t *testing.T) {
	for name, tc := range map[string]struct {
		scripts  []sysexec.Script
		mysqlErr string
		want     []string
	}{
		"load fails": {[]sysexec.Script{mysqlRestore("s_shop_copy", 1)}, "1064", []string{"old", "drop", "create", "grant", "client"}},
		// A failed create or grant of the definer account runs no client.
		"account fails": {[]sysexec.Script{rootSQL(""), rootSQL(""), rootSQLFails()}, "1396", []string{"old", "drop", "create"}},
	} {
		t.Run(name, func(t *testing.T) {
			f := newRestore(t, tc.scripts...)
			_, err := Restore(context.Background(), f.e.d, f.re, restoreParams("db-s_shop_main", "s_shop_copy", false))
			if err == nil || !strings.Contains(err.Error(), tc.mysqlErr) || !strings.Contains(err.Error(), "nothing was kept") {
				t.Fatalf("err = %v, want MySQL's error", err)
			}
			if !slices.Equal(f.dropped, []contract.DatabaseName{"s_shop_copy"}) {
				t.Errorf("dropped %v, want the new database", f.dropped)
			}
			if got := steps(f.e, "s_shop_copy"); !slices.Equal(got, tc.want) {
				t.Errorf("steps:\n got %q\nwant %q", got, tc.want)
			}
		})
	}
}

// When the new database can't be dropped again either, it stays, and so
// its definer account is made again and settled as for a kept database:
// db.drop's drop can have taken the account before it failed.
func TestFailedRestoreWhoseDropFailsLocksTheAccount(t *testing.T) {
	f := newRestore(t, mysqlRestore("s_shop_copy", 1))
	f.re.Drop = func(ctx context.Context, db contract.DatabaseName) error {
		mysql.Exec(ctx, f.e.d, mysql.DropDefinerUser(db))
		return errors.New("drop database: MySQL went away")
	}
	_, err := Restore(context.Background(), f.e.d, f.re, restoreParams("db-s_shop_main", "s_shop_copy", false))
	if err == nil || !strings.Contains(err.Error(), "1064") || !strings.Contains(err.Error(), "MySQL went away") {
		t.Fatalf("err = %v, want both failures", err)
	}
	if got, want := steps(f.e, "s_shop_copy"), []string{"old", "drop", "create", "grant", "client", "drop", "drop", "create", "grant", "lock", "count", "drop"}; !slices.Equal(got, want) {
		t.Errorf("steps:\n got %q\nwant %q", got, want)
	}
}

// A failed lock or count leaves the account as it is and doesn't fail the
// restore: only OS root can log in as it, and the next restore or the
// database's drop cleans up.
func TestRestoreSurvivesAFailedLockOrCount(t *testing.T) {
	for name, okBefore := range map[string]int{"lock": 4, "count": 5} {
		t.Run(name, func(t *testing.T) {
			f := newRestore(t, append(countAfter(okBefore-1, ""), rootSQLFails(), mysqlRestore("s_shop_copy", 0))...)
			if _, err := Restore(context.Background(), f.e.d, f.re, restoreParams("db-s_shop_main", "s_shop_copy", false)); err != nil {
				t.Fatal(err)
			}
			all := []string{"old", "drop", "create", "grant", "client", "lock", "count"}
			if got, want := steps(f.e, "s_shop_copy"), all[:slices.Index(all, name)+1]; !slices.Equal(got, want) {
				t.Errorf("steps:\n got %q\nwant %q", got, want)
			}
			if !strings.Contains(f.e.logs.String(), mysql.DefinerUser("s_shop_copy")) {
				t.Errorf("the log doesn't name the account:\n%s", f.e.logs)
			}
		})
	}
}

// When the account can't be made for an overwrite, no client runs, and the
// account is made again before it is settled: objects from an earlier
// restore work only while it exists with its grant. If that fails too, the
// error says so.
func TestOverwriteMakesTheAccountAgainWhenItsCreateFails(t *testing.T) {
	for name, tc := range map[string]struct {
		scripts []sysexec.Script
		want    []string
	}{
		"once": {[]sysexec.Script{rootSQL(""), rootSQL(""), rootSQLFails()},
			[]string{"roots", "old", "drop", "create", "drop", "create", "grant", "lock", "count", "drop"}},
		"twice": {[]sysexec.Script{rootSQL(""), rootSQL(""), rootSQLFails(), rootSQL(""), rootSQLFails()},
			[]string{"roots", "old", "drop", "create", "drop", "create", "lock", "count", "drop"}},
	} {
		t.Run(name, func(t *testing.T) {
			f := newRestore(t, noRootObjects(tc.scripts...)...)
			_, err := Restore(context.Background(), f.e.d, f.re, restoreParams("db-s_shop_main", "s_shop_main", true))
			if err == nil || !strings.Contains(err.Error(), "1396") {
				t.Fatalf("err = %v, want MySQL's error", err)
			}
			const broken = "objects from an earlier restore don't work until the restore is run again"
			if strings.Contains(err.Error(), broken) != (name == "twice") {
				t.Errorf("err = %v", err)
			}
			if got := steps(f.e, "s_shop_main"); !slices.Equal(got, tc.want) {
				t.Errorf("steps:\n got %q\nwant %q", got, tc.want)
			}
		})
	}
}

// A job stopped while the account is being made over an existing database
// still makes it, grants it and settles it: until then, objects from an
// earlier restore don't work.
func TestOverwriteStoppedWhileTheAccountIsMadeFinishesIt(t *testing.T) {
	f := newRestore(t, noRootObjects(mysqlRestore("s_shop_main", 0))...)
	ctx, cancel := context.WithCancel(context.Background())
	defer cancel()
	names := stepNames("s_shop_main")
	var ran []string
	f.e.d.Run = runnerFunc(func(rctx context.Context, c sysexec.Cmd) (sysexec.Result, error) {
		in, _ := io.ReadAll(c.Stdin)
		c.Stdin = bytes.NewReader(in)
		name := names[strings.TrimSpace(string(in))]
		if !slices.Contains(c.Args, "--user=root") {
			name = "client"
		} else if strings.Contains(string(in), "global_grants") {
			name = "roots"
		} else if strings.Contains(string(in), "information_schema.views") {
			name = "count"
		}
		if name == "drop" {
			cancel()
		}
		ran = append(ran, name)
		if rctx.Err() != nil {
			if name != "client" {
				t.Errorf("%s ran under a cancelled context", name)
			}
			return sysexec.Result{}, rctx.Err()
		}
		return f.e.fake.Run(rctx, c)
	})
	if _, err := Restore(ctx, f.e.d, f.re, restoreParams("db-s_shop_main", "s_shop_main", true)); err == nil {
		t.Fatal("a stopped job passed")
	}
	for _, want := range []string{"create", "grant", "lock", "count"} {
		if !slices.Contains(ran, want) {
			t.Errorf("%s didn't run: %q", want, ran)
		}
	}
}

// A part that isn't gzip fails before any MySQL statement runs, so there is
// nothing to undo.
func TestRestoreOfADumpThatIsNotGzipChangesNothing(t *testing.T) {
	for _, overwrite := range []bool{false, true} {
		f := newRestore(t, noRootObjects()...)
		f.setDump(t, []byte("-- MySQL dump, not compressed\n"))
		db := map[bool]contract.DatabaseName{false: "s_shop_copy", true: "s_shop_main"}[overwrite]
		if _, err := Restore(context.Background(), f.e.d, f.re, restoreParams("db-s_shop_main", db, overwrite)); err == nil {
			t.Errorf("overwrite %v: restored", overwrite)
		}
		want := map[bool][]string{false: nil, true: {"roots"}}[overwrite]
		if got := steps(f.e, string(db)); !slices.Equal(got, want) || len(f.created) != 0 {
			t.Errorf("overwrite %v: MySQL steps %q, created %v", overwrite, got, f.created)
		}
	}
}

// A stopped MySQL is a conflict, as db.create answers it, before anything
// is made.
func TestRestoreWithMySQLDownIsConflict(t *testing.T) {
	down := rootSQL("")
	down.Result = sysexec.Result{ExitCode: 1, Stderr: []byte("ERROR 2002 (HY000): Can't connect to local MySQL server through socket")}
	f := newRestore(t, down)
	var ae *contract.AgentError
	if _, err := Restore(context.Background(), f.e.d, f.re, restoreParams("db-s_shop_main", "s_shop_copy", false)); !errors.As(err, &ae) || ae.Code != contract.ErrConflict {
		t.Fatalf("err = %v, want conflict", err)
	}
	if len(f.created) != 0 || len(restoreClientCalls(f.e)) != 0 {
		t.Errorf("created %v, %d client runs", f.created, len(restoreClientCalls(f.e)))
	}
	// An overwrite finds it down in its count of root's objects, before the
	// download.
	f = newRestore(t, down)
	if _, err := Restore(context.Background(), f.e.d, f.re, restoreParams("db-s_shop_main", "s_shop_main", true)); !errors.As(err, &ae) || ae.Code != contract.ErrConflict || !strings.Contains(ae.Message, "MySQL isn't running") {
		t.Fatalf("overwrite: err = %v, want conflict", err)
	}
	if got := steps(f.e, "s_shop_main"); !slices.Equal(got, []string{"roots"}) || len(f.cat.calls) != 0 {
		t.Errorf("overwrite: steps %q, %d downloads", got, len(f.cat.calls))
	}
}

// An overwrite can't replace views, routines or events whose definer holds
// SYSTEM_USER, such as MySQL's root, so it is refused before the download
// (spec D6).
func TestOverwriteOfRootsObjectsIsRefused(t *testing.T) {
	f := newRestore(t, rootSQL("2"))
	_, err := Restore(context.Background(), f.e.d, f.re, restoreParams("db-s_shop_main", "s_shop_main", true))
	var ae *contract.AgentError
	if !errors.As(err, &ae) || ae.Code != contract.ErrConflict {
		t.Fatalf("err = %v, want conflict", err)
	}
	for _, want := range []string{"2 ", "s_shop_main", "restore into a new name", "drop them as root"} {
		if !strings.Contains(ae.Message, want) {
			t.Errorf("the message lacks %q: %s", want, ae.Message)
		}
	}
	if got := steps(f.e, "s_shop_main"); !slices.Equal(got, []string{"roots"}) || len(f.cat.calls) != 0 {
		t.Errorf("steps %q, %d downloads; want only the count", got, len(f.cat.calls))
	}
}

// MySQL's refusals of what the account may not do are explained: an object
// that reaches another database, and a definer the restore couldn't
// remove. The new database is dropped, so nothing is kept.
func TestRestoreExplainsRefusals(t *testing.T) {
	for stderr, want := range map[string]string{
		"ERROR 1142 (42000) at line 40: SELECT command denied to user 'x'@'localhost' for table 't'":                                            "reaches outside the database",
		"ERROR 1143 (42000) at line 40: SELECT command denied to user 'x'@'localhost' for column 'a' in table 't'":                              "reaches outside the database",
		"ERROR 1044 (42000) at line 40: Access denied for user 'x'@'localhost' to database 's_shop_main'":                                       "reaches outside the database",
		"ERROR 1227 (42000) at line 40: Access denied; you need (at least one of) the SUPER or SET_ANY_DEFINER privilege(s) for this operation": "defined by another MySQL account",
	} {
		f := newRestore(t, mysqlRestoreErr("s_shop_copy", 1, stderr))
		_, err := Restore(context.Background(), f.e.d, f.re, restoreParams("db-s_shop_main", "s_shop_copy", false))
		if err == nil || !strings.Contains(err.Error(), want) || !strings.Contains(err.Error(), stderr[:20]) || !strings.Contains(err.Error(), "nothing was kept") {
			t.Errorf("%s: err = %v", stderr[:10], err)
		}
		var ae *contract.AgentError
		if errors.As(err, &ae) {
			t.Errorf("an AgentError (%s); a failed restore stays internal", ae.Code)
		}
		if !slices.Equal(f.dropped, []contract.DatabaseName{"s_shop_copy"}) {
			t.Errorf("dropped %v, want the new database", f.dropped)
		}
	}
}

// The dump reaches the client without its definers.
func TestRestoreRemovesDefinersFromTheDump(t *testing.T) {
	f := newRestore(t, mysqlRestore("s_shop_copy", 0))
	f.setDump(t, gz(t, []byte("DELIMITER ;;\nCREATE DEFINER=`s_shop`@`localhost` PROCEDURE p() SELECT 1 ;;\nDELIMITER ;\n")))
	if _, err := Restore(context.Background(), f.e.d, f.re, restoreParams("db-s_shop_main", "s_shop_copy", false)); err != nil {
		t.Fatal(err)
	}
	if calls := restoreClientCalls(f.e); len(calls) != 1 || bytes.Contains(calls[0].Stdin, []byte("DEFINER")) {
		t.Errorf("the client got %q", calls)
	}
}

// A database that exists is overwritten only with the flag, and only one
// the site lists.
func TestRestoreOverwriteNeedsFlag(t *testing.T) {
	f := newRestore(t)
	var ae *contract.AgentError
	if _, err := Restore(context.Background(), f.e.d, f.re, restoreParams("db-s_shop_main", "s_shop_main", false)); !errors.As(err, &ae) || ae.Code != contract.ErrConflict {
		t.Errorf("into an existing database without overwrite: %v, want conflict", err)
	}
	if _, err := Restore(context.Background(), f.e.d, f.re, restoreParams("db-s_shop_main", "s_shop_none", true)); !errors.As(err, &ae) || ae.Code != contract.ErrNotFound {
		t.Errorf("overwriting a database the site doesn't list: %v, want not_found", err)
	}
	if len(mysqlCalls(f.e)) != 0 || len(f.cat.calls) != 0 {
		t.Error("a refused restore ran mysql or downloaded")
	}
}

// The part's hash is checked against the manifest before anything is
// written to MySQL or a home (R05-D10).
func TestRestoreHashMismatchWritesNothing(t *testing.T) {
	f := newRestore(t, mysqlRestore("s_shop_copy", 0))
	dir := "cat offsite:nightly/" + string(restoreID) + "/"
	f.cat.objects[dir+"db-s_shop_main.sql.gz"] = gz(t, []byte(goodDump+"-- tampered\n"))
	f.cat.objects[dir+"files-shop.tar.gz"] = append(f.cat.objects[dir+"files-shop.tar.gz"], 0)
	if _, err := Restore(context.Background(), f.e.d, f.re, restoreParams("db-s_shop_main", "s_shop_copy", false)); err == nil || !strings.Contains(err.Error(), "SHA-256") {
		t.Errorf("database: err = %v, want the hash mismatch", err)
	}
	if _, err := Restore(context.Background(), f.e.d, f.re, restoreParams("files-shop", "", false)); err == nil || !strings.Contains(err.Error(), "SHA-256") {
		t.Errorf("files: err = %v, want the hash mismatch", err)
	}
	if len(mysqlCalls(f.e)) != 0 || len(f.created) != 0 || len(f.h.mkdirs) != 0 || f.h.extracted != nil {
		t.Errorf("mysql %d, created %v, mkdir %v, extracted %v; want nothing", len(mysqlCalls(f.e)), f.created, f.h.mkdirs, f.h.extracted != nil)
	}
	spoolEmpty(t, f.e)
}

func tarEntries(t *testing.T, b []byte) map[string]string {
	t.Helper()
	zr, err := gzip.NewReader(bytes.NewReader(b))
	if err != nil {
		t.Fatal(err)
	}
	tr := tar.NewReader(zr)
	out := map[string]string{}
	for {
		h, err := tr.Next()
		if err == io.EOF {
			return out
		}
		if err != nil {
			t.Fatal(err)
		}
		body, _ := io.ReadAll(tr)
		out[h.Name] = h.Linkname + string(body)
	}
}

// Files go into restores/<backup> through the helper's extract-tar, never
// over the live site (OQ6). Links extract-tar refuses are left out and
// named, so the rest still restores.
func TestRestoreFilesIntoRestoreFolderThroughHelper(t *testing.T) {
	f := newRestore(t)
	res, err := Restore(context.Background(), f.e.d, f.re, restoreParams("files-shop", "", false))
	if err != nil {
		t.Fatal(err)
	}
	if res.Folder != "/home/s_shop/restores/"+string(restoreID) || res.Part != "files-shop" {
		t.Errorf("result %+v", res)
	}
	want := []string{"site/releases/initial/public-storage", "site/releases/initial/through", "site/releases/initial/up"}
	if !slices.Equal(res.SkippedLinks, want) {
		t.Errorf("skipped %q, want %q", res.SkippedLinks, want)
	}
	if !slices.Equal(f.h.mkdirs, []string{"restores"}) || f.h.extractDest != "restores/"+string(restoreID) || f.h.extractAs != "s_shop" {
		t.Errorf("mkdir %q, extracted into %q as %s", f.h.mkdirs, f.h.extractDest, f.h.extractAs)
	}
	got := tarEntries(t, f.h.extracted)
	for name, want := range map[string]string{
		"site/shared/.env": "APP_KEY=x\n", "site/releases/initial/index.html": "<h1>shop</h1>\n",
		"site/releases/initial/.env": "../../shared/.env", "site/releases/initial/storage": "../../shared/storage",
	} {
		if got[name] != want {
			t.Errorf("%s = %q, want %q", name, got[name], want)
		}
	}
	for _, name := range want {
		if _, ok := got[name]; ok {
			t.Errorf("%s reached extract-tar", name)
		}
	}
	if !strings.Contains(f.e.logs.String(), "site/releases/initial/up") {
		t.Error("the log doesn't name the skipped links")
	}
	spoolEmpty(t, f.e)

	// A folder already there is never written into.
	f.h.stats = map[string]helper.FileInfo{"restores/" + string(restoreID): {Mode: fs.ModeDir | 0o700}}
	var ae *contract.AgentError
	if _, err := Restore(context.Background(), f.e.d, f.re, restoreParams("files-shop", "", false)); !errors.As(err, &ae) || ae.Code != contract.ErrConflict {
		t.Errorf("into an existing folder: %v, want conflict", err)
	}
	// A failed extract leaves no half-made folder behind.
	f.h.stats, f.h.extractErr = nil, errors.New("as-user extract-tar as s_shop: no space left on device")
	if _, err := Restore(t.Context(), f.e.d, f.re, restoreParams("files-shop", "", false)); err == nil {
		t.Fatal("a failed extract passed")
	}
	if !slices.Contains(f.h.removed, "restores/"+string(restoreID)) || len(f.h.endless) > 0 {
		t.Errorf("removed %q, want the half-made folder; without a deadline: %q", f.h.removed, f.h.endless)
	}
}

// Links with names as long as a path can be don't make the result longer
// than the panel's client reads, whatever they are made of.
func TestRestoreCutsLongSkippedLinkNames(t *testing.T) {
	for name, letter := range map[string]string{"letters": "x", "characters JSON escapes": "<"} {
		t.Run(name, func(t *testing.T) {
			f := newRestore(t)
			var b bytes.Buffer
			tw := tar.NewWriter(&b)
			for i := range contract.MaxSkippedLinks {
				long := fmt.Sprintf("site/shared/%03d", i) + strings.Repeat("/"+strings.Repeat(letter, 200), 60)
				if err := tw.WriteHeader(&tar.Header{Name: long, Typeflag: tar.TypeSymlink, Linkname: "/etc", Mode: 0o777}); err != nil {
					t.Fatal(err)
				}
			}
			if err := tw.Close(); err != nil {
				t.Fatal(err)
			}
			files := gz(t, b.Bytes())
			dir := "cat offsite:nightly/" + string(restoreID) + "/"
			f.cat.objects[dir+"files-shop.tar.gz"] = files
			f.cat.objects[dir+"manifest.json"] = manifestJSON(t, restoreID, partInfo("files-shop", files))

			res, err := Restore(context.Background(), f.e.d, f.re, restoreParams("files-shop", "", false))
			if err != nil {
				t.Fatal(err)
			}
			out, err := json.Marshal(res)
			if err != nil {
				t.Fatal(err)
			}
			if len(out) > maxReply-64<<10 {
				t.Errorf("a result of %d bytes", len(out))
			}
			if len(res.SkippedLinks) != contract.MaxSkippedLinks || !strings.HasPrefix(res.SkippedLinks[7], "site/shared/007/") || !strings.HasSuffix(res.SkippedLinks[7], "…") {
				t.Errorf("%d links, one of them %.40q", len(res.SkippedLinks), res.SkippedLinks[7])
			}
			if !strings.Contains(f.e.logs.String(), strings.Repeat("/"+strings.Repeat(letter, 200), 60)) {
				t.Error("the log doesn't hold a whole name")
			}
		})
	}
}

// A database part restores only into the site whose database it was: a
// part of another site's would hand that site's data over.
func TestRestoreOtherSitesPartRefused(t *testing.T) {
	f := newRestore(t)
	dir := "offsite:nightly/" + string(restoreID) + "/"
	f.cat.objects["cat "+dir+"db-s_blog_main.sql.gz"] = gz(t, []byte(goodDump))
	_, err := Restore(context.Background(), f.e.d, f.re, restoreParams("db-s_blog_main", "s_shop_copy", false))
	var ae *contract.AgentError
	if !errors.As(err, &ae) || ae.Code != contract.ErrConflict || !strings.Contains(ae.Message, "blog") {
		t.Errorf("err = %v, want conflict naming blog", err)
	}
	if len(f.cat.calls) != 0 || len(f.created) != 0 {
		t.Error("a refused restore downloaded or created")
	}
	other := &contract.BackupRestoreParams{Plan: "nightly", Backup: restoreID, Part: "files-blog", Site: "shop"}
	if err := other.Validate(); err == nil {
		t.Error("another site's files part passed validation")
	}
}

// The parts that passed in a run with a failed one are restored like any
// other backup's, and asking for the failed one says it isn't there.
func TestRestoreFromARunWithAFailedPart(t *testing.T) {
	f := newRestore(t, rootSQL("0"), dumpScript(goodDump, 0))
	plan := nightlyPlan()
	plan.Sites = []contract.SiteName{"blog", "shop"}
	if err := savePlans(f.e.d.Paths, []contract.BackupPlanParams{*plan}); err != nil {
		t.Fatal(err)
	}
	h := &fakeHelper{data: string(siteTar(t)), stats: map[string]helper.FileInfo{"site/current": {Mode: fs.ModeSymlink | 0o777, Target: "releases/initial"}}}
	run := RunEnv{Helper: failingSites{h, []string{"s_blog"}}, Lookup: f.re.Lookup, LogGID: -1}
	if _, err := RunPlan(context.Background(), f.e.d, run, "nightly", contract.TriggerTimer); err == nil {
		t.Fatal("the run passed")
	}
	clear(f.cat.objects)
	for i, c := range f.e.rclone.calls {
		if c[0] == "rcat" {
			f.cat.objects["cat "+c[1]] = []byte(f.e.rclone.stdins[i])
		}
	}
	p := restoreParams("files-shop", "", false)
	p.Backup = runID
	res, err := Restore(context.Background(), f.e.d, f.re, p)
	if err != nil || res.Folder != "/home/s_shop/restores/"+string(runID) || len(f.h.extracted) == 0 {
		t.Errorf("restore = %+v, %v", res, err)
	}
	p.Part, p.Site = "files-blog", "blog"
	if _, err := Restore(context.Background(), f.e.d, f.re, p); agentCode(err) != contract.ErrNotFound || !strings.Contains(err.Error(), "has no part files-blog") {
		t.Errorf("restore of the failed part = %v", err)
	}
}
