package mysql

import (
	"context"
	"errors"
	"fmt"
	"slices"
	"strconv"
	"strings"
	"time"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
)

// A connection outlives a change to its account. MySQL checks a password
// only when a connection opens, DROP USER leaves the account's connections
// open, and a connection keeps the rights it had on the database it has
// selected until it selects another. So whoever takes a right away also
// closes the connections that were open before.

// sessionWait bounds the wait for closed connections to be gone, which takes
// as long as MySQL needs to roll back what they were doing. sessionPoll is
// the pause between two looks. Tests shorten both.
var (
	sessionWait = 30 * time.Second
	sessionPoll = 200 * time.Millisecond
)

const errNoSuchThread = 1094 // KILL of a connection that has ended

// Both lists of connections below ask two tables. While a connection runs a
// routine that has a definer, processlist shows the definer as its user, and
// threads the account that logged in. An event has no login: only processlist
// shows whose it is. With performance_schema off, threads is empty and
// processlist still finds what it can.

// siteSessions selects the ids of the site's connections, and of the events
// that a definer account of the site's databases runs.
func siteSessions(site contract.SiteName, dbs []contract.DatabaseName) Statement {
	const kind = "list the site's connections"
	if err := site.Validate(); err != nil {
		return invalid(kind, "the site name", err)
	}
	users := "'s_" + string(site) + "'"
	for _, db := range dbs {
		if st, ok := checkDatabase(kind, db); !ok {
			return st
		}
		users += ", '" + DefinerUser(db) + "'"
	}
	return Statement{kind: kind, sql: "SELECT processlist_id FROM performance_schema.threads WHERE processlist_user IN (" + users + ")" +
		" UNION SELECT id FROM information_schema.processlist WHERE user IN (" + users + ");"}
}

// databaseSessions selects the ids of the connections that have the
// database selected, whether or not it exists. Root's are left alone: its
// rights don't come from a grant on the database. So are root's events, which
// threads lists as the event scheduler's, like every other event.
func databaseSessions(name contract.DatabaseName) Statement {
	const kind = "list the database's connections"
	if st, ok := checkDatabase(kind, name); !ok {
		return st
	}
	return Statement{kind: kind, sql: "SELECT processlist_id FROM performance_schema.threads WHERE processlist_db = '" + string(name) + "' AND processlist_user NOT IN ('root', 'event_scheduler')" +
		" UNION SELECT id FROM information_schema.processlist WHERE db = '" + string(name) + "' AND user <> 'root';"}
}

func killSession(id uint64) Statement {
	return Statement{kind: "close a connection", sql: "KILL " + strconv.FormatUint(id, 10) + ";"}
}

// CloseSiteSessions closes the connections the site's accounts have open and
// waits until they are gone. dbs are the site's databases. Call it after the
// revoke, the new password or the drop of the accounts: a connection opened
// after that has only the rights that are left.
func CloseSiteSessions(ctx context.Context, d sysexec.Deps, site contract.SiteName, dbs ...contract.DatabaseName) error {
	return closeSessions(ctx, d, siteSessions(site, dbs))
}

// CloseDatabaseSessions closes the connections that have the database
// selected and waits until they are gone. A connection can keep a dropped
// database selected, with the rights it had, and would use them on a new
// database of the same name.
func CloseDatabaseSessions(ctx context.Context, d sysexec.Deps, name contract.DatabaseName) error {
	return closeSessions(ctx, d, databaseSessions(name))
}

// closeSessions closes the connections the statement lists and waits until
// none of them is listed any more. It doesn't wait for the list to be empty:
// a live site opens new connections all the time.
func closeSessions(ctx context.Context, d sysexec.Deps, list Statement) error {
	first, err := sessionIDs(ctx, d, list)
	if err != nil || len(first) == 0 {
		return err
	}
	for _, id := range first {
		var me *Error
		if _, err := Exec(ctx, d, killSession(id)); err != nil && !(errors.As(err, &me) && me.Errno() == errNoSuchThread) {
			return err
		}
	}
	for deadline := time.Now().Add(sessionWait); ; {
		open, err := sessionIDs(ctx, d, list)
		if err != nil {
			return err
		}
		left := slices.DeleteFunc(open, func(id uint64) bool { return !slices.Contains(first, id) })
		if len(left) == 0 {
			d.Logf("Closed %d open MySQL connection(s)", len(first))
			return nil
		}
		if !time.Now().Before(deadline) {
			return fmt.Errorf("%d MySQL connection(s) are still open %s after they were told to close", len(left), sessionWait)
		}
		select {
		case <-ctx.Done():
			return ctx.Err()
		case <-time.After(sessionPoll):
		}
	}
}

func sessionIDs(ctx context.Context, d sysexec.Deps, list Statement) ([]uint64, error) {
	rows, err := Exec(ctx, d, list)
	if err != nil {
		return nil, err
	}
	ids := make([]uint64, 0, len(rows))
	for _, r := range rows {
		id, err := strconv.ParseUint(r[0], 10, 64)
		if len(r) != 1 || err != nil {
			return nil, fmt.Errorf("MySQL answered %q to the query to %s", strings.Join(r, "\t"), list.kind)
		}
		ids = append(ids, id)
	}
	return ids, nil
}
