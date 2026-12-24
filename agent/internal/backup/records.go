package backup

import (
	"encoding/json"
	"errors"
	"io/fs"
	"os"
	"slices"
	"strings"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/paths"
)

// saveRecord writes a run's record (R05-D9).
func saveRecord(p paths.Paths, r contract.BackupRunRecord) error {
	return saveJSON(p, p.BackupRunRecord(r.Plan, r.Backup), r)
}

// planRecords reads a plan's records, unsorted. A plan without any has
// none.
func planRecords(p paths.Paths, plan contract.PlanID) ([]contract.BackupRunRecord, error) {
	entries, err := os.ReadDir(p.BackupRunsDir(plan))
	if errors.Is(err, fs.ErrNotExist) {
		return nil, nil
	}
	if err != nil {
		return nil, err
	}
	var out []contract.BackupRunRecord
	for _, e := range entries {
		id, ok := strings.CutSuffix(e.Name(), ".json")
		if !ok || !e.Type().IsRegular() || contract.BackupID(id).Validate() != nil {
			continue // a temp file being written, or not a record
		}
		var r contract.BackupRunRecord
		if err := loadJSON(p.BackupRunRecord(plan, contract.BackupID(id)), &r); err != nil {
			return nil, err
		}
		out = append(out, r)
	}
	return out, nil
}

// replyRoom is how much of an answer the runs or backups in it may take, as
// JSON. The panel refuses an answer over 1 MiB, and the rest of the envelope
// needs a little room too.
const replyRoom = 768 << 10

// fits is how many of the items, from the first one on, fit in replyRoom.
func fits[T any](items []T) int {
	size := 0
	for i, it := range items {
		b, _ := json.Marshal(it) // plain structs: this can't fail
		if size += len(b) + 1; size > replyRoom {
			return i
		}
	}
	return len(items)
}

// Runs answers backup.runs: one plan's records, or every plan's, after
// since when given, oldest first (R05-D9). The panel polls it and turns new
// records into notifications. When there are more than fit in an answer, it
// holds the oldest ones, and the caller asks again from the last id until
// the answer is empty.
func Runs(p paths.Paths, plan contract.PlanID, since contract.BackupID) (contract.BackupRunsResult, error) {
	res := contract.BackupRunsResult{Runs: []contract.BackupRunRecord{}}
	plans := []contract.PlanID{plan}
	if plan == "" {
		entries, err := os.ReadDir(p.BackupStateDir())
		if err != nil && !errors.Is(err, fs.ErrNotExist) {
			return res, err
		}
		plans = nil
		for _, e := range entries {
			if e.IsDir() && contract.PlanID(e.Name()).Validate() == nil {
				plans = append(plans, contract.PlanID(e.Name()))
			}
		}
	}
	for _, pl := range plans {
		rs, err := planRecords(p, pl)
		if err != nil {
			return res, err
		}
		for _, r := range rs {
			if r.Backup > since {
				res.Runs = append(res.Runs, r)
			}
		}
	}
	slices.SortFunc(res.Runs, func(a, b contract.BackupRunRecord) int {
		if c := strings.Compare(string(a.Backup), string(b.Backup)); c != 0 {
			return c
		}
		return strings.Compare(string(a.Plan), string(b.Plan))
	})
	if n := fits(res.Runs); n < len(res.Runs) {
		// Runs of several plans can share an id. They stay together, since the
		// next question from that id would skip those left out. The first id's
		// runs always go, or the caller would never get past them.
		id := res.Runs[n].Backup
		leftOut := func(r contract.BackupRunRecord) bool { return r.Backup >= id }
		if res.Runs[0].Backup == id {
			leftOut = func(r contract.BackupRunRecord) bool { return r.Backup > id }
		}
		if i := slices.IndexFunc(res.Runs, leftOut); i >= 0 {
			res.Runs = res.Runs[:i]
		}
	}
	return res, nil
}
