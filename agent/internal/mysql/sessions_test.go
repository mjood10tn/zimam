package mysql

import (
	"context"
	"io"
	"strings"
	"testing"
	"time"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
)

// sessionServer is a MySQL whose connection list goes through lists, one
// answer per look, the last one repeated. A KILL of an id in gone fails as
// one of a connection that has ended.
type sessionServer struct {
	lists  []string
	gone   string
	killed []string
}

func (s *sessionServer) Run(_ context.Context, c sysexec.Cmd) (sysexec.Result, error) {
	b, _ := io.ReadAll(c.Stdin)
	sql := strings.TrimSpace(string(b))
	if id, ok := strings.CutPrefix(sql, "KILL "); ok {
		s.killed = append(s.killed, id)
		if id == s.gone+";" {
			return sysexec.Result{}, &sysexec.ExitError{Path: clientPath, Code: 1, Stderr: []byte("ERROR 1094 (HY000) at line 1: Unknown thread id: " + s.gone)}
		}
		return sysexec.Result{}, nil
	}
	out := s.lists[0]
	if len(s.lists) > 1 {
		s.lists = s.lists[1:]
	}
	return sysexec.Result{Stdout: []byte(out)}, nil
}

func fastSessions(t *testing.T) {
	wait, poll := sessionWait, sessionPoll
	sessionWait, sessionPoll = 20*time.Millisecond, time.Millisecond
	t.Cleanup(func() { sessionWait, sessionPoll = wait, poll })
}

func closeShop(t *testing.T, s *sessionServer) error {
	return CloseSiteSessions(context.Background(), sysexec.Deps{Run: s, Logf: t.Logf}, "shop", "s_shop_main")
}

func TestCloseSessionsWaitsUntilTheyAreGone(t *testing.T) {
	fastSessions(t)
	// 8 ended by itself; 7 takes a while to go; 9 is a new connection, made
	// with the rights that are left, and stays.
	s := &sessionServer{lists: []string{"7\n8\n", "7\n9\n", "9\n"}, gone: "8"}
	if err := closeShop(t, s); err != nil {
		t.Fatal(err)
	}
	if got := strings.Join(s.killed, " "); got != "7; 8;" {
		t.Errorf("killed %s", got)
	}
	if len(s.lists) != 1 {
		t.Errorf("stopped before the connection was gone: %d answers left", len(s.lists))
	}
}

func TestCloseSessionsGivesUpOnOneThatStays(t *testing.T) {
	fastSessions(t)
	err := closeShop(t, &sessionServer{lists: []string{"7\n8\n", "7\n"}})
	if err == nil || !strings.Contains(err.Error(), "1 MySQL connection(s) are still open") {
		t.Errorf("err = %v", err)
	}
}

func TestCloseSessionsRefusesAnAnswerItCannotRead(t *testing.T) {
	s := &sessionServer{lists: []string{"7; DROP\n"}}
	if err := closeShop(t, s); err == nil || len(s.killed) != 0 {
		t.Errorf("err = %v, killed %q", err, s.killed)
	}
}

func TestSessionStatements(t *testing.T) {
	const (
		threads = "SELECT processlist_id FROM performance_schema.threads WHERE "
		list    = " UNION SELECT id FROM information_schema.processlist WHERE "
	)
	for name, tc := range map[string]struct {
		st   Statement
		want string
	}{
		"a site without databases": {siteSessions("my-shop", nil),
			threads + "processlist_user IN ('s_my-shop')" + list + "user IN ('s_my-shop');"},
		"a site with one": {siteSessions("shop", []contract.DatabaseName{"s_shop_main"}),
			threads + "processlist_user IN ('s_shop', 'zimam_d_bc35b7c8f9d1e99bc8dbf808')" + list + "user IN ('s_shop', 'zimam_d_bc35b7c8f9d1e99bc8dbf808');"},
		"a database": {databaseSessions("s_shop_main"),
			threads + "processlist_db = 's_shop_main' AND processlist_user NOT IN ('root', 'event_scheduler')" + list + "db = 's_shop_main' AND user <> 'root';"},
		"a kill": {killSession(42), "KILL 42;"},
	} {
		if tc.st.err != nil || tc.st.sql != tc.want {
			t.Errorf("%s: %q, %v; want %q", name, tc.st.sql, tc.st.err, tc.want)
		}
	}
	for name, st := range map[string]Statement{
		"site":          siteSessions("a'b", nil),
		"site database": siteSessions("shop", []contract.DatabaseName{"a'b"}),
		"database":      databaseSessions("a'b"),
	} {
		if st.err == nil || st.sql != "" {
			t.Errorf("%s: an invalid value made %q", name, st.sql)
		}
	}
}
