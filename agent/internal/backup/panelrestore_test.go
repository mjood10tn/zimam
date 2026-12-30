package backup

import (
	"archive/tar"
	"bytes"
	"compress/gzip"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"io/fs"
	"os"
	"path"
	"path/filepath"
	"slices"
	"strings"
	"sync"
	"testing"
	"time"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/helper"
	"github.com/mjood10tn/zimam/agent/internal/jobs"
	"github.com/mjood10tn/zimam/agent/internal/paths"
	"github.com/mjood10tn/zimam/agent/internal/release"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
)

const panelID = contract.BackupID("20261220T020000Z")

// panelHome is zimam's home for a panel restore: files by name, relative to
// the home, with their content. Moves and removals are recorded in order.
type panelHome struct {
	mu       sync.Mutex
	files    map[string]string
	modes    map[string]fs.FileMode
	order    *[]string
	extracts int
	endless  []string // removals nothing ends: neither a deadline nor a stop
}

func (h *panelHome) log(s string) { *h.order = append(*h.order, s) }

func (h *panelHome) Stat(_ context.Context, _ helper.Account, name string) (helper.FileInfo, error) {
	h.mu.Lock()
	defer h.mu.Unlock()
	data, ok := h.files[name]
	if !ok {
		return helper.FileInfo{}, fs.ErrNotExist
	}
	return helper.FileInfo{Name: path.Base(name), Size: int64(len(data)), Mode: h.modes[name]}, nil
}

func (h *panelHome) Mkdir(context.Context, helper.Account, string, fs.FileMode) error { return nil }

func (h *panelHome) ExtractTar(_ context.Context, _ helper.Account, dest string, tarball io.Reader, _ helper.ExtractLimits) error {
	zr, err := gzip.NewReader(tarball)
	if err != nil {
		return err
	}
	tr := tar.NewReader(zr)
	h.mu.Lock()
	defer h.mu.Unlock()
	h.extracts++
	h.log("extract")
	for {
		hd, err := tr.Next()
		if err == io.EOF {
			return nil
		}
		if err != nil {
			return err
		}
		b, _ := io.ReadAll(tr)
		h.files[dest+"/"+hd.Name] = string(b)
		h.modes[dest+"/"+hd.Name] = 0o640
	}
}

func (h *panelHome) RemoveTree(ctx context.Context, _ helper.Account, name string) error {
	h.mu.Lock()
	defer h.mu.Unlock()
	if ctx.Done() == nil {
		h.endless = append(h.endless, name)
	}
	found := false
	for f := range h.files {
		if f == name || strings.HasPrefix(f, name+"/") {
			delete(h.files, f)
			found = true
		}
	}
	if !found {
		return fs.ErrNotExist
	}
	return nil
}

func (h *panelHome) Rename(_ context.Context, _ helper.Account, from, to string) error {
	h.mu.Lock()
	defer h.mu.Unlock()
	data, ok := h.files[from]
	if !ok {
		return fs.ErrNotExist
	}
	h.log("rename " + strings.TrimPrefix(from, panelRestoreDir+"/") + " -> " + strings.TrimPrefix(to, panelRestoreDir+"/"))
	h.files[to], h.modes[to] = data, h.modes[from]
	delete(h.files, from)
	return nil
}

func (h *panelHome) Chmod(_ context.Context, _ helper.Account, name string, mode fs.FileMode) error {
	h.mu.Lock()
	defer h.mu.Unlock()
	if _, ok := h.files[name]; !ok {
		return fs.ErrNotExist
	}
	h.modes[name] = mode
	return nil
}

func (h *panelHome) List(_ context.Context, _ helper.Account, dir string) (helper.Listing, error) {
	h.mu.Lock()
	defer h.mu.Unlock()
	var l helper.Listing
	seen := map[string]bool{}
	for f := range h.files {
		rest, ok := strings.CutPrefix(f, dir+"/")
		if !ok {
			continue
		}
		name, _, isDir := strings.Cut(rest, "/")
		if !seen[name] {
			seen[name] = true
			info := helper.FileInfo{Name: name, Mode: 0o600, Size: int64(len(h.files[f]))}
			if isDir {
				info.Mode, info.Size = fs.ModeDir|0o700, 0
			}
			l.Entries = append(l.Entries, info)
		}
	}
	return l, nil
}

// kept are the kept databases in the restore folder.
func (h *panelHome) kept() []string {
	h.mu.Lock()
	defer h.mu.Unlock()
	var out []string
	for f := range h.files {
		if rest, ok := strings.CutPrefix(f, panelRestoreDir+"/"+keptPrefix); ok && !strings.Contains(rest, "/") {
			out = append(out, keptPrefix+rest)
		}
	}
	slices.Sort(out)
	return out
}

func (h *panelHome) live() string {
	h.mu.Lock()
	defer h.mu.Unlock()
	return h.files[panelDatabase]
}

// panelRunner answers the panel's artisan commands, the checkpoint and
// systemctl, and records them in order by a short name. zimam:snapshot-db
// copies the live database to its path.
type panelRunner struct {
	d       *sysexec.Deps
	home    *panelHome
	answers map[string]sysexec.Result // by short name; exit code 0 otherwise
	calls   []sysexec.Cmd
}

func (r *panelRunner) Run(_ context.Context, c sysexec.Cmd) (sysexec.Result, error) {
	r.calls = append(r.calls, c)
	name := ""
	switch {
	case c.Path == "/usr/bin/systemctl":
		name = map[string]string{"stop": "stop units", "start": "start units", "reload": "reload fpm"}[c.Args[0]]
	case c.Path == "/usr/sbin/runuser" && c.Args[4] == "-r":
		name = "checkpoint"
	case c.Path == "/usr/sbin/runuser":
		name = c.Args[5]
		if name == "zimam:after-restore" {
			name += " " + strings.Join(c.Args[6:], " ")
		}
	}
	res, ok := r.answers[name]
	if !ok {
		res = sysexec.Result{Stdout: []byte(map[string]string{"zimam:check-restore": "Accepted.\n", "zimam:prepare-restore": "Prepared.\n"}[name])}
	}
	if res.ExitCode != 0 {
		r.home.log(name + " fails")
		return res, &sysexec.ExitError{Path: c.Path, Code: res.ExitCode, Stderr: res.Stderr}
	}
	r.home.log(name)
	if name == "zimam:snapshot-db" {
		rel := strings.TrimPrefix(c.Args[6], r.d.Paths.PanelHome()+"/")
		r.home.mu.Lock()
		r.home.files[rel], r.home.modes[rel] = r.home.files[panelDatabase], 0o644
		r.home.mu.Unlock()
	}
	return res, nil
}

type panelFixture struct {
	d       sysexec.Deps
	env     RestoreEnv
	home    *panelHome
	run     *panelRunner
	cat     *fakeCat
	order   []string
	free    uint64
	healthy []error // health's answers in turn; nil once used up
	workers [][]int // the panel's PHP workers in turn, the last one kept; none when empty
}

// newPanelRestore has the nightly plan with the panel, its run panelID with
// the panel part, holding the database "restored", and a live database
// "live". It runs as release 0.9.0 with plenty of free space.
func newPanelRestore(t *testing.T) *panelFixture {
	t.Helper()
	e := planEnv(t)
	plan := nightlyPlan()
	plan.Panel = true
	if err := savePlans(e.d.Paths, []contract.BackupPlanParams{*plan}); err != nil {
		t.Fatal(err)
	}
	f := &panelFixture{d: e.d, free: 1 << 40}
	f.home = &panelHome{files: map[string]string{panelDatabase: "live"}, modes: map[string]fs.FileMode{panelDatabase: 0o600}, order: &f.order}
	f.run = &panelRunner{d: &f.d, home: f.home, answers: map[string]sysexec.Result{}}
	f.d.Run = f.run
	f.d.Config.PanelPHP = "8.4"
	now := time.Date(2026, 12, 22, 10, 0, 0, 0, time.UTC)
	f.d.Now = func() time.Time { now = now.Add(time.Minute); return now }
	f.env = RestoreEnv{Helper: f.home, Job: "01JFAKEJOB0000000000000000",
		Lookup: func(name string) (helper.Account, error) {
			return helper.Account{Name: name, UID: 999, GID: 999, Home: "/home/zimam"}, nil
		}}
	f.setArchive(t, panelArchive(t, map[string]string{"panel/shared/zimam-backup.sqlite": "restored"}), "0.9.0")
	if err := saveRecord(f.d.Paths, contract.BackupRunRecord{Plan: "nightly", Backup: panelID, Trigger: contract.TriggerTimer,
		Status: contract.BackupSucceeded, Parts: []contract.BackupPartInfo{partInfo(contract.PanelPart, f.cat.objects["cat offsite:nightly/"+string(panelID)+"/panel.tar.gz"])}}); err != nil {
		t.Fatal(err)
	}
	oldVersion, oldFree, oldHealthy, oldWorkers := release.Version, freeSpace, panelHealthy, panelWorkers
	release.Version = "0.9.0"
	freeSpace = func(string) (uint64, error) { return f.free, nil }
	panelWorkers = func(paths.Paths, uint32) ([]int, error) {
		if len(f.workers) == 0 {
			return nil, nil
		}
		f.order = append(f.order, "workers")
		w := f.workers[0]
		if len(f.workers) > 1 {
			f.workers = f.workers[1:]
		}
		return w, nil
	}
	panelHealthy = func(context.Context, sysexec.Deps) error {
		f.order = append(f.order, "health")
		if len(f.healthy) == 0 {
			return nil
		}
		err := f.healthy[0]
		f.healthy = f.healthy[1:]
		return err
	}
	t.Cleanup(func() {
		release.Version, freeSpace, panelHealthy, panelWorkers = oldVersion, oldFree, oldHealthy, oldWorkers
	})
	return f
}

// setArchive makes the backup's panel part archive, its manifest written by
// agentVersion.
func (f *panelFixture) setArchive(t *testing.T, archive []byte, agentVersion string) {
	t.Helper()
	at, _ := time.Parse(idLayout, string(panelID))
	m, err := json.Marshal(Manifest{Plan: "nightly", BackupInfo: contract.BackupInfo{Backup: panelID, StartedAt: at, FinishedAt: at.Add(time.Minute),
		Parts: []contract.BackupPartInfo{partInfo(contract.PanelPart, archive)}}, AgentVersion: agentVersion, RcloneVersion: "1.76.0"})
	if err != nil {
		t.Fatal(err)
	}
	dir := "offsite:nightly/" + string(panelID) + "/"
	f.cat = &fakeCat{objects: map[string][]byte{"cat " + dir + "manifest.json": m, "cat " + dir + "panel.tar.gz": archive}}
	old := rcloneCat
	rcloneCat = func(ctx context.Context, d sysexec.Deps, w io.Writer, args ...string) error {
		if strings.HasSuffix(args[len(args)-1], "panel.tar.gz") {
			f.order = append(f.order, "download")
		}
		return f.cat.run(ctx, d, w, args...)
	}
	t.Cleanup(func() { rcloneCat = old })
}

func (f *panelFixture) restore(t *testing.T, p contract.PanelRestoreParams) (contract.PanelRestoreResult, error) {
	t.Helper()
	f.order = nil
	res, err := RestorePanel(t.Context(), f.d, f.env, p)
	if len(f.home.endless) > 0 {
		t.Errorf("removing %q has no deadline", f.home.endless)
	}
	return res, err
}

func (f *panelFixture) record(t *testing.T) PanelRestoreRecord {
	t.Helper()
	var rec PanelRestoreRecord
	if err := loadJSON(f.d.Paths.PanelRestoreRecord(), &rec); err != nil {
		t.Fatal(err)
	}
	return rec
}

func fromBackup() contract.PanelRestoreParams {
	return contract.PanelRestoreParams{Plan: "nightly", Backup: panelID}
}

// panelArchive is a panel part: regular files by name, as archive-tree
// writes them.
func panelArchive(t *testing.T, files map[string]string, extra ...*tar.Header) []byte {
	t.Helper()
	var b bytes.Buffer
	tw := tar.NewWriter(&b)
	names := make([]string, 0, len(files))
	for name := range files {
		names = append(names, name)
	}
	slices.Sort(names)
	for _, name := range names {
		tw.WriteHeader(&tar.Header{Name: name, Typeflag: tar.TypeReg, Mode: 0o644, Size: int64(len(files[name]))})
		io.WriteString(tw, files[name])
	}
	for _, h := range extra {
		if err := tw.WriteHeader(h); err != nil {
			t.Fatal(err)
		}
	}
	if err := tw.Close(); err != nil {
		t.Fatal(err)
	}
	return gz(t, b.Bytes())
}

// message is an agent error's message, or any other error's text.
func message(err error) string {
	var ae *contract.AgentError
	switch {
	case errors.As(err, &ae):
		return ae.Message
	case err != nil:
		return err.Error()
	}
	return ""
}

func agentCode(err error) contract.ErrorCode {
	var ae *contract.AgentError
	if errors.As(err, &ae) {
		return ae.Code
	}
	return ""
}

func (f *panelFixture) stopped() bool { return slices.Contains(f.order, "stop units") }

// Refusals come before anything under the panel's database changes, and
// those that need no download before the download (D9 steps 1 and 2).
func TestPanelRestoreRefusals(t *testing.T) {
	t.Run("no panel part", func(t *testing.T) {
		f := newPanelRestore(t)
		saveRecord(f.d.Paths, contract.BackupRunRecord{Plan: "nightly", Backup: panelID, Status: contract.BackupSucceeded,
			Parts: []contract.BackupPartInfo{{Part: "db-s_shop_main"}}})
		_, err := CheckPanelRestore(f.d, ptr(fromBackup()))
		if agentCode(err) != contract.ErrConflict || !strings.Contains(err.Error(), "doesn't hold the panel's database") {
			t.Fatalf("precheck = %v", err)
		}
		if _, err := f.restore(t, fromBackup()); err == nil || len(f.cat.calls) != 0 {
			t.Errorf("restore = %v after %d rclone calls", err, len(f.cat.calls))
		}
	})
	t.Run("no run record", func(t *testing.T) {
		f := newPanelRestore(t)
		_, err := CheckPanelRestore(f.d, &contract.PanelRestoreParams{Plan: "nightly", Backup: "20261221T020000Z"})
		if agentCode(err) != contract.ErrNotFound {
			t.Errorf("precheck = %v", err)
		}
		if want := "This server no longer has its record of backup 20261221T020000Z, so it can't check the panel's part. Restore a newer backup."; message(err) != want {
			t.Errorf("precheck says %q, want %q", message(err), want)
		}
	})
	t.Run("newer release", func(t *testing.T) {
		f := newPanelRestore(t)
		f.setArchive(t, panelArchive(t, map[string]string{"panel/shared/zimam-backup.sqlite": "restored"}), "0.9.1")
		_, err := f.restore(t, fromBackup())
		if message(err) != "Upgrade Zimam to 0.9.1 or later first" {
			t.Errorf("restore = %v", err)
		}
		if slices.Contains(f.order, "download") {
			t.Error("the part was downloaded")
		}
	})
	t.Run("upgrade pending", func(t *testing.T) {
		f := newPanelRestore(t)
		st := release.State{Installed: release.Installed{Version: "0.9.0"}, Floor: "0.9.0",
			Pending: &release.Pending{From: release.Installed{Version: "0.9.0"}, To: "0.9.1"}}
		if err := st.Save(f.d.Paths); err != nil {
			t.Fatal(err)
		}
		_, err := CheckPanelRestore(f.d, ptr(fromBackup()))
		if agentCode(err) != contract.ErrConflict || !strings.Contains(err.Error(), "upgrade") {
			t.Errorf("precheck = %v", err)
		}
	})
	t.Run("restore pending", func(t *testing.T) {
		f := newPanelRestore(t)
		saveJSON(f.d.Paths, f.d.Paths.PanelRestoreRecord(), PanelRestoreRecord{Outcome: outcomePending, Kept: "before-x.sqlite"})
		if _, err := CheckPanelRestore(f.d, ptr(fromBackup())); agentCode(err) != contract.ErrConflict {
			t.Errorf("precheck = %v", err)
		}
	})
	t.Run("nothing to undo", func(t *testing.T) {
		f := newPanelRestore(t)
		if _, err := CheckPanelRestore(f.d, &contract.PanelRestoreParams{Undo: true}); agentCode(err) != contract.ErrNotFound {
			t.Errorf("precheck = %v", err)
		}
	})
	t.Run("upgrade running", func(t *testing.T) {
		f := newPanelRestore(t)
		unlock, err := sysexec.Lock(context.Background(), f.d.Paths.UpgradeLock())
		if err != nil {
			t.Fatal(err)
		}
		defer unlock()
		if _, err := f.restore(t, fromBackup()); agentCode(err) != contract.ErrBusy || slices.Contains(f.order, "download") {
			t.Errorf("restore = %v, steps %q", err, f.order)
		}
	})
	db := "panel/shared/zimam-backup.sqlite"
	for name, archive := range map[string]func(t *testing.T) []byte{
		"link": func(t *testing.T) []byte {
			return panelArchive(t, map[string]string{db: "restored"}, &tar.Header{Name: "panel/shared/x.sqlite", Typeflag: tar.TypeSymlink, Linkname: "/etc/shadow"})
		},
		"hard link": func(t *testing.T) []byte {
			return panelArchive(t, map[string]string{db: "restored"}, &tar.Header{Name: "panel/shared/y.sqlite", Typeflag: tar.TypeLink, Linkname: db})
		},
		"two files": func(t *testing.T) []byte {
			return panelArchive(t, map[string]string{db: "restored", "panel/shared/other.sqlite": "x"})
		},
		"fifo": func(t *testing.T) []byte {
			return panelArchive(t, map[string]string{db: "restored"}, &tar.Header{Name: "panel/shared/fifo", Typeflag: tar.TypeFifo})
		},
		"device": func(t *testing.T) []byte {
			return panelArchive(t, map[string]string{db: "restored"}, &tar.Header{Name: "panel/shared/dev", Typeflag: tar.TypeChar})
		},
		"not a database": func(t *testing.T) []byte { return panelArchive(t, map[string]string{"panel/shared/x.txt": "x"}) },
		"empty":          func(t *testing.T) []byte { return panelArchive(t, nil) },
	} {
		t.Run(name, func(t *testing.T) {
			f := newPanelRestore(t)
			a := archive(t)
			f.setArchive(t, a, "0.9.0")
			saveRecord(f.d.Paths, contract.BackupRunRecord{Plan: "nightly", Backup: panelID, Status: contract.BackupSucceeded,
				Parts: []contract.BackupPartInfo{partInfo(contract.PanelPart, a)}})
			_, err := f.restore(t, fromBackup())
			if agentCode(err) != contract.ErrConflict {
				t.Fatalf("restore = %v", err)
			}
			if f.home.extracts != 0 || f.home.live() != "live" || f.stopped() || len(f.run.calls) != 0 {
				t.Errorf("after the refusal: %d extracts, live %q, steps %q", f.home.extracts, f.home.live(), f.order)
			}
		})
	}
}

// The panel part must be the one this server recorded when it made the
// backup: a part replaced on the destination together with the manifest that
// describes it is refused, before the panel stops.
func TestPanelRestoreChecksTheServersOwnRecord(t *testing.T) {
	f := newPanelRestore(t)
	f.setArchive(t, panelArchive(t, map[string]string{"panel/shared/zimam-backup.sqlite": "replaced"}), "0.9.0")
	_, err := f.restore(t, fromBackup())
	if agentCode(err) != contract.ErrConflict || !strings.Contains(err.Error(), "this server recorded") {
		t.Fatalf("restore = %v", err)
	}
	if f.home.extracts != 0 || f.home.live() != "live" || f.stopped() || len(f.run.calls) != 0 {
		t.Errorf("after the refusal: %d extracts, live %q, steps %q", f.home.extracts, f.home.live(), f.order)
	}
}

// A run with a failed part still holds the panel's database when that part
// passed. A failed run whose parts were purged, as its record may still list
// them, is refused because the destination has no manifest of it.
func TestPanelRestoreFromAFailedRun(t *testing.T) {
	f := newPanelRestore(t)
	saveRecord(f.d.Paths, contract.BackupRunRecord{Plan: "nightly", Backup: panelID, Trigger: contract.TriggerTimer, Status: contract.BackupFailed,
		Error: "1 of 2 parts failed: files-shop.",
		Parts: []contract.BackupPartInfo{partInfo(contract.PanelPart, f.cat.objects["cat offsite:nightly/"+string(panelID)+"/panel.tar.gz"])}})
	if _, err := f.restore(t, fromBackup()); err != nil || f.home.live() != "restored" {
		t.Errorf("restore = %v, live %q", err, f.home.live())
	}

	f = newPanelRestore(t)
	saveRecord(f.d.Paths, contract.BackupRunRecord{Plan: "nightly", Backup: panelID, Trigger: contract.TriggerTimer, Status: contract.BackupFailed,
		Error: "files-shop: disk error", Parts: []contract.BackupPartInfo{partInfo(contract.PanelPart, nil)}})
	clear(f.cat.objects)
	_, err := f.restore(t, fromBackup())
	if agentCode(err) != contract.ErrNotFound || !strings.Contains(err.Error(), "doesn't exist or isn't complete") {
		t.Errorf("restore of a purged backup = %v", err)
	}
	if f.home.live() != "live" || f.stopped() {
		t.Errorf("after the refusal: live %q, steps %q", f.home.live(), f.order)
	}

	// Nothing is complete before its run ends.
	saveRecord(f.d.Paths, contract.BackupRunRecord{Plan: "nightly", Backup: panelID, Trigger: contract.TriggerTimer, Status: contract.BackupRunning,
		Parts: []contract.BackupPartInfo{partInfo(contract.PanelPart, nil)}})
	if _, err := CheckPanelRestore(f.d, ptr(fromBackup())); agentCode(err) != contract.ErrConflict {
		t.Errorf("precheck of a running backup = %v", err)
	}
}

func ptr[T any](v T) *T { return &v }

// Review Focus 3: not enough room for the copy and the kept database is
// refused before anything is unpacked or stopped, with what it needs.
func TestPanelRestoreRefusesLowDisk(t *testing.T) {
	f := newPanelRestore(t)
	copy3MB := strings.Repeat("r", 3<<20)
	a := panelArchive(t, map[string]string{"panel/shared/zimam-backup.sqlite": copy3MB})
	f.setArchive(t, a, "0.9.0")
	saveRecord(f.d.Paths, contract.BackupRunRecord{Plan: "nightly", Backup: panelID, Status: contract.BackupSucceeded,
		Parts: []contract.BackupPartInfo{partInfo(contract.PanelPart, a)}})
	f.home.files[panelDatabase] = strings.Repeat("l", 3<<20)
	f.free = 5<<20 + 1000
	_, err := f.restore(t, fromBackup())
	if message(err) != "The panel's restore needs 6 MB free in /home/zimam; 5 MB are free." {
		t.Fatalf("restore = %v", err)
	}
	if f.home.extracts != 0 || f.stopped() {
		t.Errorf("steps %q", f.order)
	}
	// Databases earlier failures moved aside count against the room, and
	// the refusal says where they are.
	// The kept file the record names, the undo's, isn't counted.
	f.home.files[inRestore("before-20261201T000000Z.sqlite")] = strings.Repeat("a", 2<<20)
	f.home.files[inRestore("before-20261210T000000Z.sqlite")] = strings.Repeat("k", 4<<20)
	saveJSON(f.d.Paths, f.d.Paths.PanelRestoreRecord(), PanelRestoreRecord{Outcome: outcomeDone, Kept: "before-20261210T000000Z.sqlite"})
	_, err = f.restore(t, fromBackup())
	if message(err) != "The panel's restore needs 6 MB free in /home/zimam; 5 MB are free. /home/zimam/panel/shared/restore holds 2 MB of earlier databases." {
		t.Fatalf("restore = %v", err)
	}
	f.free = 6 << 20
	if _, err := f.restore(t, fromBackup()); err != nil {
		t.Errorf("with 6 MB free: %v", err)
	}
}

// With the clock frozen, the database moved aside never takes the kept
// file's name (a rename onto it would replace it), and repeated failures
// keep naming every database they moved aside.
func TestPanelRestoreAsideNeverReusesAName(t *testing.T) {
	f := newPanelRestore(t)
	frozen := time.Date(2026, 12, 22, 10, 0, 0, 0, time.UTC)
	f.d.Now = func() time.Time { return frozen }
	kept := "before-20261222T100000Z.sqlite"
	var want []string
	for i, aside := range []string{"before-20261222T100000Z-2.sqlite", "before-20261222T100000Z-3.sqlite"} {
		f.healthy = []error{errors.New("GET /up: 500")}
		_, err := f.restore(t, fromBackup())
		if err == nil || !strings.Contains(err.Error(), "the panel's database from before is back") {
			t.Fatalf("run %d: restore = %v", i+1, err)
		}
		if !slices.Contains(f.order, "rename "+panelDatabase+" -> "+aside) || !slices.Contains(f.order, "rename "+kept+" -> "+panelDatabase) {
			t.Errorf("run %d: steps %q", i+1, f.order)
		}
		want = append(want, aside)
		if f.home.live() != "live" || !slices.Equal(f.home.kept(), want) || f.home.files[inRestore(aside)] != "restored" {
			t.Errorf("run %d: live %q, files %q", i+1, f.home.live(), f.home.files)
		}
		if rec := f.record(t); rec.Outcome != outcomeFailed || !slices.Equal(rec.Aside, want) {
			t.Errorf("run %d: record %+v", i+1, rec)
		}
	}
}

// zimam:check-restore's refusals become the spec's messages; anything but
// "Accepted." with exit 0 fails, and the live database and units are never
// touched (D8).
func TestPanelRestoreCheckFails(t *testing.T) {
	for _, tc := range []struct {
		name string
		res  sysexec.Result
		want string
	}{
		{"foreign", sysexec.Result{ExitCode: 1, Stdout: []byte("zimam.panel_restore.foreign\n")}, "This backup was made by another Zimam install (its secrets don't open with this panel's key). Restoring it here isn't supported; see Recovery."},
		{"no 2fa", sysexec.Result{ExitCode: 1, Stdout: []byte("zimam.panel_restore.no_2fa\n")}, "This backup can't be checked: it was made before 2FA was set up, so nothing in it proves it came from this panel. Restore a newer backup."},
		{"no admin", sysexec.Result{ExitCode: 1, Stdout: []byte("zimam.panel_restore.no_admin\n")}, "This backup can't be used: it holds no admin account. Restore a newer backup."},
		{"corrupt", sysexec.Result{ExitCode: 1, Stdout: []byte("zimam.panel_restore.corrupt\n")}, "This backup can't be used: the database file in it is damaged or isn't a database. Restore another backup."},
		{"unknown key", sysexec.Result{ExitCode: 1, Stdout: []byte("zimam.panel_restore.other\n")}, "zimam:check-restore didn't accept the database: zimam.panel_restore.other"},
		{"crash", sysexec.Result{ExitCode: 255, Stdout: []byte("zimam.panel_restore.corrupt\n")}, "zimam:check-restore didn't accept the database: zimam.panel_restore.corrupt"},
		{"exit 0 without accepting", sysexec.Result{Stdout: []byte("zimam.panel_restore.foreign\n")}, "zimam:check-restore didn't accept the database: zimam.panel_restore.foreign"},
	} {
		t.Run(tc.name, func(t *testing.T) {
			f := newPanelRestore(t)
			f.run.answers["zimam:check-restore"] = tc.res
			_, err := f.restore(t, fromBackup())
			if message(err) != tc.want {
				t.Fatalf("restore = %v, want %q", err, tc.want)
			}
			if f.home.live() != "live" || f.stopped() || len(f.home.kept()) != 0 {
				t.Errorf("live %q, kept %q, steps %q", f.home.live(), f.home.kept(), f.order)
			}
			if _, ok := f.home.files[inRestore(string(panelID))+"/"+copyName]; ok {
				t.Error("the copy was left behind")
			}
		})
	}
}

// The D9 order; the record ends done, and the result names the kept file.
// zimam:check-restore runs the integrity check itself, before anything else.
func TestPanelRestoreOrder(t *testing.T) {
	f := newPanelRestore(t)
	res, err := f.restore(t, fromBackup())
	if err != nil {
		t.Fatal(err)
	}
	kept := "before-20261222T100100Z.sqlite"
	want := []string{"download", "extract", "zimam:check-restore", "zimam:prepare-restore", "zimam:snapshot-db",
		"stop units", "down", "reload fpm", "checkpoint", "rename " + string(panelID) + "/database.sqlite -> " + panelDatabase,
		"zimam:after-restore " + string(f.env.Job) + " --backup=" + string(panelID) + " --kept=" + kept, "up", "start units", "reload fpm", "health"}
	if !slices.Equal(f.order, want) {
		t.Errorf("steps\n%q\nwant\n%q", f.order, want)
	}
	if !slices.ContainsFunc(f.run.calls, func(c sysexec.Cmd) bool {
		return len(c.Args) > 5 && slices.Equal(c.Args[5:], []string{"down", "--refresh=5"})
	}) {
		t.Error("the panel went down without telling an open page to refresh")
	}
	if res.Kept != kept || res.Backup != panelID {
		t.Errorf("result %+v", res)
	}
	if rec := f.record(t); rec.Outcome != outcomeDone || rec.Kept != kept || rec.Backup != panelID {
		t.Errorf("record %+v", rec)
	}
	if f.home.live() != "restored" || f.home.files[inRestore(kept)] != "live" {
		t.Errorf("live %q, kept %q", f.home.live(), f.home.files[inRestore(kept)])
	}
	if f.home.modes[panelDatabase] != 0o600 || f.home.modes[inRestore(kept)] != 0o600 {
		t.Errorf("modes %o and %o, want 0600", f.home.modes[panelDatabase], f.home.modes[inRestore(kept)])
	}
	for name := range f.home.files {
		if strings.HasPrefix(name, inRestore(string(panelID))) {
			t.Errorf("the copy's folder holds %s", name)
		}
	}
	// The stop covers the scheduler's service too, so no run of it writes
	// during the swap; the checkpoint names both databases.
	for _, c := range f.run.calls {
		if c.Path == "/usr/bin/systemctl" && c.Args[0] == "stop" && !slices.Equal(c.Args, []string{"stop", "zimam-panel-scheduler.timer", "zimam-panel-scheduler.service", "zimam-panel-queue.service"}) {
			t.Errorf("stop %q", c.Args)
		}
		if c.Path == "/usr/sbin/runuser" && c.Args[4] == "-r" && !slices.Equal(c.Args[6:], []string{"--", f.d.Paths.PanelDatabase(), f.d.Paths.PanelRestoreDir() + "/" + string(panelID) + "/database.sqlite"}) {
			t.Errorf("checkpoint %q", c.Args)
		}
		if c.Path == "/usr/bin/systemctl" && c.Args[0] == "reload" && c.Args[1] != "php8.4-fpm" {
			t.Errorf("reload %q", c.Args)
		}
	}
}

// afterRestore is the reconcile's step name in a first restore from
// fromBackup(): it names the backup and the kept file for the banner (D7).
func afterRestore(f *panelFixture) string {
	return "zimam:after-restore " + string(f.env.Job) + " --backup=" + string(panelID) + " --kept=before-20261222T100100Z.sqlite"
}

// After the swap, a failed reconcile or health check puts the database
// from before back by the same steps and checks the panel again (D9 step 9).
func TestPanelRestoreHealthFailsSwapsBack(t *testing.T) {
	for _, tc := range []struct {
		name   string
		set    func(f *panelFixture)
		failed string
	}{
		{"health", func(f *panelFixture) { f.healthy = []error{errors.New("GET /up: 500")} }, "the panel doesn't answer: GET /up: 500"},
		{"after-restore", func(f *panelFixture) {
			f.run.answers[afterRestore(f)] = sysexec.Result{ExitCode: 1, Stdout: []byte("Command not found\n")}
		}, "zimam:after-restore failed: Command not found"},
	} {
		t.Run(tc.name, func(t *testing.T) {
			f := newPanelRestore(t)
			tc.set(f)
			_, err := f.restore(t, fromBackup())
			if err == nil || !strings.HasPrefix(err.Error(), tc.failed+"; the panel's database from before is back") {
				t.Fatalf("restore = %v", err)
			}
			i := slices.Index(f.order, afterRestore(f))
			if tc.name == "after-restore" {
				i = slices.Index(f.order, afterRestore(f)+" fails")
			}
			back := f.order[i+1:]
			if tc.name == "health" {
				// The reconcile ran with the panel down; it came up and failed health.
				if !slices.Equal(back[:4], []string{"up", "start units", "reload fpm", "health"}) {
					t.Errorf("after the reconcile %q", back)
				}
				back = back[4:]
			}
			kept, aside := "before-20261222T100100Z.sqlite", "before-20261222T100300Z.sqlite"
			want := []string{"stop units", "down", "reload fpm", "checkpoint", "rename " + panelDatabase + " -> " + aside,
				"rename " + kept + " -> " + panelDatabase, "up", "start units", "reload fpm", "health"}
			if !slices.Equal(back, want) {
				t.Errorf("putting back\n%q\nwant\n%q", back, want)
			}
			// The restored database that was live is moved aside, never deleted.
			if f.home.live() != "live" || !slices.Equal(f.home.kept(), []string{aside}) || f.home.files[inRestore(aside)] != "restored" {
				t.Errorf("live %q, kept %q", f.home.live(), f.home.kept())
			}
			if rec := f.record(t); rec.Outcome != outcomeFailed || rec.Kept != "" || !slices.Equal(rec.Aside, []string{aside}) {
				t.Errorf("record %+v", rec)
			}
		})
	}
}

// The panel's PHP workers from before the reload are gone before the
// checkpoint: a request in flight can't close its connection after the
// move (D9 step 6).
func TestPanelRestoreDrainsPHPBeforeTheCheckpoint(t *testing.T) {
	f := newPanelRestore(t)
	f.workers = [][]int{{10, 11}, {11, 12}, {12}}
	if _, err := f.restore(t, fromBackup()); err != nil {
		t.Fatal(err)
	}
	i := slices.Index(f.order, "down")
	if want := []string{"down", "workers", "reload fpm", "workers", "workers", "checkpoint"}; i < 0 || !slices.Equal(f.order[i:i+len(want)], want) {
		t.Errorf("steps %q, want %q in them", f.order, want)
	}
}

// Workers that outlast the wait fail the restore before anything moved.
func TestPanelRestoreDrainTimesOut(t *testing.T) {
	f := newPanelRestore(t)
	f.workers = [][]int{{10}}
	old := drainTimeout
	drainTimeout = 0
	t.Cleanup(func() { drainTimeout = old })
	_, err := f.restore(t, fromBackup())
	if err == nil || !strings.Contains(err.Error(), "still run") || !strings.Contains(err.Error(), "the panel's database from before is back") {
		t.Fatalf("restore = %v", err)
	}
	if f.home.live() != "live" || slices.ContainsFunc(f.order, func(s string) bool { return strings.HasPrefix(s, "rename") || s == "checkpoint" }) {
		t.Errorf("live %q, steps %q", f.home.live(), f.order)
	}
}

// Only processes zimam runs count as the panel's workers: a site user can
// title its own process the same.
func TestProcPanelWorkers(t *testing.T) {
	p := paths.Paths{Root: t.TempDir()}
	for pid, proc := range map[string][2]string{
		"10":   {"php-fpm: pool zimam-panel\x00\x00\x00", "Uid:\t999\t999\t999\t999\n"},
		"11":   {"php-fpm: pool zimam-panel", "Uid:\t1001\t999\t999\t999\n"},
		"12":   {"php-fpm: pool zimam-shop", "Uid:\t999\t999\t999\t999\n"},
		"13":   {"php-fpm: master process (/etc/php/8.4/fpm/php-fpm.conf)", "Uid:\t0\t0\t0\t0\n"},
		"self": {"php-fpm: pool zimam-panel", "Uid:\t999\t999\t999\t999\n"},
	} {
		dir := p.ProcPID(pid)
		if err := os.MkdirAll(dir, 0o755); err != nil {
			t.Fatal(err)
		}
		if err := os.WriteFile(filepath.Join(dir, "cmdline"), []byte(proc[0]), 0o644); err != nil {
			t.Fatal(err)
		}
		if err := os.WriteFile(filepath.Join(dir, "status"), []byte("Name:\tphp-fpm\n"+proc[1]), 0o644); err != nil {
			t.Fatal(err)
		}
	}
	if pids, err := procPanelWorkers(p, 999); err != nil || !slices.Equal(pids, []int{10}) {
		t.Errorf("workers = %v, %v; want [10]", pids, err)
	}
}

// A failure before the database moved leaves it, removes the kept file
// and restarts the panel.
func TestPanelRestoreFailsBeforeTheMove(t *testing.T) {
	f := newPanelRestore(t)
	f.run.answers["down"] = sysexec.Result{ExitCode: 1}
	_, err := f.restore(t, fromBackup())
	if err == nil || !strings.Contains(err.Error(), "the panel's database from before is back") {
		t.Fatalf("restore = %v", err)
	}
	if f.home.live() != "live" || len(f.home.kept()) != 0 || slices.ContainsFunc(f.order, func(s string) bool { return strings.HasPrefix(s, "rename") }) {
		t.Errorf("live %q, kept %q, steps %q", f.home.live(), f.home.kept(), f.order)
	}
	if !slices.Contains(f.order, "up") || !slices.Contains(f.order, "start units") {
		t.Errorf("the panel wasn't restarted: %q", f.order)
	}
}

// A failed move of the kept file back leaves the record pending, for the
// agent's start and maintenance.
func TestPanelRestorePutBackFailsStaysPending(t *testing.T) {
	f := newPanelRestore(t)
	f.healthy = []error{errors.New("GET /up: 500")}
	calls := 0
	f.env.Helper = renameFailsAfter{panelHome: f.home, n: &calls, after: 1}
	_, err := f.restore(t, fromBackup())
	if err == nil || !strings.Contains(err.Error(), "putting the panel's database from before back failed too") {
		t.Fatalf("restore = %v", err)
	}
	if rec := f.record(t); rec.Outcome != outcomePending {
		t.Errorf("record %+v", rec)
	}
}

// renameFailsAfter fails every rename after the first after ones.
type renameFailsAfter struct {
	*panelHome
	n     *int
	after int
}

func (r renameFailsAfter) Rename(ctx context.Context, a helper.Account, from, to string) error {
	*r.n++
	if *r.n > r.after {
		return errors.New("rename refused")
	}
	return r.panelHome.Rename(ctx, a, from, to)
}

// Review Focus 4: an undo puts the kept file back and keeps the restored
// database in its place, so a second undo swaps back; one kept file stays
// after each.
func TestPanelRestoreUndo(t *testing.T) {
	f := newPanelRestore(t)
	if _, err := f.restore(t, fromBackup()); err != nil {
		t.Fatal(err)
	}
	for i, want := range []string{"live", "restored", "live"} {
		res, err := f.restore(t, contract.PanelRestoreParams{Undo: true})
		if err != nil {
			t.Fatalf("undo %d: %v", i+1, err)
		}
		kept := f.home.kept()
		if f.home.live() != want || len(kept) != 1 || kept[0] != res.Kept {
			t.Errorf("undo %d: live %q, kept %q, result %+v", i+1, f.home.live(), kept, res)
		}
		if rec := f.record(t); rec.Outcome != outcomeUndone || rec.Kept != res.Kept || rec.Backup != "" {
			t.Errorf("undo %d: record %+v", i+1, rec)
		}
		// Steps 3 and 4 run on the kept file too: an upgrade since may have
		// left it behind the panel's migrations.
		if !slices.Contains(f.order, "zimam:prepare-restore") || !slices.Contains(f.order, "zimam:check-restore") || slices.Contains(f.order, "download") {
			t.Errorf("undo %d: steps %q", i+1, f.order)
		}
		// An undo restores no backup, so the reconcile names none.
		if !slices.Contains(f.order, "zimam:after-restore "+string(f.env.Job)+" --kept="+res.Kept) {
			t.Errorf("undo %d: steps %q", i+1, f.order)
		}
	}
}

// Review Focus 4: the same backup twice converges, with one kept file.
func TestPanelRestoreTwiceConverges(t *testing.T) {
	f := newPanelRestore(t)
	for i := range 2 {
		res, err := f.restore(t, fromBackup())
		if err != nil {
			t.Fatalf("run %d: %v", i+1, err)
		}
		if kept := f.home.kept(); f.home.live() != "restored" || len(kept) != 1 || kept[0] != res.Kept {
			t.Errorf("run %d: live %q, kept %q, result %+v", i+1, f.home.live(), kept, res)
		}
	}
}

// A pending record is a swap a crash cut short: the database from before
// goes back and the record says failed. No record, nothing to do.
func TestRecoverPanelRestorePending(t *testing.T) {
	f := newPanelRestore(t)
	if did, err := RecoverPanelRestore(context.Background(), f.d, f.env); did || err != nil {
		t.Fatalf("without a record: %v, %v", did, err)
	}
	for _, tc := range []struct {
		name  string
		files map[string]string
		live  string
		left  int
	}{
		{"after the move", map[string]string{panelDatabase: "restored", inRestore("before-1.sqlite"): "live"}, "live", 2},
		{"before the move", map[string]string{panelDatabase: "live", inRestore(string(panelID) + "/database.sqlite"): "restored", inRestore("before-1.sqlite"): "live"}, "live", 1},
		{"mid put-back", map[string]string{inRestore(string(panelID) + "/database.sqlite"): "restored", inRestore("before-1.sqlite"): "live"}, "live", 1},
	} {
		t.Run(tc.name, func(t *testing.T) {
			f := newPanelRestore(t)
			f.home.files = tc.files
			saveJSON(f.d.Paths, f.d.Paths.PanelRestoreRecord(), PanelRestoreRecord{Backup: panelID, Outcome: outcomePending,
				Kept: "before-1.sqlite", Source: string(panelID) + "/database.sqlite"})
			did, err := RecoverPanelRestore(context.Background(), f.d, f.env)
			if !did || err != nil {
				t.Fatalf("recover = %v, %v", did, err)
			}
			// What was live and replaced is moved aside, never deleted.
			if f.home.live() != tc.live || len(f.home.files) != tc.left {
				t.Errorf("files %q", f.home.files)
			}
			if rec := f.record(t); rec.Outcome != outcomeFailed || rec.Kept != "" {
				t.Errorf("record %+v", rec)
			}
			if !slices.Contains(f.order, "start units") || slices.Contains(f.order, "health") {
				t.Errorf("steps %q", f.order)
			}
		})
	}
	t.Run("a restore holds the lock", func(t *testing.T) {
		f := newPanelRestore(t)
		saveJSON(f.d.Paths, f.d.Paths.PanelRestoreRecord(), PanelRestoreRecord{Outcome: outcomePending, Kept: "before-1.sqlite", Source: "x"})
		unlock, err := sysexec.Lock(context.Background(), f.d.Paths.PanelRestoreLock())
		if err != nil {
			t.Fatal(err)
		}
		defer unlock()
		if did, err := RecoverPanelRestore(context.Background(), f.d, f.env); did || err != nil || len(f.order) != 0 {
			t.Errorf("recover = %v, %v, steps %q", did, err, f.order)
		}
	})
	t.Run("no database left", func(t *testing.T) {
		f := newPanelRestore(t)
		f.home.files = map[string]string{}
		saveJSON(f.d.Paths, f.d.Paths.PanelRestoreRecord(), PanelRestoreRecord{Backup: panelID, Outcome: outcomePending,
			Kept: "before-1.sqlite", Source: string(panelID) + "/database.sqlite"})
		if did, err := RecoverPanelRestore(context.Background(), f.d, f.env); did || err == nil || !strings.Contains(err.Error(), "the panel has no database") {
			t.Errorf("recover = %v, %v", did, err)
		}
		if rec := f.record(t); rec.Outcome != outcomePending {
			t.Errorf("record %+v", rec)
		}
	})
}

// If the done record can't be saved, the job says the restore landed;
// recovery later puts the database from before back but keeps the restored
// one, with what was written to it since, aside and named in the record.
func TestPanelRestoreDoneRecordFails(t *testing.T) {
	f := newPanelRestore(t)
	oldSave, oldRetry := saveRestoreRecord, recordRetry
	t.Cleanup(func() { saveRestoreRecord, recordRetry = oldSave, oldRetry })
	tries := 0
	recordRetry = 0
	saveRestoreRecord = func(d sysexec.Deps, rec PanelRestoreRecord) error {
		if rec.Outcome == outcomeDone {
			tries++
			return errors.New("disk full")
		}
		return oldSave(d, rec)
	}
	res, err := f.restore(t, fromBackup())
	var landed *jobs.Landed
	if !errors.As(err, &landed) || res.Kept == "" || tries != recordTries {
		t.Fatalf("restore = %+v, %v after %d tries", res, err, tries)
	}
	f.home.files[panelDatabase] = "restored, then changed"
	if did, err := RecoverPanelRestore(context.Background(), f.d, f.env); !did || err != nil {
		t.Fatalf("recover = %v, %v", did, err)
	}
	rec := f.record(t)
	if f.home.live() != "live" || rec.Outcome != outcomeFailed || len(rec.Aside) != 1 || f.home.files[inRestore(rec.Aside[0])] != "restored, then changed" {
		t.Errorf("live %q, record %+v, files %q", f.home.live(), rec, f.home.files)
	}
}

// A live database with neither the kept file nor the source left: nothing
// moves, and the record and the message don't claim a put-back.
func TestRecoverPanelRestoreNothingLeft(t *testing.T) {
	f := newPanelRestore(t)
	var logs []string
	f.d.Logf = func(format string, a ...any) { logs = append(logs, fmt.Sprintf(format, a...)) }
	f.home.files = map[string]string{panelDatabase: "restored"}
	saveJSON(f.d.Paths, f.d.Paths.PanelRestoreRecord(), PanelRestoreRecord{Backup: panelID, Outcome: outcomePending,
		Kept: "before-1.sqlite", Source: string(panelID) + "/database.sqlite"})
	if did, err := RecoverPanelRestore(context.Background(), f.d, f.env); !did || err != nil {
		t.Fatalf("recover = %v, %v", did, err)
	}
	last := logs[len(logs)-1]
	if !strings.Contains(last, "nothing was put back") || strings.Contains(last, "from before is back") {
		t.Errorf("logs %q", logs)
	}
	if f.home.live() != "restored" || slices.ContainsFunc(f.order, func(s string) bool { return strings.HasPrefix(s, "rename") }) {
		t.Errorf("files %q, steps %q", f.home.files, f.order)
	}
	if rec := f.record(t); rec.Outcome != outcomeFailed {
		t.Errorf("record %+v", rec)
	}
}

// Neither a live database nor the kept file: the source goes live.
func TestRecoverPanelRestorePutsTheSourceLive(t *testing.T) {
	f := newPanelRestore(t)
	f.home.files = map[string]string{inRestore("before-2.sqlite"): "older"}
	saveJSON(f.d.Paths, f.d.Paths.PanelRestoreRecord(), PanelRestoreRecord{Outcome: outcomePending,
		Kept: "before-3.sqlite", Source: "before-2.sqlite", Previous: "before-2.sqlite"})
	if did, err := RecoverPanelRestore(context.Background(), f.d, f.env); !did || err != nil {
		t.Fatalf("recover = %v, %v", did, err)
	}
	if f.home.live() != "older" {
		t.Errorf("files %q", f.home.files)
	}
}

// A failed restore keeps the kept file the record named before it, not
// whichever before-*.sqlite sorts last; a restore that succeeds clears
// everything else from the restore folder, copies of earlier crashes too.
func TestPanelRestoreKeepsTheNamedKeptFile(t *testing.T) {
	f := newPanelRestore(t)
	f.home.files[inRestore("before-20261201T000000Z.sqlite")] = "older"
	f.home.files[inRestore("before-20991231T000000Z.sqlite")] = "partial"
	f.home.files[inRestore("20261101T020000Z/database.sqlite")] = "stale copy"
	saveJSON(f.d.Paths, f.d.Paths.PanelRestoreRecord(), PanelRestoreRecord{Outcome: outcomeDone, Kept: "before-20261201T000000Z.sqlite"})
	f.healthy = []error{errors.New("GET /up: 500")}
	if _, err := f.restore(t, fromBackup()); err == nil {
		t.Fatal("the restore passed")
	}
	if rec := f.record(t); rec.Kept != "before-20261201T000000Z.sqlite" {
		t.Errorf("record %+v", rec)
	}
	res, err := f.restore(t, fromBackup())
	if err != nil {
		t.Fatal(err)
	}
	f.home.mu.Lock()
	defer f.home.mu.Unlock()
	for name := range f.home.files {
		if name != panelDatabase && name != inRestore(res.Kept) {
			t.Errorf("%s is left", name)
		}
	}
}

// A backup run's panel part waits while a panel restore holds its lock.
func TestPanelSourceWaitsForPanelRestore(t *testing.T) {
	e := newEnv(t)
	unlock, err := sysexec.Lock(context.Background(), e.d.Paths.PanelRestoreLock())
	if err != nil {
		t.Fatal(err)
	}
	defer unlock()
	ctx, cancel := context.WithTimeout(context.Background(), 300*time.Millisecond)
	defer cancel()
	h := &fakeHelper{data: "panel tar"}
	_, err = Pipe(ctx, e.d, PanelSource(e.d, h, helper.Account{Name: "zimam"}), "offsite:nightly/20261123T033000Z/panel.tar.gz")
	if err == nil || len(e.fake.Calls()) != 0 || len(h.archived) != 0 {
		t.Errorf("Pipe = %v with %d calls", err, len(e.fake.Calls()))
	}
	if !strings.Contains(e.logs.String(), "Waiting for the panel's database restore to finish") {
		t.Errorf("logs %q", e.logs.String())
	}
}

// A stop leaves the job time to put the database from before back.
func TestPanelRestoreStopTimeoutCoversPutBack(t *testing.T) {
	l, _ := jobs.LimitsFor("panel.restore")
	if time.Duration(l.TimeoutStopSec)*time.Second < putBackTimeout+30*time.Second {
		t.Errorf("TimeoutStopSec %d s is under putBackTimeout %s and a margin", l.TimeoutStopSec, putBackTimeout)
	}
}

// An upgrade or rollback waits until a cut-short panel restore is undone.
func TestCheckPanelRestoreFinished(t *testing.T) {
	f := newPanelRestore(t)
	if err := CheckPanelRestoreFinished(f.d.Paths); err != nil {
		t.Errorf("without a record: %v", err)
	}
	saveJSON(f.d.Paths, f.d.Paths.PanelRestoreRecord(), PanelRestoreRecord{Outcome: outcomePending})
	if err := CheckPanelRestoreFinished(f.d.Paths); agentCode(err) != contract.ErrConflict ||
		message(err) != "A panel restore didn't finish; the agent puts the previous database back first. Try again in a few minutes. If it keeps failing, see Recovery in the docs." {
		t.Errorf("pending: %v", err)
	}
}
