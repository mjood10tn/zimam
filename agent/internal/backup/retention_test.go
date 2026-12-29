package backup

import (
	"context"
	"slices"
	"strings"
	"testing"
	"time"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
)

// 2026-11-23 is a Monday: a is in ISO week 48, b–e in week 47, f (Sunday
// the 15th) in week 46; g and h are a month apart.
var retentionIDs = []contract.BackupID{
	"20261123T033000Z", // a
	"20261122T153000Z", // b
	"20261122T033000Z", // c
	"20261121T033000Z", // d
	"20261120T033000Z", // e
	"20261115T033000Z", // f
	"20261101T033000Z", // g
	"20261001T033000Z", // h
}

func TestRetentionKeepsRules(t *testing.T) {
	a, b, c, d, f, h := retentionIDs[0], retentionIDs[1], retentionIDs[2], retentionIDs[3], retentionIDs[5], retentionIDs[7]
	for _, tc := range []struct {
		r    contract.Retention
		want []contract.BackupID
	}{
		{contract.Retention{KeepLast: 1}, []contract.BackupID{a}},
		{contract.Retention{KeepLast: 1, KeepDaily: 3}, []contract.BackupID{a, b, d}},
		{contract.Retention{KeepLast: 2, KeepWeekly: 2}, []contract.BackupID{a, b}},
		{contract.Retention{KeepLast: 1, KeepWeekly: 3}, []contract.BackupID{a, b, f}},
		{contract.Retention{KeepLast: 1, KeepMonthly: 3}, []contract.BackupID{a, h}},
		{contract.Retention{KeepLast: 3, KeepDaily: 1, KeepMonthly: 2}, []contract.BackupID{a, b, c, h}},
		{contract.Retention{KeepLast: 365}, retentionIDs},
	} {
		kept := keep(retentionIDs, tc.r)
		var got []contract.BackupID
		for _, id := range retentionIDs {
			if kept[id] {
				got = append(got, id)
			}
		}
		if !slices.Equal(got, tc.want) {
			t.Errorf("%+v keeps %v, want %v", tc.r, got, tc.want)
		}
	}
}

// lsfAnswer lists the plan's folder as rclone lsf --max-depth 2 does.
func lsfAnswer(listing string) func([]string) (sysexec.Result, error) {
	return func(args []string) (sysexec.Result, error) {
		if args[0] == "lsf" {
			return sysexec.Result{Stdout: []byte(listing)}, nil
		}
		return sysexec.Result{}, nil
	}
}

func complete(ids ...contract.BackupID) string {
	out := ""
	for _, id := range ids {
		out += holding(string(id), "db-s_shop_main.sql.gz")
	}
	return out
}

// holding is the listing of a whole backup with these objects.
func holding(id string, objects ...string) string {
	out := id + "/\n"
	for _, o := range append(objects, manifestName) {
		out += id + "/" + o + "\n"
	}
	return out
}

// prune prunes the nightly plan after its run id, which made parts.
func prune(e env, r contract.Retention, id contract.BackupID, parts ...contract.BackupPart) error {
	rec := contract.BackupRunRecord{Plan: "nightly", Backup: id}
	for _, p := range parts {
		rec.Parts = append(rec.Parts, contract.BackupPartInfo{Part: p})
	}
	return Prune(context.Background(), e.d, contract.BackupPlanParams{ID: "nightly", Destination: "offsite", Retention: r}, rec)
}

func purged(e env) []string {
	var out []string
	for _, c := range e.rclone.calls {
		if c[0] == "purge" {
			out = append(out, c[1])
		}
	}
	return out
}

// deletions are the rclone calls that delete something, in order.
func deletions(e env) []string {
	var out []string
	for _, c := range e.rclone.calls {
		if c[0] == "purge" || c[0] == "deletefile" {
			out = append(out, strings.Join(c, " "))
		}
	}
	return out
}

// Prune keeps what the rules keep among complete backups and purges the
// rest; the clock is 2026-11-23 03:30 UTC.
func TestRetentionPurgesWhatNoRuleKeeps(t *testing.T) {
	e := newEnv(t)
	e.rclone.answer = lsfAnswer(complete(retentionIDs...))
	if err := prune(e, contract.Retention{KeepLast: 1, KeepDaily: 3}, retentionIDs[0], "db-s_shop_main"); err != nil {
		t.Fatal(err)
	}
	if !slices.Equal(e.rclone.calls[0], []string{"lsf", "--max-depth", "2", "offsite:nightly"}) {
		t.Errorf("listed with %q", e.rclone.calls[0])
	}
	want := []string{"offsite:nightly/20261122T033000Z", "offsite:nightly/20261120T033000Z", "offsite:nightly/20261115T033000Z",
		"offsite:nightly/20261101T033000Z", "offsite:nightly/20261001T033000Z"}
	if got := purged(e); !slices.Equal(got, want) {
		t.Errorf("purged %q, want %q", got, want)
	}
}

// A backup of a run with a failed part lacks that part, so it doesn't use up
// one of the part's copies: each part of the newest backup keeps as many
// copies as the rules ask for. A part no longer in the plan goes with its
// backup.
func TestRetentionCountsEachPartsCopies(t *testing.T) {
	e := newEnv(t)
	const db, blog, old = "db-s_shop_main.sql.gz", "files-blog.tar.gz", "files-gone.tar.gz"
	e.rclone.answer = lsfAnswer(holding("20261123T020000Z", db, blog) +
		holding("20261122T020000Z", db) + holding("20261121T020000Z", db) + holding("20261120T020000Z", db) +
		holding("20261119T020000Z", db, blog, old) + holding("20261118T020000Z", db, blog, old) + holding("20261117T020000Z", db, old))
	if err := prune(e, contract.Retention{KeepLast: 2}, "20261123T020000Z", "db-s_shop_main", "files-blog"); err != nil {
		t.Fatal(err)
	}
	want := []string{"offsite:nightly/20261121T020000Z", "offsite:nightly/20261120T020000Z", "offsite:nightly/20261118T020000Z", "offsite:nightly/20261117T020000Z"}
	if got := purged(e); !slices.Equal(got, want) {
		t.Errorf("purged %q, want %q: two copies of each part stay", got, want)
	}
}

// Backups made while the clock was ahead stay the newest ones. They take no
// place in the rules, and what they hold says nothing about the run that just
// ended.
func TestRetentionGoesByTheRunThatEnded(t *testing.T) {
	const db, blog = "db-s_shop_main.sql.gz", "files-blog.tar.gz"
	for keepLast, want := range map[int][]string{
		1: {"offsite:nightly/20261122T020000Z", "offsite:nightly/20261121T020000Z"},
		2: {"offsite:nightly/20261121T020000Z"},
	} {
		e := newEnv(t)
		e.rclone.answer = lsfAnswer(holding("20270103T020000Z", db) + holding("20270102T020000Z", db, blog) + holding("20270101T020000Z", db, blog) +
			holding("20261123T020000Z", db, blog) + holding("20261122T020000Z", db, blog) + holding("20261121T020000Z", db, blog))
		if err := prune(e, contract.Retention{KeepLast: keepLast}, "20261123T020000Z", "db-s_shop_main", "files-blog"); err != nil {
			t.Fatal(err)
		}
		if got := purged(e); !slices.Equal(got, want) {
			t.Errorf("keep the last %d: purged %q, want %q", keepLast, got, want)
		}
	}
}

// A backup loses its manifest first: whatever a purge that is cut short
// leaves is an incomplete backup, never one that looks whole.
func TestRetentionDeletesTheManifestFirst(t *testing.T) {
	const whole, stale = "offsite:nightly/20261122T020000Z", "offsite:nightly/20261121T020000Z"
	fail := func(code int) (sysexec.Result, error) {
		return sysexec.Result{ExitCode: code}, &sysexec.ExitError{Path: "rclone", Code: code, Stderr: []byte("no")}
	}
	for _, tc := range []struct {
		name  string
		codes map[string]int // rclone's exit by command, 0 when left out
		want  []string
		fails bool
	}{
		{"both work", map[string]int{"deletefile " + stale + "/manifest.json": 4},
			[]string{"deletefile " + whole + "/manifest.json", "purge " + whole, "deletefile " + stale + "/manifest.json", "purge " + stale}, false},
		{"a manifest that can't be deleted", map[string]int{"deletefile " + whole + "/manifest.json": 1},
			[]string{"deletefile " + whole + "/manifest.json", "deletefile " + stale + "/manifest.json", "purge " + stale}, true},
	} {
		e := newEnv(t)
		list := lsfAnswer(complete("20261123T020000Z", "20261122T020000Z") + "20261121T020000Z/\n20261121T020000Z/db-s_shop_main.sql.gz\n")
		e.rclone.answer = func(args []string) (sysexec.Result, error) {
			if code := tc.codes[strings.Join(args, " ")]; code != 0 {
				return fail(code)
			}
			return list(args)
		}
		err := prune(e, contract.Retention{KeepLast: 1}, "20261123T020000Z", "db-s_shop_main")
		if (err != nil) != tc.fails {
			t.Errorf("%s: err = %v", tc.name, err)
		}
		if got := deletions(e); !slices.Equal(got, tc.want) {
			t.Errorf("%s: rclone %q, want %q", tc.name, got, tc.want)
		}
	}
}

// A backup without its manifest never counts toward a rule; one older
// than 24 hours is purged, a newer one may still be running.
func TestRetentionDeletesStaleIncomplete(t *testing.T) {
	e := newEnv(t)
	e.rclone.answer = lsfAnswer(complete("20261123T020000Z") + "20261122T020000Z/\n20261122T020000Z/db-s_shop_main.sql.gz\n" +
		"20261123T010000Z/\n20261123T010000Z/db-s_shop_main.sql.gz\n")
	if err := prune(e, contract.Retention{KeepLast: 5}, "20261123T020000Z", "db-s_shop_main"); err != nil {
		t.Fatal(err)
	}
	if got := purged(e); !slices.Equal(got, []string{"offsite:nightly/20261122T020000Z"}) {
		t.Errorf("purged %q, want only the stale incomplete backup", got)
	}
}

// A run's record goes with its backup once it is older than the log
// retention, whoever deleted the backup and whenever: maintenance keeps the
// records a panel restore needs, so nothing else would delete them.
func TestRetentionDeletesTheOldRecord(t *testing.T) {
	const newest, young, old, stuck, byHand, whole = contract.BackupID("20261123T020000Z"), contract.BackupID("20261122T020000Z"),
		contract.BackupID("20261101T020000Z"), contract.BackupID("20261102T020000Z"), contract.BackupID("20261030T020000Z"), contract.BackupID("20261001T020000Z")
	setup := func(listing string) env {
		e := newEnv(t)
		e.d.Config.LogRetentionDays = 14
		for _, id := range []contract.BackupID{newest, young, old, stuck, byHand, whole} {
			if err := saveRecord(e.d.Paths, contract.BackupRunRecord{Plan: "nightly", Backup: id, Status: contract.BackupSucceeded,
				Parts: []contract.BackupPartInfo{{Part: contract.PanelPart}}}); err != nil {
				t.Fatal(err)
			}
		}
		list := lsfAnswer(listing)
		e.rclone.answer = func(args []string) (sysexec.Result, error) {
			if args[0] == "purge" && strings.HasSuffix(args[1], string(stuck)) {
				return sysexec.Result{ExitCode: 1}, &sysexec.ExitError{Path: "rclone", Code: 1, Stderr: []byte("no")}
			}
			return list(args)
		}
		return e
	}
	records := func(e env) []contract.BackupID {
		rs, err := planRecords(e.d.Paths, "nightly")
		if err != nil {
			t.Fatal(err)
		}
		var ids []contract.BackupID
		for _, r := range rs {
			ids = append(ids, r.Backup)
		}
		return ids
	}

	// byHand is not on the destination any more; the monthly rule keeps whole.
	e := setup(complete(newest, young, old, stuck, whole))
	if err := prune(e, contract.Retention{KeepLast: 1, KeepMonthly: 2}, newest, contract.PanelPart); err == nil {
		t.Error("a backup that can't be deleted gave no error")
	}
	if got, want := records(e), []contract.BackupID{whole, stuck, young, newest}; !slices.Equal(got, want) {
		t.Errorf("records left: %v, want %v", got, want)
	}

	// The young backup's record goes too, once it is old.
	e.d.Now = func() time.Time { return time.Date(2026, 12, 20, 3, 30, 0, 0, time.UTC) }
	e.rclone.answer = lsfAnswer(complete(newest))
	if err := prune(e, contract.Retention{KeepLast: 1}, newest, contract.PanelPart); err != nil {
		t.Fatal(err)
	}
	if got := records(e); !slices.Equal(got, []contract.BackupID{newest}) {
		t.Errorf("records left: %v, want only the newest", got)
	}

	// A list without the backup the run just made isn't believed.
	e = setup(complete(whole))
	if err := prune(e, contract.Retention{KeepLast: 1}, newest, contract.PanelPart); err != nil {
		t.Fatal(err)
	}
	if got := records(e); len(got) != 6 {
		t.Errorf("records left: %v, want all of them", got)
	}
}

// Only names that are backup ids are ever purged, whatever else the
// owner keeps in the plan's folder.
func TestRetentionNeverPurgesNonMatchingNames(t *testing.T) {
	e := newEnv(t)
	e.rclone.answer = lsfAnswer(complete("20261123T020000Z", "20261001T020000Z") +
		"notes/\nnotes/a.txt\nREADME\n20261101T000000Z.bak/\n20261101T000000Z.bak/manifest.json\n20261399T000000Z/\nold/20261001T000000Z/\n")
	if err := prune(e, contract.Retention{KeepLast: 1}, "20261123T020000Z", "db-s_shop_main"); err != nil {
		t.Fatal(err)
	}
	if got := purged(e); !slices.Equal(got, []string{"offsite:nightly/20261001T020000Z"}) {
		t.Errorf("purged %q", got)
	}
}

// A plan folder that doesn't exist yet has no backups.
func TestListBackupsOfNewPlan(t *testing.T) {
	e := newEnv(t)
	e.rclone.answer = func(args []string) (sysexec.Result, error) {
		return sysexec.Result{ExitCode: 3}, &sysexec.ExitError{Path: "rclone", Code: 3, Stderr: []byte("directory not found")}
	}
	got, err := listBackups(context.Background(), e.d, "offsite", "nightly")
	if err != nil || len(got) != 0 {
		t.Errorf("listBackups = %v, %v; want none", got, err)
	}
}
