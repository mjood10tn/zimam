//go:build roottest

package backup

import (
	"bytes"
	"compress/gzip"
	"context"
	"os"
	"os/exec"
	"strings"
	"testing"
	"time"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/mysql"
	"github.com/mjood10tn/zimam/agent/internal/paths"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
)

// These tests make databases and accounts in the MySQL of the machine they
// run on (installing MySQL first if needed), so they run only where that is
// wanted: a throwaway container, with ZIMAM_ROOTTEST_MYSQL=1, as
// go test -tags roottest ./internal/backup.

// rootTestDeps skips the test unless it may install MySQL here, and
// installs it.
func rootTestDeps(t *testing.T) sysexec.Deps {
	t.Helper()
	if os.Getenv("ZIMAM_ROOTTEST_MYSQL") != "1" {
		t.Skip("set ZIMAM_ROOTTEST_MYSQL=1 to install MySQL on this machine")
	}
	if os.Geteuid() != 0 {
		t.Fatal("the roottest tests need root")
	}
	d := sysexec.Deps{Paths: paths.Paths{}, Run: sysexec.ExecRunner{}, Logf: t.Logf, Now: time.Now}
	if _, err := mysql.Install(context.Background(), d); err != nil {
		t.Fatalf("Install: %v", err)
	}
	return d
}

// runMySQL runs SQL with the client and extra arguments, and returns what
// it printed, errors included.
func runMySQL(sql string, env []string, args ...string) (string, error) {
	cmd := exec.Command("/usr/bin/mysql", append(args, "--batch", "--skip-column-names", "--execute="+sql)...)
	cmd.Env = append(os.Environ(), env...)
	out, err := cmd.CombinedOutput()
	return strings.TrimSpace(string(out)), err
}

// asRoot runs SQL as MySQL's root and returns what the client printed.
func asRoot(t *testing.T, sql string) string {
	t.Helper()
	out, err := runMySQL(sql, nil, "--protocol=socket", "--user=root")
	if err != nil {
		t.Fatalf("%s: %v: %s", sql, err, out)
	}
	return out
}

// grantState is everything the accounts hold, to compare before and after.
func grantState(t *testing.T) string {
	t.Helper()
	return asRoot(t, "SELECT * FROM mysql.user ORDER BY User, Host; SELECT * FROM mysql.db ORDER BY User, Host, Db; "+
		"SELECT * FROM mysql.tables_priv ORDER BY User, Host, Db; SELECT * FROM mysql.procs_priv ORDER BY User, Host, Db; "+
		"SELECT * FROM mysql.global_grants ORDER BY USER, HOST, PRIV;")
}

// rootRestoreEnv makes and drops a new database as db.create and db.drop
// do, the database's definer account included.
func rootRestoreEnv(d sysexec.Deps) RestoreEnv {
	return RestoreEnv{
		Create: func(ctx context.Context, db contract.DatabaseName) error {
			_, err := mysql.Exec(ctx, d, mysql.CreateDatabase(db))
			return err
		},
		Drop: func(ctx context.Context, db contract.DatabaseName) error {
			_, err := mysql.Exec(ctx, d, mysql.DropDefinerUser(db), mysql.DropDatabase(db))
			return err
		},
	}
}

func gzipped(dump string) *bytes.Buffer {
	var b bytes.Buffer
	zw := gzip.NewWriter(&b)
	zw.Write([]byte(dump))
	zw.Close()
	return &b
}

// realDump is the agent's own mysqldump of db.
func realDump(t *testing.T, db string) string {
	t.Helper()
	out, err := exec.Command("/usr/bin/mysqldump", append(dumpArgs[:len(dumpArgs):len(dumpArgs)], db)...).Output()
	if err != nil {
		t.Fatal(err)
	}
	return string(out)
}

const definerAccountsLeft = "SELECT COUNT(*) FROM mysql.user WHERE User LIKE 'zimam\\_d\\_%';"

// A dump loads as the database's definer account with the client's commands off.
// What a dump may not do is refused, a refused restore keeps nothing, and
// the account is gone afterwards unless it owns objects.
func TestRestoreAgainstRealMySQL(t *testing.T) {
	d := rootTestDeps(t)
	ctx := context.Background()
	const target, other = "s_rt_copy", "s_rt_other"
	env := rootRestoreEnv(d)
	cleanup := func() {
		mysql.Exec(ctx, d, mysql.DropRestoreUser("rt"), mysql.DropDefinerUser(target), mysql.DropDatabase(target), mysql.DropDatabase(other))
		os.Remove("/tmp/zimam-rt-shell")
	}
	cleanup()
	t.Cleanup(cleanup)
	asRoot(t, "CREATE DATABASE "+other+"; CREATE TABLE "+other+".t (x INT); INSERT INTO "+other+".t VALUES (1);")
	otherBefore, grantsBefore := asRoot(t, "CHECKSUM TABLE "+other+".t;"), grantState(t)

	params := &contract.BackupRestoreParams{Plan: "nightly", Backup: restoreID, Part: "db-s_rt_main", Site: "rt", Database: target}
	restore := func(dump string) error { return restoreDatabase(ctx, d, env, gzipped(dump), params) }
	exists := func() bool {
		return asRoot(t, "SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name = '"+target+"';") == "1"
	}
	dropTarget := func() {
		t.Helper()
		if err := env.Drop(ctx, target); err != nil {
			t.Fatal(err)
		}
	}

	// A dump in mysqldump's form with a view, a trigger and a procedure
	// under DELIMITER and no definer: the whole dump loads (DELIMITER
	// works), and the database's definer account becomes their definer.
	own := "CREATE TABLE t (x INT);\nINSERT INTO t VALUES (1), (2);\n" +
		"/*!50001 CREATE VIEW v AS SELECT x FROM t */;\n" +
		"DELIMITER ;;\n/*!50003 CREATE*/ /*!50003 TRIGGER tr BEFORE INSERT ON t FOR EACH ROW SET NEW.x = NEW.x + 1 */;;\n" +
		"CREATE PROCEDURE p() BEGIN SELECT 1; SELECT 2; END ;;\nDELIMITER ;\n" +
		"-- Dump completed\n"
	if err := restore(own); err != nil {
		t.Fatalf("objects the account defines: %v", err)
	}
	if got := asRoot(t, "SELECT COUNT(*) FROM information_schema.routines WHERE routine_schema = '"+target+"' AND definer = '"+mysql.DefinerUser(target)+"@localhost';"); got != "1" {
		t.Errorf("the procedure's definer: %s", got)
	}
	dropTarget()
	if err := restore("CREATE TABLE t (x INT);\nINSERT INTO t VALUES (1), (2);\n-- Dump completed\n"); err != nil {
		t.Fatalf("a plain dump: %v", err)
	}
	if got := asRoot(t, "SELECT SUM(x) FROM "+target+".t;"); got != "3" {
		t.Errorf("restored rows sum to %q, want 3", got)
	}
	dropTarget()

	for name, planted := range map[string]string{
		"shell command":        "\\! touch /tmp/zimam-rt-shell\n",
		"system command":       "system touch /tmp/zimam-rt-shell\n",
		"another database":     "INSERT INTO " + other + ".t VALUES (2);\n",
		"use another database": "USE " + other + ";\nINSERT INTO t VALUES (2);\n",
		"grant":                "GRANT ALL ON *.* TO '" + mysql.DefinerUser(target) + "'@'localhost';\n",
		"new account":          "CREATE USER 'rt_planted'@'localhost';\n",
		"account table":        "UPDATE mysql.user SET Super_priv = 'Y';\n",
		"root definer":         "CREATE DEFINER=`root`@`localhost` PROCEDURE p() SELECT 1;\n",
		"site definer":         "/*!50001 CREATE ALGORITHM=UNDEFINED */ /*!50013 DEFINER=`s_rt`@`localhost` SQL SECURITY DEFINER */ /*!50001 VIEW v AS SELECT 1 */;\n",
		"file write":           "SELECT 1 INTO OUTFILE '/tmp/zimam-rt-shell';\n",
		"local file read":      "CREATE TABLE f (x TEXT);\nLOAD DATA LOCAL INFILE '/etc/hostname' INTO TABLE f;\n",
		"global variable":      "SET GLOBAL local_infile = 1;\n",
		"source a file":        "source /etc/hostname\n",
	} {
		err := restore("CREATE TABLE t (x INT);\n" + planted + "-- Dump completed\n")
		if err == nil {
			t.Errorf("%s: restored", name)
		} else {
			t.Logf("%s: %v", name, err)
		}
		if exists() {
			t.Errorf("%s: the new database was kept", name)
		}
		if _, err := os.Stat("/tmp/zimam-rt-shell"); err == nil {
			t.Errorf("%s: a file was written", name)
		}
	}
	// An object that uses another database (spec D7): a view of it can't
	// be made, and the restore keeps nothing.
	if err := restore("CREATE TABLE t (x INT);\nCREATE VIEW v AS SELECT * FROM " + other + ".t;\n-- Dump completed\n"); err == nil || !strings.Contains(err.Error(), "reaches outside the database") {
		t.Errorf("a view of another database: %v", err)
	}
	if exists() {
		t.Error("the refused view kept the new database")
	}
	if got := asRoot(t, "CHECKSUM TABLE "+other+".t;"); got != otherBefore {
		t.Errorf("the other database changed: %q, was %q", got, otherBefore)
	}
	if got := grantState(t); got != grantsBefore {
		t.Errorf("the grant tables changed:\n%s\nwere\n%s", got, grantsBefore)
	}
	if got := asRoot(t, definerAccountsLeft); got != "0" {
		t.Errorf("a database's definer account is still there")
	}
	// A trigger that writes to another database is made, and the insert
	// that fires it fails, even as root: it runs as the account.
	if err := restore("CREATE TABLE t (x INT);\nDELIMITER ;;\n/*!50003 CREATE*/ /*!50017 DEFINER=`root`@`localhost`*/ /*!50003 TRIGGER tr AFTER INSERT ON t FOR EACH ROW INSERT INTO " +
		other + ".t VALUES (NEW.x) */;;\nDELIMITER ;\n-- Dump completed\n"); err != nil {
		t.Fatalf("a trigger that writes to another database: %v", err)
	}
	if out, err := runMySQL("INSERT INTO "+target+".t VALUES (7);", nil, "--protocol=socket", "--user=root"); err == nil || !strings.Contains(out, "ERROR 1142") {
		t.Errorf("the trigger's insert: %v: %s", err, out)
	}
	if got := asRoot(t, "CHECKSUM TABLE "+other+".t;"); got != otherBefore {
		t.Errorf("the other database changed: %q, was %q", got, otherBefore)
	}
	dropTarget()

	// A real mysqldump of tables only (utf8mb4 text, an index, a foreign key)
	// restores into a new database, and over the copy with overwrite.
	t.Cleanup(func() { mysql.Exec(ctx, d, mysql.DropDatabase("s_rt_main")) })
	asRoot(t, "DROP DATABASE IF EXISTS s_rt_main; CREATE DATABASE s_rt_main CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;"+
		"CREATE TABLE s_rt_main.a (id INT PRIMARY KEY, note VARCHAR(100), KEY (note));"+
		"CREATE TABLE s_rt_main.b (id INT PRIMARY KEY, a_id INT, FOREIGN KEY (a_id) REFERENCES s_rt_main.a (id));"+
		"INSERT INTO s_rt_main.a VALUES (1, 'زمام'), (2, 'emoji \U0001F600'), (3, 'plain');"+
		"INSERT INTO s_rt_main.b VALUES (1, 1), (2, 1), (3, 3);")
	tablesOnly := realDump(t, "s_rt_main")
	rows := func(db string) string {
		return asRoot(t, "SELECT (SELECT GROUP_CONCAT(note ORDER BY id) FROM "+db+".a), (SELECT COUNT(*) FROM "+db+".b);")
	}
	want := rows("s_rt_main")
	if err := restore(tablesOnly); err != nil {
		t.Fatalf("a real dump into a new database: %v", err)
	}
	if got := rows(target); got != want {
		t.Errorf("restored %q, want %q", got, want)
	}
	asRoot(t, "DELETE FROM "+target+".b; INSERT INTO "+target+".a VALUES (9, 'changed');")
	params.Overwrite = true
	if err := restore(tablesOnly); err != nil {
		t.Fatalf("a real dump over the copy: %v", err)
	}
	if got := rows(target); got != want {
		t.Errorf("overwritten %q, want %q", got, want)
	}
	// Over an existing database, objects the account defines load too.
	if err := restore(own); err != nil {
		t.Errorf("objects the account defines, over the copy: %v", err)
	}
	asRoot(t, "DROP TRIGGER "+target+".tr; DROP VIEW "+target+".v; DROP PROCEDURE "+target+".p; DROP TABLE "+target+".t;")

	// A real dump names its objects' definer (root here); the restore
	// removes it, so the database's definer account becomes the definer, over the
	// copy and into a new database.
	asRoot(t, "CREATE TABLE s_rt_main.c (x INT); INSERT INTO s_rt_main.c VALUES (5);"+
		"CREATE TRIGGER s_rt_main.tr BEFORE INSERT ON s_rt_main.a FOR EACH ROW SET NEW.note = NEW.note;")
	withTrigger := realDump(t, "s_rt_main")
	asRoot(t, "INSERT INTO "+target+".a VALUES (9, 'changed');")
	if err := restore(withTrigger); err != nil {
		t.Errorf("a dump with root's trigger over the copy: %v", err)
	}
	params.Overwrite = false
	dropTarget()
	if err := restore(withTrigger); err != nil {
		t.Errorf("a dump with root's trigger: %v", err)
	}
	if got := asRoot(t, "SELECT definer FROM information_schema.triggers WHERE trigger_schema = '"+target+"';"); got != mysql.DefinerUser(target)+"@localhost" {
		t.Errorf("the trigger's definer is %q", got)
	}
	dropTarget()
	if got := asRoot(t, definerAccountsLeft); got != "0" {
		t.Errorf("a database's definer account is still there after the drop")
	}
}

// A real dump with views, a trigger, routines and an event, some made by
// root and some by the site's user, restores into a new database and over
// it, and its objects work for the site's user.
func TestRestoredObjectsWorkAgainstRealMySQL(t *testing.T) {
	d := rootTestDeps(t)
	ctx := context.Background()
	const pw contract.ServicePassword = "Abcdefghijklmnopqrstuvwx-_0123456789"
	const mainDB, copyDB contract.DatabaseName = "s_rt_main", "s_rt_copy"
	env := rootRestoreEnv(d)
	cleanup := func() {
		mysql.Exec(ctx, d, mysql.DropDefinerUser(copyDB), mysql.DropDatabase(copyDB), mysql.DropDatabase(mainDB), mysql.DropUser("rt"))
	}
	cleanup()
	t.Cleanup(cleanup)
	if _, err := mysql.Exec(ctx, d, mysql.CreateUser("rt"), mysql.AlterUserPassword("rt", pw), mysql.CreateDatabase(mainDB),
		mysql.GrantAll("rt", mainDB), mysql.GrantAll("rt", copyDB)); err != nil {
		t.Fatal(err)
	}
	asSite := func(sql string) string {
		t.Helper()
		out, err := runMySQL(sql, []string{"MYSQL_PWD=" + string(pw)}, "--protocol=tcp", "--host=127.0.0.1", "--user=s_rt")
		if err != nil {
			t.Errorf("%s as s_rt: %v: %s", sql, err, out)
		}
		return out
	}
	asRoot(t, "USE s_rt_main; CREATE TABLE t (id INT AUTO_INCREMENT PRIMARY KEY, x INT); CREATE TABLE log (n INT);"+
		"INSERT INTO t (x) VALUES (1), (2);"+
		"CREATE SQL SECURITY DEFINER VIEW vd AS SELECT SUM(x) AS s FROM t;"+
		"CREATE TRIGGER tr AFTER INSERT ON t FOR EACH ROW INSERT INTO log VALUES (NEW.x);"+
		"CREATE EVENT ev ON SCHEDULE EVERY 1 HOUR DO DELETE FROM log WHERE n < 0;")
	asSite("USE s_rt_main; CREATE SQL SECURITY INVOKER VIEW vi AS SELECT COUNT(*) AS c FROM t;" +
		"CREATE PROCEDURE p() SELECT COUNT(*) FROM log;" +
		"SET SESSION sql_mode = CONCAT(@@sql_mode, ',ANSI_QUOTES'); CREATE FUNCTION f() RETURNS INT READS SQL DATA RETURN (SELECT SUM(x) FROM t);")
	dump := realDump(t, string(mainDB))
	if !strings.Contains(dump, `DEFINER="s_rt"@"127.0.0.1" FUNCTION`) {
		t.Errorf("the dump has no function definer in double quotes")
	}

	params := &contract.BackupRestoreParams{Plan: "nightly", Backup: restoreID, Part: "db-s_rt_main", Site: "rt", Database: copyDB}
	for i := range 3 {
		params.Overwrite = i > 0
		if err := restoreDatabase(ctx, d, env, gzipped(dump), params); err != nil {
			t.Fatalf("restore %d: %v", i+1, err)
		}
		if got := asSite("USE s_rt_copy; SELECT s FROM vd; SELECT c FROM vi;"); got != "3\n2" {
			t.Errorf("restore %d: the views give %q", i+1, got)
		}
		if got := asSite("USE s_rt_copy; INSERT INTO t (x) VALUES (5); SELECT COUNT(*) FROM log WHERE n = 5;"); got != "1" {
			t.Errorf("restore %d: the trigger logged %q", i+1, got)
		}
		if got := asSite("USE s_rt_copy; CALL p(); SELECT f();"); got != "1\n8" {
			t.Errorf("restore %d: the routines give %q", i+1, got)
		}
		if got := asRoot(t, "SELECT account_locked FROM mysql.user WHERE User = '"+mysql.DefinerUser(copyDB)+"';"); got != "Y" {
			t.Errorf("restore %d: the account is locked: %q", i+1, got)
		}
		if got := asRoot(t, "SELECT COUNT(*) FROM information_schema.events WHERE event_schema = 's_rt_copy' AND status = 'ENABLED';"); got != "1" {
			t.Errorf("restore %d: %s enabled events", i+1, got)
		}
	}
}
