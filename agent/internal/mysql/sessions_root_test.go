//go:build roottest

package mysql_test

import (
	"os"
	"os/exec"
	"testing"
	"time"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/mysql"
	"github.com/mjood10tn/zimam/agent/internal/sites"
)

// heldOpen starts a client as the site's user that has the database
// selected, runs the statement, which must take minutes, and returns once
// MySQL lists the connection. The channel answers when the client ends.
func heldOpen(t *testing.T, user string, pw contract.ServicePassword, tcp bool, db, sql string) <-chan error {
	t.Helper()
	args := []string{"--user=" + user, "--batch", "--database=" + db, "--execute=" + sql}
	if tcp {
		args = append(args, "--protocol=tcp", "--host=127.0.0.1", "--port=3306")
	} else {
		args = append(args, "--protocol=socket")
	}
	cmd := exec.Command("/usr/bin/mysql", args...)
	cmd.Env = append(os.Environ(), "MYSQL_PWD="+string(pw))
	before := rootOut(t, onDatabase(db))
	if err := cmd.Start(); err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { cmd.Process.Kill() })
	ended := make(chan error, 1)
	go func() { ended <- cmd.Wait() }()
	for range 100 {
		if rootOut(t, onDatabase(db)) != before {
			return ended
		}
		time.Sleep(100 * time.Millisecond)
	}
	t.Fatalf("the connection of %s to %s never showed up", user, db)
	return nil
}

func onDatabase(db string) string {
	return "SELECT COUNT(*) FROM information_schema.processlist WHERE db = '" + db + "'"
}

func mustHaveEnded(t *testing.T, what string, ended <-chan error) {
	t.Helper()
	select {
	case err := <-ended:
		if err == nil {
			t.Errorf("%s: the client's statement finished instead of being cut off", what)
		}
	case <-time.After(5 * time.Second):
		t.Errorf("%s: the connection is still open", what)
	}
}

// A connection that is open when its rights are taken away doesn't live on:
// not after a new password, a drop, a create under a name it still has
// selected, or a destroy. Some are inside a routine of root or of the
// database's definer account at the time, and an event of that account runs,
// when MySQL lists them under the definer's name.
func TestOpenConnectionsAreClosedAgainstRealMySQL(t *testing.T) {
	const (
		pw1  contract.ServicePassword = "Aa1_aaaaaaaaaaaaaaaaaaaaaaaaaaaa-A"
		pw2  contract.ServicePassword = "Cc3-cccccccccccccccccccccccccccccc_C"
		wait                          = "SELECT SLEEP(600)"
	)
	e := newUserEnv(t)
	wipe := func() {
		e.wipe("ua", "ua-b")
		mysql.Exec(e.ctx, e.d, mysql.DropDefinerUser("s_ua_one"))
	}
	wipe()
	t.Cleanup(wipe)
	must := func(command string, p contract.Params) {
		t.Helper()
		if err := e.run(command, p); err != nil {
			t.Fatalf("%s: %v", command, err)
		}
	}
	e.newSite("ua")
	for _, db := range []contract.DatabaseName{"s_ua_one", "s_ua_two", "s_ua_b_one"} {
		must("db.create", &contract.DbCreateParams{Site: "ua", Database: db})
	}
	must("db.user", &contract.DbUserParams{Site: "ua", Password: pw1})

	rootSQL(t, "CREATE DEFINER = 'root'@'localhost' PROCEDURE s_ua_one.roots() SQL SECURITY DEFINER DO SLEEP(600)")
	inRoots := heldOpen(t, "s_ua", pw1, false, "s_ua_one", "CALL roots()")
	socket, tcp := heldOpen(t, "s_ua", pw1, false, "s_ua_one", wait), heldOpen(t, "s_ua", pw1, true, "s_ua_one", wait)
	must("db.user", &contract.DbUserParams{Site: "ua", Password: pw2})
	mustHaveEnded(t, "a new password, over the socket", socket)
	mustHaveEnded(t, "a new password, over TCP", tcp)
	mustHaveEnded(t, "a new password, inside root's routine", inRoots)
	e.mustReach("s_ua", pw2, "SELECT 1")

	if _, err := mysql.Exec(e.ctx, e.d, mysql.CreateDefinerUser("s_ua_one"), mysql.GrantDefiner("s_ua_one")); err != nil {
		t.Fatal(err)
	}
	definer := mysql.DefinerUser("s_ua_one")
	rootSQL(t, "CREATE DEFINER = '"+definer+"'@'localhost' PROCEDURE s_ua_one.hold() SQL SECURITY DEFINER DO SLEEP(600)")
	plain, routine := heldOpen(t, "s_ua", pw2, false, "s_ua_one", wait), heldOpen(t, "s_ua", pw2, false, "s_ua_one", "CALL hold()")
	// A connection inside a routine of root, when the database goes.
	inRoots = heldOpen(t, "s_ua", pw2, false, "s_ua_one", "CALL roots()")
	rootSQL(t, "CREATE DEFINER = '"+definer+"'@'localhost' EVENT s_ua_one.held ON SCHEDULE AT CURRENT_TIMESTAMP DO DO SLEEP(600)")
	eventRuns := "SELECT COUNT(*) FROM information_schema.processlist WHERE user = '" + definer + "' AND command = 'Connect'"
	for i := 0; rootOut(t, eventRuns) != "1"; i++ {
		if i == 100 {
			t.Fatal("the event never ran")
		}
		time.Sleep(100 * time.Millisecond)
	}
	must("db.drop", &contract.DbDropParams{Site: "ua", Database: "s_ua_one"})
	mustHaveEnded(t, "a drop", plain)
	mustHaveEnded(t, "a drop, inside a routine", routine)
	mustHaveEnded(t, "a drop, inside root's routine", inRoots)
	if n := rootOut(t, eventRuns); n != "0" {
		t.Error("a drop: the event of the definer account still runs")
	}

	// A database that was dropped without closing its connections, and whose
	// name another site's longer prefix then takes.
	stale := heldOpen(t, "s_ua", pw2, false, "s_ua_b_one", wait)
	if _, err := mysql.Exec(e.ctx, e.d, mysql.RevokeAll("ua", "s_ua_b_one"), mysql.DropDatabase("s_ua_b_one")); err != nil {
		t.Fatal(err)
	}
	st, err := sites.Load(e.p, "ua")
	if err != nil {
		t.Fatal(err)
	}
	st.Databases = []contract.DatabaseName{"s_ua_two"}
	if err := sites.Save(e.p, st); err != nil {
		t.Fatal(err)
	}
	e.newSite("ua-b")
	must("db.create", &contract.DbCreateParams{Site: "ua-b", Database: "s_ua_b_one"})
	mustHaveEnded(t, "a create under the name it has selected", stale)

	last := heldOpen(t, "s_ua", pw2, false, "s_ua_two", wait)
	must("site.destroy", &contract.SiteDestroyParams{Name: "ua", DropDatabases: true})
	mustHaveEnded(t, "a destroy", last)
	if n := rootOut(t, "SELECT COUNT(*) FROM information_schema.processlist WHERE user = 's_ua'"); n != "0" {
		t.Errorf("%s connections of the destroyed site are left", n)
	}
}
