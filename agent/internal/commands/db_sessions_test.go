package commands_test

import (
	"bytes"
	"context"
	"io"
	"slices"
	"strings"
	"testing"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/commands"
	"github.com/mjood10tn/zimam/agent/internal/jobs"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
)

// connections answers the statements that list and close MySQL connections,
// with open as the open ones, and hands everything else to the runner under
// it. The other database tests have none open and don't script them.
type connections struct {
	sysexec.Runner
	open    []string
	killErr string   // the client's error for each KILL
	steps   []string // every statement, in order
	// again are connections found open the next time they are listed after
	// the first ones were closed.
	again []string
}

func (c *connections) Run(ctx context.Context, cmd sysexec.Cmd) (sysexec.Result, error) {
	if cmd.Path != mysqlClient || cmd.Stdin == nil {
		return c.Runner.Run(ctx, cmd)
	}
	b, err := io.ReadAll(cmd.Stdin)
	if err != nil {
		return sysexec.Result{}, err
	}
	sql := strings.TrimSpace(string(b))
	c.steps = append(c.steps, sql)
	if id, ok := strings.CutPrefix(sql, "KILL "); ok {
		if c.killErr != "" {
			return sysexec.Result{}, &sysexec.ExitError{Path: cmd.Path, Code: 1, Stderr: []byte(c.killErr)}
		}
		c.open = slices.DeleteFunc(c.open, func(o string) bool { return o+";" == id })
		if len(c.open) == 0 {
			c.open, c.again = c.again, nil
		}
		return sysexec.Result{}, nil
	}
	if strings.Contains(sql, "processlist") {
		return sysexec.Result{Stdout: []byte(strings.Join(c.open, "\n"))}, nil
	}
	cmd.Stdin = bytes.NewReader(b)
	return c.Runner.Run(ctx, cmd)
}

const (
	listConnections = "SELECT processlist_id FROM performance_schema.threads WHERE processlist_"
	ofShop          = listConnections + "user IN ('s_shop'"
)

// runWith runs a command's job with these connections open.
func (e *dbEnv) runWith(t *testing.T, c *connections, command string, p contract.Params) error {
	t.Helper()
	c.Runner = e.run
	_, err := commands.JobHandlers()[command](context.Background(),
		&jobs.Context{ID: "01JBX7Q3A1B2C3D4E5F6G7H8J9", Logf: t.Logf, Paths: e.p, Run: c}, p)
	return err
}

// MySQL keeps the rights a connection had on its current database, so a
// drop closes the site's connections once the grant is gone.
func TestDropClosesTheSitesConnections(t *testing.T) {
	e := shopWithDatabases(t)
	for range 3 {
		e.answer("", "")
	}
	c := &connections{open: []string{"7", "9"}}
	if err := e.runWith(t, c, "db.drop", drop("shop", "s_shop_a")); err != nil {
		t.Fatal(err)
	}
	prefixes(t, c.steps, "REVOKE IF EXISTS", ofShop, "KILL 7;", "KILL 9;", ofShop, "DROP USER IF EXISTS 'zimam_d_", "DROP DATABASE IF EXISTS `s_shop_a`;")
}

func TestDropStopsWhenAConnectionCannotBeClosed(t *testing.T) {
	e := shopWithDatabases(t)
	e.answer("", "")
	c := &connections{open: []string{"7"}, killErr: errDown}
	err := e.runWith(t, c, "db.drop", drop("shop", "s_shop_a"))
	ae := wantCode(t, err, contract.ErrConflict)
	if !strings.Contains(ae.Message, "isn't running") || !strings.Contains(ae.Message, "still listed") {
		t.Errorf("message %q", ae.Message)
	}
	prefixes(t, c.steps, "REVOKE IF EXISTS", ofShop, "KILL 7;")
	if st := e.site(t, "shop"); !st.HasDatabase("s_shop_a") {
		t.Error("the database left the site's state")
	}
}

// Connections made with the old password end with it.
func TestNewPasswordClosesTheSitesConnections(t *testing.T) {
	e := shopWithDatabases(t)
	for range len(wantUserSQL(pwOne)) {
		e.answer("", "")
	}
	c := &connections{open: []string{"12"}}
	if err := e.runWith(t, c, "db.user", userParams("shop", pwOne)); err != nil {
		t.Fatal(err)
	}
	prefixes(t, c.steps[len(wantUserSQL(pwOne))-1:], "ALTER USER 's_shop'@'localhost' IDENTIFIED BY", ofShop, "KILL 12;", ofShop)
}

func TestNewPasswordSaysWhenOldConnectionsMayRemain(t *testing.T) {
	e := shopWithDatabases(t)
	for range len(wantUserSQL(pwOne)) {
		e.answer("", "")
	}
	err := e.runWith(t, &connections{open: []string{"12"}, killErr: errDown}, "db.user", userParams("shop", pwOne))
	if err == nil || !strings.Contains(err.Error(), "is in force") || !strings.Contains(err.Error(), "run the command again") {
		t.Fatalf("err = %v", err)
	}
	if strings.Contains(err.Error(), string(pwOne)) {
		t.Error("the error holds the password")
	}
}

// Dropping an account leaves its connections open, so a destroy closes them
// before the state forgets the user.
func TestDestroyClosesTheSitesConnections(t *testing.T) {
	e := shopWithUser(t)
	for range 2 {
		e.answer("", "")
	}
	c := &connections{open: []string{"3"}, killErr: errDown}
	if err := e.runWith(t, c, "site.destroy", destroyParams(false)); err == nil {
		t.Fatal("no error")
	}
	prefixes(t, c.steps, "DROP USER IF EXISTS 's_shop'@'localhost'", "DROP USER IF EXISTS 'zimam_r_shop'", ofShop, "KILL 3;")
	if !stateExists(e, "shop") || !e.site(t, "shop").DBUser {
		t.Error("the state forgot the user, so a rerun wouldn't close its connections")
	}
}

// A connection that still has the name selected, from a database that was
// dropped, is closed before the database exists again; one that a leftover
// grant let in is closed after the revoke.
func TestCreateClosesConnectionsOnTheName(t *testing.T) {
	onName := listConnections + "db = 's_shop_x_main' AND processlist_user NOT IN ('root'"
	t.Run("before the create", func(t *testing.T) {
		e := newDBEnv(t)
		for range 2 {
			e.answer("", "")
		}
		c := &connections{open: []string{"5"}}
		if err := e.runWith(t, c, "db.create", create("shop-x", "s_shop_x_main")); err != nil {
			t.Fatal(err)
		}
		prefixes(t, c.steps, onName, "KILL 5;", onName, "CREATE DATABASE `s_shop_x_main`", "SET SESSION sql_mode")
	})
	t.Run("after a leftover grant is revoked", func(t *testing.T) {
		e := newDBEnv(t)
		e.answer("", "")
		e.answer(batchRow("s_shop", "localhost", `s\_shop\_x\_main`), "")
		e.answer("", "")
		e.answer("", "")
		c := &connections{open: []string{"5"}, again: []string{"6"}}
		if err := e.runWith(t, c, "db.create", create("shop-x", "s_shop_x_main")); err != nil {
			t.Fatal(err)
		}
		prefixes(t, c.steps, onName, "KILL 5;", onName, "CREATE DATABASE `s_shop_x_main`", "SET SESSION sql_mode", "REVOKE IF EXISTS",
			onName, "KILL 6;", onName, "SET SESSION sql_mode")
	})
	t.Run("a failure creates nothing", func(t *testing.T) {
		e := newDBEnv(t)
		c := &connections{open: []string{"5"}, killErr: errDown}
		wantCode(t, e.runWith(t, c, "db.create", create("shop-x", "s_shop_x_main")), contract.ErrConflict)
		prefixes(t, c.steps, onName, "KILL 5;")
	})
}
