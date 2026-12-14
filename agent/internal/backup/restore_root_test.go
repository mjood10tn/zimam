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

// This test makes databases and accounts in the MySQL of the machine it
// runs on (installing MySQL first if needed), so it runs only where that is
// wanted: a throwaway container, with ZIMAM_ROOTTEST_MYSQL=1, as
// go test -tags roottest ./internal/backup.

// asRoot runs SQL as MySQL's root and returns what the client printed.
func asRoot(t *testing.T, sql string) string {
	t.Helper()
	out, err := exec.Command("/usr/bin/mysql", "--protocol=socket", "--user=root", "--batch", "--skip-column-names", "--execute="+sql).CombinedOutput()
	if err != nil {
		t.Fatalf("%s: %v: %s", sql, err, out)
	}
	return strings.TrimSpace(string(out))
}

// grantState is everything the accounts hold, to compare before and after.
func grantState(t *testing.T) string {
	t.Helper()
	return asRoot(t, "SELECT * FROM mysql.user ORDER BY User, Host; SELECT * FROM mysql.db ORDER BY User, Host, Db; "+
		"SELECT * FROM mysql.tables_priv ORDER BY User, Host, Db; SELECT * FROM mysql.procs_priv ORDER BY User, Host, Db; "+
		"SELECT * FROM mysql.global_grants ORDER BY USER, HOST, PRIV;")
}

// A dump loads as the site's restore account with the client's commands
// off. What a dump may not do is refused, a refused restore keeps nothing,
// and the account is gone afterwards.
func TestRestoreAgainstRealMySQL(t *testing.T) {
	if os.Getenv("ZIMAM_ROOTTEST_MYSQL") != "1" {
		t.Skip("set ZIMAM_ROOTTEST_MYSQL=1 to install MySQL on this machine")
	}
	if os.Geteuid() != 0 {
		t.Fatal("the roottest tests need root")
	}
	d := sysexec.Deps{Paths: paths.Paths{}, Run: sysexec.ExecRunner{}, Logf: t.Logf, Now: time.Now}
	ctx := context.Background()
	if _, err := mysql.Install(ctx, d); err != nil {
		t.Fatalf("Install: %v", err)
	}
	const target, other = "s_rt_copy", "s_rt_other"
	cleanup := func() {
		mysql.Exec(ctx, d, mysql.DropRestoreUser("rt"), mysql.DropDatabase(target), mysql.DropDatabase(other))
		os.Remove("/tmp/zimam-rt-shell")
	}
	cleanup()
	t.Cleanup(cleanup)
	asRoot(t, "CREATE DATABASE "+other+"; CREATE TABLE "+other+".t (x INT); INSERT INTO "+other+".t VALUES (1);")
	otherBefore, grantsBefore := asRoot(t, "CHECKSUM TABLE "+other+".t;"), grantState(t)

	env := RestoreEnv{
		Create: func(ctx context.Context, db contract.DatabaseName) error {
			_, err := mysql.Exec(ctx, d, mysql.CreateDatabase(db))
			return err
		},
		Drop: func(ctx context.Context, db contract.DatabaseName) error {
			_, err := mysql.Exec(ctx, d, mysql.DropDatabase(db))
			return err
		},
	}
	params := &contract.BackupRestoreParams{Plan: "nightly", Backup: restoreID, Part: "db-s_rt_main", Site: "rt", Database: target}
	restore := func(dump string) error {
		var b bytes.Buffer
		zw := gzip.NewWriter(&b)
		zw.Write([]byte(dump))
		zw.Close()
		return restoreDatabase(ctx, d, env, &b, params)
	}
	exists := func() bool {
		return asRoot(t, "SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name = '"+target+"';") == "1"
	}

	// A dump in mysqldump's form with a view, a trigger and a procedure
	// under DELIMITER, and no definer, so the restore account becomes it:
	// the whole dump loads (DELIMITER works), and the restore fails, since
	// those objects would break once the account is dropped.
	own := "CREATE TABLE t (x INT);\nINSERT INTO t VALUES (1), (2);\n" +
		"/*!50001 CREATE VIEW v AS SELECT x FROM t */;\n" +
		"DELIMITER ;;\n/*!50003 CREATE*/ /*!50003 TRIGGER tr BEFORE INSERT ON t FOR EACH ROW SET NEW.x = NEW.x + 1 */;;\n" +
		"CREATE PROCEDURE p() BEGIN SELECT 1; SELECT 2; END ;;\nDELIMITER ;\n" +
		"-- Dump completed\n"
	if err := restore(own); err == nil || !strings.Contains(err.Error(), "the database holds 3 views") {
		t.Errorf("objects the restore account defined: %v", err)
	}
	if exists() {
		t.Error("the refused restore kept the new database")
	}
	if err := restore("CREATE TABLE t (x INT);\nINSERT INTO t VALUES (1), (2);\n-- Dump completed\n"); err != nil {
		t.Fatalf("a plain dump: %v", err)
	}
	if got := asRoot(t, "SELECT SUM(x) FROM "+target+".t;"); got != "3" {
		t.Errorf("restored rows sum to %q, want 3", got)
	}
	mysql.Exec(ctx, d, mysql.DropDatabase(target))

	for name, planted := range map[string]string{
		"shell command":            "\\! touch /tmp/zimam-rt-shell\n",
		"system command":           "system touch /tmp/zimam-rt-shell\n",
		"another database":         "INSERT INTO " + other + ".t VALUES (2);\n",
		"use another database":     "USE " + other + ";\nINSERT INTO t VALUES (2);\n",
		"grant":                    "GRANT ALL ON *.* TO 'zimam_r_rt'@'localhost';\n",
		"new account":              "CREATE USER 'rt_planted'@'localhost';\n",
		"account table":            "UPDATE mysql.user SET Super_priv = 'Y';\n",
		"root definer":             "CREATE DEFINER=`root`@`localhost` PROCEDURE p() SELECT 1;\n",
		"site definer":             "/*!50001 CREATE ALGORITHM=UNDEFINED */ /*!50013 DEFINER=`s_rt`@`localhost` SQL SECURITY DEFINER */ /*!50001 VIEW v AS SELECT 1 */;\n",
		"file write":               "SELECT 1 INTO OUTFILE '/tmp/zimam-rt-shell';\n",
		"local file read":          "CREATE TABLE f (x TEXT);\nLOAD DATA LOCAL INFILE '/etc/hostname' INTO TABLE f;\n",
		"global variable":          "SET GLOBAL local_infile = 1;\n",
		"source a file":            "source /etc/hostname\n",
		"view of another database": "CREATE VIEW v AS SELECT * FROM " + other + ".t;\n",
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
	if got := asRoot(t, "CHECKSUM TABLE "+other+".t;"); got != otherBefore {
		t.Errorf("the other database changed: %q, was %q", got, otherBefore)
	}
	if got := grantState(t); got != grantsBefore {
		t.Errorf("the grant tables changed:\n%s\nwere\n%s", got, grantsBefore)
	}
	if got := asRoot(t, "SELECT COUNT(*) FROM mysql.user WHERE User = 'zimam_r_rt';"); got != "0" {
		t.Errorf("the restore account is still there")
	}

	// A real mysqldump of tables only (utf8mb4 text, an index, a foreign key)
	// restores into a new database, and over the copy with overwrite.
	t.Cleanup(func() { mysql.Exec(ctx, d, mysql.DropDatabase("s_rt_main")) })
	asRoot(t, "DROP DATABASE IF EXISTS s_rt_main; CREATE DATABASE s_rt_main CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;"+
		"CREATE TABLE s_rt_main.a (id INT PRIMARY KEY, note VARCHAR(100), KEY (note));"+
		"CREATE TABLE s_rt_main.b (id INT PRIMARY KEY, a_id INT, FOREIGN KEY (a_id) REFERENCES s_rt_main.a (id));"+
		"INSERT INTO s_rt_main.a VALUES (1, 'زمام'), (2, 'emoji \U0001F600'), (3, 'plain');"+
		"INSERT INTO s_rt_main.b VALUES (1, 1), (2, 1), (3, 3);")
	dump := func() string {
		out, err := exec.Command("/usr/bin/mysqldump", append(dumpArgs[:len(dumpArgs):len(dumpArgs)], "s_rt_main")...).Output()
		if err != nil {
			t.Fatal(err)
		}
		return string(out)
	}
	tablesOnly := dump()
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
	// Over an existing database, objects the restore account defined stay,
	// and the error names them.
	if err := restore(own); err == nil || !strings.Contains(err.Error(), "the database holds 3 views") || !strings.Contains(err.Error(), "drop them, or drop the database") {
		t.Errorf("objects the restore account defined, over the copy: %v", err)
	}
	asRoot(t, "DROP TRIGGER "+target+".tr; DROP VIEW "+target+".v; DROP PROCEDURE "+target+".p; DROP TABLE "+target+".t;")

	// With stored objects, a real dump names their definer (root here), and
	// one that isn't the restore account fails. Over an existing database it
	// fails after the tables before the trigger's were replaced.
	asRoot(t, "CREATE TABLE s_rt_main.c (x INT); INSERT INTO s_rt_main.c VALUES (5);"+
		"CREATE TRIGGER s_rt_main.tr BEFORE INSERT ON s_rt_main.a FOR EACH ROW SET NEW.note = NEW.note;")
	withTrigger := dump()
	asRoot(t, "INSERT INTO "+target+".a VALUES (9, 'changed');")
	if err := restore(withTrigger); err == nil || !strings.Contains(err.Error(), "defined by another MySQL account") || !strings.Contains(err.Error(), "may hold part") {
		t.Errorf("a dump with root's trigger over the copy: %v", err)
	}
	t.Logf("after the failed overwrite: a = %q, c exists: %s", asRoot(t, "SELECT GROUP_CONCAT(id ORDER BY id) FROM "+target+".a;"),
		asRoot(t, "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = '"+target+"' AND table_name = 'c';"))
	params.Overwrite = false
	mysql.Exec(ctx, d, mysql.DropDatabase(target))
	if err := restore(withTrigger); err == nil || !strings.Contains(err.Error(), "defined by another MySQL account") {
		t.Errorf("a dump with root's trigger: %v", err)
	}
	if exists() {
		t.Error("the refused restore kept the new database")
	}
	if got := asRoot(t, "SELECT COUNT(*) FROM mysql.user WHERE User = 'zimam_r_rt';"); got != "0" {
		t.Errorf("the restore account is still there")
	}
}
