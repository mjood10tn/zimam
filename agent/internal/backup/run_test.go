package backup

import (
	"context"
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
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
)

const runID = contract.BackupID("20261123T033000Z") // newEnv's clock

// runEnv has planEnv's sites and destination, the nightly plan saved
// (shop's files and s_shop_main), a good dump and a helper with an active
// release. MySQL answers counts, then 0 to every count after them.
func runEnv(t *testing.T, dump sysexec.Script, counts ...sysexec.Script) (env, RunEnv) {
	t.Helper()
	e := planEnv(t, append(counts, dump, rootSQL("0"))...)
	if err := savePlans(e.d.Paths, []contract.BackupPlanParams{*nightlyPlan()}); err != nil {
		t.Fatal(err)
	}
	h := &fakeHelper{data: "site tar", stats: map[string]helper.FileInfo{
		"site/current": {Mode: fs.ModeSymlink | 0o777, Target: "releases/initial"},
	}}
	lookup := func(name string) (helper.Account, error) {
		return helper.Account{Name: name, UID: 1001, GID: 1001, Home: "/home/" + name}, nil
	}
	return e, RunEnv{Helper: h, Lookup: lookup, LogGID: -1}
}

func rcats(e env) []string {
	var out []string
	for _, c := range e.rclone.calls {
		if c[0] == "rcat" {
			out = append(out, c[1])
		}
	}
	return out
}

func readRecord(t *testing.T, e env, id contract.BackupID) contract.BackupRunRecord {
	t.Helper()
	var r contract.BackupRunRecord
	data, err := os.ReadFile(e.d.Paths.BackupRunRecord("nightly", id))
	if err != nil {
		t.Fatal(err)
	}
	if err := contract.DecodeStrict(data, &r); err != nil {
		t.Fatal(err)
	}
	return r
}

func TestRunRecordsEachPart(t *testing.T) {
	e, re := runEnv(t, dumpScript(goodDump, 0))
	res, err := RunPlan(context.Background(), e.d, re, "nightly", contract.TriggerTimer)
	if err != nil {
		t.Fatal(err)
	}
	dir := "offsite:nightly/20261123T033000Z/"
	if got := rcats(e); !slices.Equal(got, []string{dir + "db-s_shop_main.sql.gz", dir + "files-shop.tar.gz", dir + "manifest.json"}) {
		t.Errorf("uploaded %q, want the parts and the manifest last", got)
	}
	if res.Backup != runID || len(res.Parts) != 2 || res.Parts[0].Part != "db-s_shop_main" || res.Parts[1].Part != "files-shop" {
		t.Errorf("result %+v", res)
	}
	rec := readRecord(t, e, runID)
	if rec.Status != contract.BackupSucceeded || rec.Trigger != contract.TriggerTimer || rec.FinishedAt == nil ||
		!slices.Equal(rec.Parts, res.Parts) || rec.Error != "" {
		t.Errorf("record %+v", rec)
	}
	if fi, err := os.Stat(e.d.Paths.BackupRunRecord("nightly", runID)); err != nil || fi.Mode().Perm() != 0o600 {
		t.Errorf("record file %v, %v; want 0600", fi, err)
	}
	log, err := os.ReadFile(e.d.Paths.BackupLog("nightly", runID))
	if err != nil || !strings.Contains(string(log), "Uploaded files-shop") {
		t.Errorf("run log %q, %v", log, err)
	}
	if fi, _ := os.Stat(e.d.Paths.BackupLog("nightly", runID)); fi == nil || fi.Mode().Perm() != 0o640 {
		t.Errorf("run log mode %v, want 0640", fi)
	}
	if h := re.Helper.(*fakeHelper); len(h.archived) != 1 || !slices.Equal(h.archived[0], []string{"s_shop", "site/releases/initial"}) {
		t.Errorf("archived %q", h.archived)
	}
	if !slices.ContainsFunc(e.rclone.calls, func(c []string) bool { return c[0] == "lsf" }) {
		t.Error("the run didn't prune by retention")
	}
}

// failingSites is the helper with sites whose archive stops part way.
type failingSites struct {
	*fakeHelper
	users []string
}

func (f failingSites) ArchiveTree(ctx context.Context, a helper.Account, w io.Writer, paths ...string) error {
	if slices.Contains(f.users, a.Name) {
		io.WriteString(w, "half a tar")
		return fmt.Errorf("as-user archive-tree as %s: disk error", a.Name)
	}
	return f.fakeHelper.ArchiveTree(ctx, a, w, paths...)
}

// widePlan is nightly with three sites, one database and the panel.
func widePlan(t *testing.T, e env) {
	t.Helper()
	plan := nightlyPlan()
	plan.Sites, plan.Panel = []contract.SiteName{"shop", "blog", "docs"}, true
	if err := savePlans(e.d.Paths, []contract.BackupPlanParams{*plan}); err != nil {
		t.Fatal(err)
	}
}

func partNames(parts []contract.BackupPartInfo) []string {
	out := []string{}
	for _, p := range parts {
		out = append(out, string(p.Part))
	}
	return out
}

func deletedObjects(e env) []string {
	var out []string
	for _, c := range e.rclone.calls {
		if c[0] == "deletefile" {
			out = append(out, c[1])
		}
	}
	return out
}

// A site or database that can't be backed up fails its own part: the run
// goes on, and the backup keeps the parts that passed under a manifest that
// lists only those. The run still counts as failed, says which parts are
// missing, and deletes no older backup.
func TestAFailedPartLeavesTheOthers(t *testing.T) {
	dir := "offsite:nightly/20261123T033000Z/"
	all := []string{"db-s_shop_main", "files-shop", "files-blog", "files-docs", "panel"}
	good, down := dumpScript(goodDump, 0), rootSQL("")
	down.Result = sysexec.Result{ExitCode: 1, Stderr: []byte("ERROR 2002 (HY000): Can't connect to local MySQL server through socket")}
	for _, tc := range []struct {
		name    string
		dump    sysexec.Script
		counts  []sysexec.Script
		users   []string
		failed  []string
		deleted []string
		want    []string // in the error
		refused string   // an object the destination takes no upload of
	}{
		{"a site in the middle", good, nil, []string{"s_blog"}, []string{"files-blog"}, []string{"files-blog.tar.gz"}, []string{"1 of 5 parts failed: files-blog.", "as s_blog: disk error"}, ""},
		{"the panel", good, nil, []string{"zimam"}, []string{"panel"}, []string{"panel.tar.gz"}, []string{"1 of 5 parts failed: panel."}, ""},
		{"a site and the database", dumpScript(shortDump, 0), nil, []string{"s_blog"}, []string{"db-s_shop_main", "files-blog"},
			[]string{"db-s_shop_main.sql.gz", "files-blog.tar.gz"}, []string{"2 of 5 parts failed: db-s_shop_main, files-blog.", "-- Dump completed", "disk error"}, ""},
		{"MySQL down", good, []sysexec.Script{down}, nil, []string{"db-s_shop_main"}, nil, []string{"1 of 5 parts failed: db-s_shop_main.", "MySQL isn't running"}, ""},
		{"a site too large for the destination", good, nil, nil, []string{"files-blog"}, []string{"files-blog.tar.gz"},
			[]string{"1 of 5 parts failed: files-blog.", "uploading", "quota exceeded"}, "files-blog.tar.gz"},
	} {
		t.Run(tc.name, func(t *testing.T) {
			e, re := runEnv(t, tc.dump, tc.counts...)
			widePlan(t, e)
			e.fake.Add(sysexec.Script{Path: "/usr/sbin/runuser", Args: []string{"-u", "zimam", "--", "/usr/bin/php8.4", e.d.Paths.PanelCurrent() + "/artisan",
				"zimam:snapshot-db", e.d.Paths.PanelSharedDir() + "/zimam-backup.sqlite"}})
			e.d.Config.PanelPHP = "8.4"
			re.Helper = failingSites{re.Helper.(*fakeHelper), tc.users}
			e.rclone.answer = func(args []string) (sysexec.Result, error) {
				if args[0] == "rcat" && args[1] == dir+tc.refused {
					return sysexec.Result{ExitCode: 1}, &sysexec.ExitError{Path: "rclone", Code: 1, Stderr: []byte("quota exceeded")}
				}
				return sysexec.Result{}, nil
			}
			res, err := RunPlan(context.Background(), e.d, re, "nightly", contract.TriggerTimer)
			if err == nil {
				t.Fatal("the run passed")
			}
			passed := slices.DeleteFunc(slices.Clone(all), func(p string) bool { return slices.Contains(tc.failed, p) })
			rec := readRecord(t, e, runID)
			if rec.Status != contract.BackupFailed || rec.FinishedAt == nil || !slices.Equal(partNames(rec.Parts), passed) {
				t.Errorf("record %+v, want failed with %q", rec, passed)
			}
			for _, want := range tc.want {
				if !strings.Contains(err.Error(), want) || !strings.Contains(rec.Error, want) {
					t.Errorf("error %q, record's %q; want %q", err, rec.Error, want)
				}
			}
			if ups := rcats(e); len(ups) == 0 || ups[len(ups)-1] != dir+"manifest.json" {
				t.Fatalf("uploaded %q, want the manifest last", ups)
			}
			var m Manifest
			for i, c := range e.rclone.calls {
				if c[0] == "rcat" && c[1] == dir+"manifest.json" {
					if err := contract.DecodeStrict([]byte(e.rclone.stdins[i]), &m); err != nil {
						t.Fatal(err)
					}
				}
			}
			if !slices.Equal(m.Parts, rec.Parts) {
				t.Errorf("the manifest lists %q, the record %q", partNames(m.Parts), partNames(rec.Parts))
			}
			var deleted []string
			for _, o := range tc.deleted {
				deleted = append(deleted, dir+o)
			}
			if got := deletedObjects(e); !slices.Equal(got, deleted) {
				t.Errorf("deleted %q, want only %q", got, deleted)
			}
			if got := purged(e); len(got) != 0 {
				t.Errorf("purged %q", got)
			}
			if n := strings.Count(strings.Join(e.rclone.commands(), " "), "lsf"); n != 1 {
				t.Errorf("listed the destination %d times: a run with a failed part must not prune", n)
			}
			if len(res.Parts) != 0 {
				t.Errorf("result %+v", res)
			}
		})
	}
}

// A run whose every part failed leaves nothing on the destination, and its
// record lists no part.
func TestARunWithoutAGoodPartIsPurged(t *testing.T) {
	e, re := runEnv(t, dumpScript(shortDump, 0))
	re.Helper.(*fakeHelper).err = errors.New("as-user archive-tree as s_shop: disk error")
	_, err := RunPlan(context.Background(), e.d, re, "nightly", contract.TriggerPanel)
	if err == nil || !strings.Contains(err.Error(), "All 2 parts failed: db-s_shop_main, files-shop.") || !strings.Contains(err.Error(), "disk error") {
		t.Fatalf("err = %v", err)
	}
	nothingLeft(t, e)
	if rec := readRecord(t, e, runID); rec.Trigger != contract.TriggerPanel || rec.Error != err.Error() {
		t.Errorf("record %+v", rec)
	}
}

// nothingLeft checks a run that purged its whole backup.
func nothingLeft(t *testing.T, e env) {
	t.Helper()
	if slices.Contains(rcats(e), "offsite:nightly/20261123T033000Z/manifest.json") {
		t.Error("the run uploaded a manifest")
	}
	const dir = "offsite:nightly/20261123T033000Z"
	if got := purged(e); !slices.Equal(got, []string{dir}) {
		t.Errorf("purged %q, want the failed backup's folder", got)
	}
	if got := deletions(e); len(got) < 2 || !slices.Equal(got[len(got)-2:], []string{"deletefile " + dir + "/manifest.json", "purge " + dir}) {
		t.Errorf("rclone %q, want the manifest deleted before the folder", got)
	}
	rec := readRecord(t, e, runID)
	if rec.Status != contract.BackupFailed || rec.FinishedAt == nil || rec.Parts == nil || len(rec.Parts) != 0 {
		t.Errorf("record %+v, want failed without parts", rec)
	}
}

// A failed part whose object can't be deleted ends the run at once, whatever
// made the part fail: the destination doesn't answer, and nothing says it
// still holds the parts it took, so they are purged with the rest. A
// manifest that can't be uploaded does the same.
func TestADestinationFailurePurgesTheBackup(t *testing.T) {
	for _, tc := range []struct {
		name string
		fail func(args []string) bool
		site error
		ups  int // uploads tried
	}{
		{"an upload and its clean-up", func(a []string) bool {
			return a[0] != "purge" && strings.HasSuffix(a[1], "files-shop.tar.gz")
		}, nil, 2},
		{"on the manifest", func(a []string) bool { return a[0] == "rcat" && strings.HasSuffix(a[1], "manifest.json") }, nil, 6},
		{"deleting a failed part", func(a []string) bool { return a[0] == "deletefile" && strings.HasSuffix(a[1], ".tar.gz") }, errors.New("disk error"), 2},
	} {
		t.Run(tc.name, func(t *testing.T) {
			e, re := runEnv(t, dumpScript(goodDump, 0))
			plan := nightlyPlan()
			plan.Sites = []contract.SiteName{"shop", "blog", "docs", "news"}
			if err := savePlans(e.d.Paths, []contract.BackupPlanParams{*plan}); err != nil {
				t.Fatal(err)
			}
			re.Helper.(*fakeHelper).err = tc.site
			e.rclone.answer = func(args []string) (sysexec.Result, error) {
				if tc.fail(args) {
					return sysexec.Result{ExitCode: 1}, &sysexec.ExitError{Path: "rclone", Code: 1, Stderr: []byte("connection reset")}
				}
				return sysexec.Result{}, nil
			}
			_, err := RunPlan(context.Background(), e.d, re, "nightly", contract.TriggerTimer)
			if err == nil || !strings.Contains(err.Error(), "connection reset") {
				t.Fatalf("err = %v, want the destination's failure", err)
			}
			if got := rcats(e); len(got) != tc.ups {
				t.Errorf("uploaded %q, want %d uploads", got, tc.ups)
			}
			rec := readRecord(t, e, runID)
			if got := purged(e); !slices.Equal(got, []string{"offsite:nightly/20261123T033000Z"}) || rec.Status != contract.BackupFailed || len(rec.Parts) != 0 {
				t.Errorf("purged %q, record %+v; want the whole backup gone", got, rec)
			}
		})
	}
}

// A cancelled run is not a run with a failed part: it stops, and what it
// uploaded is purged.
func TestACancelledRunIsPurged(t *testing.T) {
	e, re := runEnv(t, dumpScript(goodDump, 0))
	widePlan(t, e)
	ctx, cancel := context.WithTimeout(context.Background(), time.Hour)
	defer cancel()
	re.Helper = cancellingHelper{re.Helper.(*fakeHelper), "s_blog", cancel}
	if _, err := RunPlan(ctx, e.d, re, "nightly", contract.TriggerPanel); !errors.Is(err, context.Canceled) {
		t.Fatalf("err = %v, want context canceled", err)
	}
	if got := rcats(e); slices.Contains(got, "offsite:nightly/20261123T033000Z/files-docs.tar.gz") {
		t.Errorf("uploaded %q after the cancel", got)
	}
	nothingLeft(t, e)
}

// cancellingHelper cancels the run part way through a user's archive, and
// fails then, as the real one does.
type cancellingHelper struct {
	*fakeHelper
	user   string
	cancel func()
}

func (h cancellingHelper) ArchiveTree(ctx context.Context, a helper.Account, w io.Writer, paths ...string) error {
	if a.Name == h.user {
		io.WriteString(w, "half a tar")
		h.cancel()
		return stall(ctx)
	}
	return h.fakeHelper.ArchiveTree(ctx, a, w, paths...)
}

// stall is a program that hangs: it ends when its context does.
func stall(ctx context.Context) error {
	<-ctx.Done()
	return ctx.Err()
}

// stalledStat is the helper when it hangs on a user's home.
type stalledStat struct {
	*fakeHelper
	user string
}

func (h stalledStat) Stat(ctx context.Context, a helper.Account, name string) (helper.FileInfo, error) {
	if a.Name == h.user {
		return helper.FileInfo{}, stall(ctx)
	}
	return h.fakeHelper.Stat(ctx, a, name)
}

func shortReserve(t *testing.T, d time.Duration) {
	old := endReserve
	endReserve = d
	t.Cleanup(func() { endReserve = old })
}

// A part that hangs, at any step of it, uses up its own time only: it fails,
// what it uploaded is deleted, and the parts after it and the manifest still
// have time.
func TestAStalledPartTimesOutAlone(t *testing.T) {
	shortReserve(t, 300*time.Millisecond)
	dir := "offsite:nightly/20261123T033000Z/"
	const db, shop, blog = "db-s_shop_main", "files-shop", "files-blog"
	stallProgram := func(path string) func(*env, *RunEnv) {
		return func(e *env, _ *RunEnv) {
			run := e.d.Run
			e.d.Run = runnerFunc(func(ctx context.Context, c sysexec.Cmd) (sysexec.Result, error) {
				if c.Path != path {
					return run.Run(ctx, c)
				}
				if c.Stdout != nil {
					io.WriteString(c.Stdout, "-- MySQL dump")
				}
				return sysexec.Result{}, stall(ctx)
			})
		}
	}
	for _, tc := range []struct {
		name    string
		stall   func(*env, *RunEnv)
		failed  string
		passed  []string
		deleted []string
	}{
		{"the check before a dump", stallProgram("/usr/bin/mysql"), db, []string{shop, blog}, nil},
		{"a dump", stallProgram(mysqldumpPath), db, []string{shop, blog}, []string{dir + db + ".sql.gz"}},
		{"an upload", func(*env, *RunEnv) {
			run := rcloneRun
			rcloneRun = func(ctx context.Context, d sysexec.Deps, stdin io.Reader, args ...string) (sysexec.Result, error) {
				if args[0] == "rcat" && args[1] == dir+db+".sql.gz" {
					return sysexec.Result{}, stall(ctx)
				}
				return run(ctx, d, stdin, args...)
			}
		}, db, []string{shop, blog}, []string{dir + db + ".sql.gz"}},
		{"the look at a site", func(_ *env, re *RunEnv) { re.Helper = stalledStat{re.Helper.(*fakeHelper), "s_shop"} }, shop, []string{db, blog}, nil},
	} {
		t.Run(tc.name, func(t *testing.T) {
			e, re := runEnv(t, dumpScript(goodDump, 0))
			plan := nightlyPlan()
			plan.Sites = []contract.SiteName{"shop", "blog"}
			if err := savePlans(e.d.Paths, []contract.BackupPlanParams{*plan}); err != nil {
				t.Fatal(err)
			}
			tc.stall(&e, &re)
			ctx, cancel := context.WithTimeout(context.Background(), time.Second)
			defer cancel()
			_, err := RunPlan(ctx, e.d, re, "nightly", contract.TriggerTimer)
			if err == nil || !strings.HasPrefix(err.Error(), "1 of 3 parts failed: "+tc.failed+".") || !strings.Contains(err.Error(), tc.failed+": it took longer than the ") {
				t.Errorf("err = %v, want %s out of time", err, tc.failed)
			}
			if ctx.Err() != nil {
				t.Error("the stalled part used up the run's time")
			}
			if rec := readRecord(t, e, runID); rec.Status != contract.BackupFailed || !slices.Equal(partNames(rec.Parts), tc.passed) {
				t.Errorf("record %+v, want failed with %q", rec, tc.passed)
			}
			if !slices.Contains(rcats(e), dir+"manifest.json") || len(purged(e)) != 0 || !slices.Equal(deletedObjects(e), tc.deleted) {
				t.Errorf("uploaded %q, purged %q, deleted %q; want the manifest, nothing and %q", rcats(e), purged(e), deletedObjects(e), tc.deleted)
			}
		})
	}
}

// A run whose own time ends is purged, like a cancelled one.
func TestARunOutOfTimeIsPurged(t *testing.T) {
	shortReserve(t, 100*time.Millisecond)
	e, re := runEnv(t, dumpScript(goodDump, 0))
	run := rcloneRun
	rcloneRun = func(ctx context.Context, d sysexec.Deps, stdin io.Reader, args ...string) (sysexec.Result, error) {
		if args[0] == "rcat" && strings.HasSuffix(args[1], manifestName) {
			return sysexec.Result{}, stall(ctx)
		}
		return run(ctx, d, stdin, args...)
	}
	ctx, cancel := context.WithTimeout(context.Background(), 400*time.Millisecond)
	defer cancel()
	if _, err := RunPlan(ctx, e.d, re, "nightly", contract.TriggerTimer); !errors.Is(err, context.DeadlineExceeded) {
		t.Errorf("err = %v, want the deadline", err)
	}
	nothingLeft(t, e)
}

// Every part is sure of half an equal share of the time, and may use what
// the parts before it left.
func TestPartLimit(t *testing.T) {
	for _, tc := range []struct {
		name         string
		left, total  time.Duration
		after, parts int
		want         time.Duration
	}{
		{"the first of four", 6 * time.Hour, 6 * time.Hour, 3, 4, 3*time.Hour + 45*time.Minute},
		{"the second, after one that used all its time", 2*time.Hour + 15*time.Minute, 6 * time.Hour, 2, 4, 45 * time.Minute},
		{"the second, after one that was quick", 6 * time.Hour, 6 * time.Hour, 2, 4, 4*time.Hour + 30*time.Minute},
		{"the last, after three that used all their time", 45 * time.Minute, 6 * time.Hour, 0, 4, 45 * time.Minute},
		{"the first of 151", 6 * time.Hour, 6 * time.Hour, 150, 151, 6*time.Hour - 150*6*time.Hour/302},
		{"no time left", 10 * time.Minute, 6 * time.Hour, 1, 4, 0},
	} {
		if got := partLimit(tc.left, tc.total, tc.after, tc.parts); got != tc.want {
			t.Errorf("%s: %s, want %s", tc.name, got, tc.want)
		}
	}
}

// The error names every failed part first, then says why. With many of them it
// gives the first reasons only.
func TestPartsErrorNamesEveryPart(t *testing.T) {
	down := conflict("MySQL isn't running. Start it and try again.")
	disk := errors.New("files-shop: disk error")
	for _, tc := range []struct {
		failed []partFailure
		passed int
		want   string
	}{
		{[]partFailure{{"files-shop", disk}}, 0, "files-shop: disk error"},
		{[]partFailure{{"db-s_a", down}}, 2, "1 of 3 parts failed: db-s_a. The rest was backed up. Reason: MySQL isn't running. Start it and try again."},
		{[]partFailure{{"db-s_a", down}, {"db-s_b", down}}, 0, "All 2 parts failed: db-s_a, db-s_b. Reason: MySQL isn't running. Start it and try again."},
		{[]partFailure{{"db-s_a", conflict("the database s_a has 1 event(s)")}, {"files-shop", disk}}, 1,
			"2 of 3 parts failed: db-s_a, files-shop. The rest was backed up. Reasons: the database s_a has 1 event(s); files-shop: disk error."},
	} {
		if got := partsError(tc.failed, tc.passed).Error(); got != tc.want {
			t.Errorf("error %q, want %q", got, tc.want)
		}
	}
	var failed []partFailure
	for i := range 150 {
		p := contract.BackupPart(fmt.Sprintf("files-site%d", i))
		failed = append(failed, partFailure{p, fmt.Errorf("%s: %s", p, strings.Repeat("x", 500))})
	}
	got := partsError(failed, 3).Error()
	if !strings.HasPrefix(got, "150 of 153 parts failed: files-site0, files-site1, ") || !strings.Contains(got, ", files-site149. The rest was backed up.") {
		t.Errorf("error %.200q", got)
	}
	if len(got) > 8<<10 || !strings.HasSuffix(got, "; the run's log has the others.") {
		t.Errorf("%d bytes, ending %q", len(got), got[len(got)-100:])
	}
}

// A timer run and a panel run of one plan never overlap; nor does deleting
// a plan while it runs.
func TestOverlappingRunsRefused(t *testing.T) {
	e, re := runEnv(t, dumpScript(goodDump, 0))
	unlock, ok, err := sysexec.TryLock(e.d.Paths.BackupLock("nightly"))
	if err != nil || !ok {
		t.Fatal(err)
	}
	defer unlock()
	shortTimerWait(t, 100*time.Millisecond)
	_, err = RunPlan(context.Background(), e.d, re, "nightly", contract.TriggerTimer)
	var ae *contract.AgentError
	if !errors.As(err, &ae) || ae.Code != contract.ErrBusy {
		t.Fatalf("err = %v, want busy", err)
	}
	if _, err := os.Stat(e.d.Paths.BackupRunsDir("nightly")); !errors.Is(err, fs.ErrNotExist) {
		t.Error("a refused run wrote a record")
	}
	if _, err := DeletePlan(context.Background(), e.d, "nightly"); !errors.As(err, &ae) || ae.Code != contract.ErrBusy {
		t.Errorf("deleting a running plan: %v, want busy", err)
	}
}

func shortTimerWait(t *testing.T, d time.Duration) {
	t.Helper()
	old := timerLockWait
	timerLockWait = d
	t.Cleanup(func() { timerLockWait = old })
}

// The timer's run waits out an edit of its destination, which holds the lock
// for a moment, and then reads the plan as it is now. The panel's answers at
// once.
func TestTimerRunWaitsForTheLock(t *testing.T) {
	e, re := runEnv(t, dumpScript(goodDump, 0))
	shortTimerWait(t, 10*time.Second)
	unlock := lockPlan(t, e.d.Paths, "nightly")
	start := time.Now()
	_, err := RunPlan(context.Background(), e.d, re, "nightly", contract.TriggerPanel)
	var ae *contract.AgentError
	if !errors.As(err, &ae) || ae.Code != contract.ErrBusy || time.Since(start) > 5*time.Second {
		t.Fatalf("panel run: %v after %s, want busy at once", err, time.Since(start))
	}
	changed := *nightlyPlan()
	changed.Sites = nil
	done := make(chan error, 1)
	go func() {
		time.Sleep(200 * time.Millisecond)
		err := savePlans(e.d.Paths, []contract.BackupPlanParams{changed})
		unlock()
		done <- err
	}()
	res, err := RunPlan(context.Background(), e.d, re, "nightly", contract.TriggerTimer)
	if serr := <-done; serr != nil {
		t.Fatal(serr)
	}
	if err != nil {
		t.Fatal(err)
	}
	if len(res.Parts) != 1 || res.Parts[0].Part != "db-s_shop_main" {
		t.Errorf("parts %+v, want the plan as it was saved during the wait", res.Parts)
	}
}

// A clock set back can give an id a backup already has: the run fails
// before it uploads anything, and never touches the older record.
func TestRunRefusesExistingBackupID(t *testing.T) {
	e, re := runEnv(t, dumpScript(goodDump, 0))
	e.rclone.answer = lsfAnswer(complete(runID))
	if _, err := RunPlan(context.Background(), e.d, re, "nightly", contract.TriggerTimer); err == nil || !strings.Contains(err.Error(), string(runID)) {
		t.Fatalf("err = %v, want the id named", err)
	}
	if got := rcats(e); len(got) != 0 || len(purged(e)) != 0 {
		t.Errorf("uploaded %q, purged %q; want nothing", got, purged(e))
	}

	e, re = runEnv(t, dumpScript(goodDump, 0))
	old := []byte(`{"plan":"nightly","backup":"20261123T033000Z","trigger":"panel","status":"succeeded","parts":[],"started_at":"2026-11-23T03:30:00Z"}`)
	os.MkdirAll(e.d.Paths.BackupRunsDir("nightly"), 0o700)
	os.WriteFile(e.d.Paths.BackupRunRecord("nightly", runID), old, 0o600)
	if _, err := RunPlan(context.Background(), e.d, re, "nightly", contract.TriggerTimer); err == nil {
		t.Fatal("a run with a recorded id passed")
	}
	if got, _ := os.ReadFile(e.d.Paths.BackupRunRecord("nightly", runID)); string(got) != string(old) {
		t.Errorf("the older record changed: %s", got)
	}
}

// mysqldump never finishes a database with an event that has ;; in its
// code, name or comment, so that database is never dumped, and the others
// are.
func TestRunSkipsADatabaseMysqldumpCantDump(t *testing.T) {
	e, re := runEnv(t, dumpScript(goodDump, 0), rootSQL("1"), rootSQL("0"))
	plan := nightlyPlan()
	plan.Databases = []contract.DatabaseName{"s_shop_logs", "s_shop_main"}
	if err := savePlans(e.d.Paths, []contract.BackupPlanParams{*plan}); err != nil {
		t.Fatal(err)
	}
	_, err := RunPlan(context.Background(), e.d, re, "nightly", contract.TriggerTimer)
	rec := readRecord(t, e, runID)
	for _, want := range []string{"s_shop_logs", "code, name or comment", ";;", "change or drop"} {
		if err == nil || !strings.Contains(err.Error(), want) || !strings.Contains(rec.Error, want) {
			t.Errorf("error %v, record %q; want %q", err, rec.Error, want)
		}
	}
	if rec.Status != contract.BackupFailed || !slices.Equal(partNames(rec.Parts), []string{"db-s_shop_main", "files-shop"}) {
		t.Errorf("record %+v", rec)
	}
	if got := dumps(e); len(got) != 1 || !slices.Contains(got[0].Args, "s_shop_main") {
		t.Errorf("dumps %+v, want s_shop_main's only", got)
	}
}

// A plan with nothing but a database keeps the refusal's code and words when
// MySQL isn't running, and uploads nothing.
func TestRunWithMySQLDownIsConflict(t *testing.T) {
	down := rootSQL("")
	down.Result = sysexec.Result{ExitCode: 1, Stderr: []byte("ERROR 2002 (HY000): Can't connect to local MySQL server through socket")}
	e, re := runEnv(t, dumpScript(goodDump, 0), down)
	plan := nightlyPlan()
	plan.Sites = nil
	if err := savePlans(e.d.Paths, []contract.BackupPlanParams{*plan}); err != nil {
		t.Fatal(err)
	}
	_, err := RunPlan(context.Background(), e.d, re, "nightly", contract.TriggerTimer)
	var ae *contract.AgentError
	if !errors.As(err, &ae) || ae.Code != contract.ErrConflict || !strings.Contains(ae.Message, "MySQL isn't running") {
		t.Fatalf("err = %v, want conflict", err)
	}
	if len(dumps(e)) != 0 || len(rcats(e)) != 0 {
		t.Errorf("dumped or uploaded %q with MySQL down", rcats(e))
	}
}

// A plan without databases never asks MySQL about events.
func TestRunWithoutDatabasesChecksNoEvents(t *testing.T) {
	e, re := runEnv(t, dumpScript(goodDump, 0))
	plan := nightlyPlan()
	plan.Databases = nil
	if err := savePlans(e.d.Paths, []contract.BackupPlanParams{*plan}); err != nil {
		t.Fatal(err)
	}
	if _, err := RunPlan(context.Background(), e.d, re, "nightly", contract.TriggerTimer); err != nil {
		t.Fatal(err)
	}
	if got := mysqlCalls(e); len(got) != 0 {
		t.Errorf("a plan without databases ran %q", got[0].Stdin)
	}
}

func dumps(e env) []sysexec.Call {
	var out []sysexec.Call
	for _, c := range e.fake.Calls() {
		if c.Path == mysqldumpPath {
			out = append(out, c)
		}
	}
	return out
}

// A record a killed run left as running is marked failed by the plan's
// next run, which holds the lock, so nothing else is running.
func TestRunMarksStaleRunningRecordFailed(t *testing.T) {
	e, re := runEnv(t, dumpScript(goodDump, 0))
	stale := contract.BackupRunRecord{Plan: "nightly", Backup: "20261122T033000Z", Trigger: contract.TriggerTimer,
		Status: contract.BackupRunning, Parts: []contract.BackupPartInfo{partInfo("db-s_shop_main", nil)}, StartedAt: time.Date(2026, 11, 22, 3, 30, 0, 0, time.UTC)}
	if err := saveRecord(e.d.Paths, stale); err != nil {
		t.Fatal(err)
	}
	if _, err := RunPlan(context.Background(), e.d, re, "nightly", contract.TriggerTimer); err != nil {
		t.Fatal(err)
	}
	if r := readRecord(t, e, "20261122T033000Z"); r.Status != contract.BackupFailed || r.Error == "" || len(r.Parts) != 0 {
		t.Errorf("stale record %+v, want failed without parts: it never got its manifest", r)
	}
}

func TestRunsListsRecordsSince(t *testing.T) {
	e := newEnv(t)
	at := func(h int) time.Time { return time.Date(2026, 11, 23, h, 0, 0, 0, time.UTC) }
	for _, r := range []contract.BackupRunRecord{
		{Plan: "nightly", Backup: "20261123T010000Z", Status: contract.BackupSucceeded, StartedAt: at(1)},
		{Plan: "weekly", Backup: "20261123T020000Z", Status: contract.BackupFailed, StartedAt: at(2)},
		{Plan: "nightly", Backup: "20261123T030000Z", Status: contract.BackupRunning, StartedAt: at(3)},
	} {
		r.Trigger, r.Parts = contract.TriggerTimer, []contract.BackupPartInfo{}
		if err := saveRecord(e.d.Paths, r); err != nil {
			t.Fatal(err)
		}
	}
	ids := func(res contract.BackupRunsResult) (out []string) {
		for _, r := range res.Runs {
			out = append(out, string(r.Plan)+"/"+string(r.Backup))
		}
		return out
	}
	all, err := Runs(e.d.Paths, "", "")
	if err != nil || !slices.Equal(ids(all), []string{"nightly/20261123T010000Z", "weekly/20261123T020000Z", "nightly/20261123T030000Z"}) {
		t.Errorf("all runs %q, %v", ids(all), err)
	}
	if got, _ := Runs(e.d.Paths, "nightly", "20261123T010000Z"); !slices.Equal(ids(got), []string{"nightly/20261123T030000Z"}) {
		t.Errorf("nightly since 01:00: %q", ids(got))
	}
	if got, err := Runs(e.d.Paths, "gone", ""); err != nil || got.Runs == nil || len(got.Runs) != 0 {
		t.Errorf("a plan without records: %+v, %v; want an empty list", got, err)
	}
}

// maxReply is the longest answer the panel's client reads.
const maxReply = 1 << 20

// bigParts are the parts of the largest plan: 50 sites and 100 databases.
func bigParts() []contract.BackupPartInfo {
	parts := make([]contract.BackupPartInfo, 150)
	for i := range parts {
		parts[i] = partInfo(contract.BackupPart(fmt.Sprintf("db-s_%s_%03d", strings.Repeat("x", 40), i)), []byte{byte(i)})
	}
	return parts
}

// The panel's client refuses an answer over 1 MiB, so a server with more
// records than fit answers the oldest ones, whole, and the panel asks again
// from the last id. Runs of two plans that started in the same second stay
// in one answer: a second question from their id would skip the rest.
func TestRunsAnswersInPagesUnderTheClientsLimit(t *testing.T) {
	e := newEnv(t)
	start := time.Date(2026, 11, 23, 0, 0, 0, 0, time.UTC)
	want := map[string]bool{}
	for i := range 60 {
		id := contract.BackupID(start.Add(time.Duration(i) * time.Hour).Format(idLayout))
		for _, plan := range []contract.PlanID{"nightly", "weekly"} {
			want[string(plan)+"/"+string(id)] = true
			if err := saveRecord(e.d.Paths, contract.BackupRunRecord{Plan: plan, Backup: id, Trigger: contract.TriggerTimer, Status: contract.BackupSucceeded, Parts: bigParts()}); err != nil {
				t.Fatal(err)
			}
		}
	}
	since, pages := contract.BackupID(""), 0
	for {
		res, err := Runs(e.d.Paths, "", since)
		if err != nil {
			t.Fatal(err)
		}
		b, err := json.Marshal(res)
		if err != nil {
			t.Fatal(err)
		}
		if len(b) > maxReply-64<<10 {
			t.Fatalf("an answer of %d bytes", len(b))
		}
		if len(res.Runs) == 0 {
			break
		}
		pages++
		for _, r := range res.Runs {
			key := string(r.Plan) + "/" + string(r.Backup)
			if !want[key] {
				t.Errorf("%s came twice", key)
			}
			delete(want, key)
			since = r.Backup
		}
	}
	if len(want) != 0 || pages < 2 {
		t.Errorf("%d records never came, in %d pages", len(want), pages)
	}
}
