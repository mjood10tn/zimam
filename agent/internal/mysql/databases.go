package mysql

import (
	"context"
	"fmt"
	"strconv"
	"strings"
	"time"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/services"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
)

// Installed reports whether Zimam installed MySQL on this server.
func Installed(d sysexec.Deps) (bool, error) {
	st, err := services.Load(d.Paths)
	if err != nil {
		return false, err
	}
	return st.MySQL.Installed, nil
}

// CreateDatabase creates a database with the character set and collation
// every Zimam database has. It has no IF NOT EXISTS: a name that already
// exists is an error (ErrDatabaseExists), never adopted.
func CreateDatabase(name contract.DatabaseName) Statement {
	const kind = "create database"
	if st, ok := checkDatabase(kind, name); !ok {
		return st
	}
	return Statement{kind: kind, sql: "CREATE DATABASE " + quote(string(name)) + " CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;"}
}

// DropDatabase drops a database; one that is already gone is no error.
func DropDatabase(name contract.DatabaseName) Statement {
	const kind = "drop database"
	if st, ok := checkDatabase(kind, name); !ok {
		return st
	}
	return Statement{kind: kind, sql: "DROP DATABASE IF EXISTS " + quote(string(name)) + ";"}
}

// GrantAll gives both of the site's accounts every privilege on the
// database, and nothing global.
func GrantAll(site contract.SiteName, name contract.DatabaseName) Statement {
	const kind = "grant on a database"
	if st, ok := checkSiteAndDatabase(kind, site, name); !ok {
		return st
	}
	return Statement{kind: kind, sql: "GRANT ALL PRIVILEGES ON " + grantTarget(name) + " TO " + accounts(site) + ";"}
}

// RevokeAll takes the privileges on the database from both of the site's
// accounts. It succeeds whether or not the accounts or the grant exist: a
// grant outlives its database, so a drop revokes first.
func RevokeAll(site contract.SiteName, name contract.DatabaseName) Statement {
	const kind = "revoke on a database"
	if st, ok := checkSiteAndDatabase(kind, site, name); !ok {
		return st
	}
	return Statement{kind: kind, sql: "REVOKE IF EXISTS ALL PRIVILEGES ON " + grantTarget(name) + " FROM " + accounts(site) + " IGNORE UNKNOWN USER;"}
}

// RevokeAllUnescaped is RevokeAll for a grant that was written with the name
// as it is, underscores unescaped. Such a grant is a pattern that also covers
// other names, and RevokeAll's escaped name does not match its row. Only a
// grant someone else made can be like that.
func RevokeAllUnescaped(site contract.SiteName, name contract.DatabaseName) Statement {
	const kind = "revoke on a database name as written"
	if st, ok := checkSiteAndDatabase(kind, site, name); !ok {
		return st
	}
	return Statement{kind: kind, sql: "REVOKE IF EXISTS ALL PRIVILEGES ON " + quote(string(name)) + ".* FROM " + accounts(site) + " IGNORE UNKNOWN USER;"}
}

// DatabaseGrantees selects the accounts that hold privileges on the
// database or on something in it: the kind (a PrivDatabase, PrivTable,
// PrivRoutine or PrivColumn constant), the user, the host and the database
// of every row of mysql.db, mysql.tables_priv, mysql.procs_priv and
// mysql.columns_priv that covers the name. MySQL does the matching, so a
// grant written with escaped underscores, one with the name as it is and
// one with a wildcard such as s\_shop\_% all show up. Global privileges are
// not listed. The session sets its own sql_mode first: with
// NO_BACKSLASH_ESCAPES on the server, the backslashes in a stored pattern
// would stop matching.
func DatabaseGrantees(name contract.DatabaseName) Statement {
	const kind = "list grants on a database"
	if st, ok := checkDatabase(kind, name); !ok {
		return st
	}
	n := "'" + string(name) + "'"
	return Statement{kind: kind, sql: "SET SESSION sql_mode = '';\n" +
		"SELECT 'database' AS kind, User, Host, Db FROM mysql.db WHERE " + n + " LIKE Db" +
		" UNION ALL SELECT 'table', User, Host, Db FROM mysql.tables_priv WHERE " + n + " LIKE Db" +
		" UNION ALL SELECT 'routine', User, Host, Db FROM mysql.procs_priv WHERE " + n + " LIKE Db" +
		" UNION ALL SELECT 'column', User, Host, Db FROM mysql.columns_priv WHERE " + n + " LIKE Db" +
		" ORDER BY 2, 3, 4, 1;"}
}

// Grantee is one row of a grant table that covers a database: its Kind (one
// of the Priv constants), the account, and the pattern the grant was
// written with.
type Grantee struct {
	Kind, User, Host, Pattern string
}

// Grantees returns the accounts that hold privileges on the database.
func Grantees(ctx context.Context, d sysexec.Deps, name contract.DatabaseName) ([]Grantee, error) {
	rows, err := Exec(ctx, d, DatabaseGrantees(name))
	if err != nil {
		return nil, err
	}
	var out []Grantee
	for _, r := range rows {
		if len(r) != 4 {
			return nil, fmt.Errorf("MySQL answered %q to the query for a database's grants", strings.Join(r, "\t"))
		}
		out = append(out, Grantee{Kind: r[0], User: r[1], Host: r[2], Pattern: r[3]})
	}
	return out, nil
}

// DatabaseSizes selects every schema's name and its size in bytes (data and
// indexes), an empty schema as 0. The statistics are cached for a day unless
// the session turns the cache off, so it does.
func DatabaseSizes() Statement {
	return Statement{kind: "database sizes", sql: "SET SESSION information_schema_stats_expiry = 0;\n" +
		"SELECT s.schema_name, COALESCE(SUM(t.data_length + t.index_length), 0) FROM information_schema.schemata s " +
		"LEFT JOIN information_schema.tables t ON t.table_schema = s.schema_name GROUP BY s.schema_name ORDER BY s.schema_name;"}
}

// DatabaseObjects selects how many tables (views included), routines and
// events a database holds, as one number. A name that passed Validate has
// no quote, so it can sit in a single-quoted literal.
func DatabaseObjects(name contract.DatabaseName) Statement {
	const kind = "count database objects"
	if st, ok := checkDatabase(kind, name); !ok {
		return st
	}
	n := "'" + string(name) + "'"
	return Statement{kind: kind, sql: "SELECT (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = " + n +
		") + (SELECT COUNT(*) FROM information_schema.routines WHERE routine_schema = " + n +
		") + (SELECT COUNT(*) FROM information_schema.events WHERE event_schema = " + n + ");"}
}

// ObjectCount is how many tables, views, routines and events the database
// holds; 0 for an empty database and for one that doesn't exist.
func ObjectCount(ctx context.Context, d sysexec.Deps, name contract.DatabaseName) (int64, error) {
	return count(ctx, d, DatabaseObjects(name))
}

// DefinerObjectCount is how many views, routines, triggers and events in
// the database its definer account defined, and how many of those are
// events.
func DefinerObjectCount(ctx context.Context, d sysexec.Deps, name contract.DatabaseName) (objects, events int64, err error) {
	st := definerObjects(name)
	rows, err := Exec(ctx, d, st)
	if err != nil {
		return 0, 0, err
	}
	if len(rows) != 1 || len(rows[0]) != 2 {
		return 0, 0, fmt.Errorf("MySQL answered %v to the query to %s", rows, st.kind)
	}
	if objects, err = parseCount(rows[0][0], st.kind); err != nil {
		return 0, 0, err
	}
	if events, err = parseCount(rows[0][1], st.kind); err != nil {
		return 0, 0, err
	}
	return objects, events, nil
}

// rootObjects selects how many views, routines and events in the database
// have a definer that holds SYSTEM_USER, such as MySQL's root. Triggers don't
// count: they go with their table.
// shortcut: SYSTEM_USER granted through a role isn't counted; add role_edges if a server ever uses roles.
func rootObjects(name contract.DatabaseName) Statement {
	const kind = "count objects of a SYSTEM_USER definer"
	if st, ok := checkDatabase(kind, name); !ok {
		return st
	}
	n := "'" + string(name) + "'"
	root := " AND definer IN (SELECT CONCAT(USER, '@', HOST) FROM mysql.global_grants WHERE PRIV = 'SYSTEM_USER')"
	return Statement{kind: kind, sql: "SELECT (SELECT COUNT(*) FROM information_schema.views WHERE table_schema = " + n + root +
		") + (SELECT COUNT(*) FROM information_schema.routines WHERE routine_schema = " + n + root +
		") + (SELECT COUNT(*) FROM information_schema.events WHERE event_schema = " + n + root + ");"}
}

// RootObjectCount is how many views, routines and events in the database
// have a SYSTEM_USER definer (rootObjects). Only an account with SYSTEM_USER
// can drop them, so a restore can't replace them.
func RootObjectCount(ctx context.Context, d sysexec.Deps, name contract.DatabaseName) (int64, error) {
	return count(ctx, d, rootObjects(name))
}

// count runs a statement that selects one number.
func count(ctx context.Context, d sysexec.Deps, st Statement) (int64, error) {
	rows, err := Exec(ctx, d, st)
	if err != nil {
		return 0, err
	}
	if len(rows) != 1 || len(rows[0]) != 1 {
		return 0, fmt.Errorf("MySQL answered %v to the query to %s", rows, st.kind)
	}
	return parseCount(rows[0][0], st.kind)
}

// parseCount reads one number of a count, which can't be negative.
func parseCount(s, kind string) (int64, error) {
	n, err := strconv.ParseInt(s, 10, 64)
	if err != nil || n < 0 {
		return 0, fmt.Errorf("MySQL answered %q to the query to %s", s, kind)
	}
	return n, nil
}

// Sizes returns every schema's size in bytes by name, including MySQL's own.
func Sizes(ctx context.Context, d sysexec.Deps) (map[string]int64, error) {
	rows, err := Exec(ctx, d, DatabaseSizes())
	if err != nil {
		return nil, err
	}
	sizes := make(map[string]int64, len(rows))
	for _, r := range rows {
		var n int64
		if len(r) == 2 {
			n, err = strconv.ParseInt(r[1], 10, 64)
		}
		if len(r) != 2 || err != nil || n < 0 {
			return nil, fmt.Errorf("MySQL answered %q to the query for database sizes", strings.Join(r, "\t"))
		}
		sizes[r[0]] = n
	}
	return sizes, nil
}

// undumpableEvents selects how many events of the database have ;; in their
// name, code or comment.
func undumpableEvents(name contract.DatabaseName) Statement {
	const kind = "count events mysqldump can't dump"
	if err := name.Validate(); err != nil {
		return invalid(kind, "the database name", err)
	}
	return Statement{kind: kind, sql: "SELECT COUNT(*) FROM information_schema.events WHERE event_schema = '" + string(name) +
		"' AND (INSTR(event_name, ';;') OR INSTR(event_definition, ';;') OR INSTR(event_comment, ';;'));"}
}

// UndumpableEventCount is how many events of the database mysqldump never
// finishes dumping (undumpableEvents; v0.8.2 design, "Found on the way").
// That was checked with mysqldump 8.4.13: check again when it changes.
func UndumpableEventCount(ctx context.Context, d sysexec.Deps, name contract.DatabaseName) (int64, error) {
	return count(ctx, d, undumpableEvents(name))
}

// maxGrantNameLength is MySQL's limit on a database name in a GRANT or
// REVOKE, where every underscore is written with a backslash: a longer one
// fails with error 1059.
const maxGrantNameLength = 64

func checkSiteAndDatabase(kind string, site contract.SiteName, name contract.DatabaseName) (Statement, bool) {
	if err := site.Validate(); err != nil {
		return invalid(kind, "the site name", err), false
	}
	return checkGrantDatabase(kind, name)
}

// checkDatabase checks a database name that goes into any statement.
func checkDatabase(kind string, name contract.DatabaseName) (Statement, bool) {
	if err := name.Validate(); err != nil {
		return invalid(kind, "the database name", err), false
	}
	return Statement{}, true
}

// checkGrantDatabase checks a database name that goes into a GRANT or REVOKE.
func checkGrantDatabase(kind string, name contract.DatabaseName) (Statement, bool) {
	if st, ok := checkDatabase(kind, name); !ok {
		return st, false
	}
	if n := len(name) + strings.Count(string(name), "_"); n > maxGrantNameLength {
		return invalid(kind, "the database name", fmt.Errorf("is %d characters with its underscores escaped, over MySQL's limit of %d for a grant", n, maxGrantNameLength)), false
	}
	return Statement{}, true
}

// quote puts a name in backquotes. Names come from types whose patterns
// have no backtick.
func quote(name string) string { return "`" + name + "`" }

// grantTarget is a GRANT or REVOKE's database part. In a grant the database
// name is a pattern, where _ matches any character, so every _ is escaped:
// an unescaped s_a_x would also give the user s_axx.
func grantTarget(name contract.DatabaseName) string {
	return quote(strings.ReplaceAll(string(name), "_", `\_`)) + ".*"
}

// pingTimeout bounds Ping, whatever a statement may take (queryTimeout), since
// callers budget for it.
var pingTimeout = 10 * time.Second

// Ping shows that MySQL answers, for a caller that must know before it
// changes something else that can't be undone.
func Ping(ctx context.Context, d sysexec.Deps) error {
	ctx, cancel := context.WithTimeout(ctx, pingTimeout)
	defer cancel()
	_, err := Exec(ctx, d, Statement{kind: "ping", sql: "SELECT 1;"})
	return err
}
