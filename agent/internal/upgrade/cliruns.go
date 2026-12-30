package upgrade

import (
	"slices"
	"time"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/paths"
	"github.com/mjood10tn/zimam/agent/internal/release"
)

// keptCLIRuns is how many runs cli-runs.json keeps.
const keptCLIRuns = 10

// readCLIRuns is cli-runs.json, oldest first; a run still under way has the
// status running. The file only feeds the panel's history, so one that can't
// be read or written is logged and stops nothing.
func readCLIRuns(p paths.Paths, logf func(string, ...any)) []contract.CLIRun {
	var runs []contract.CLIRun
	if err := readJSON(p.CLIRuns(), &runs); err != nil {
		logf("Couldn't read the runs from the command line: %v", err)
		return nil
	}
	return runs
}

func (d Deps) writeCLIRuns(runs []contract.CLIRun) {
	if err := writeJSON(d.Paths.CLIRuns(), runs[max(0, len(runs)-keptCLIRuns):]); err != nil {
		d.Logf("Couldn't record this run for the panel's history: %v", err)
	}
}

func cliRunning(r contract.CLIRun) bool { return r.Status == contract.JobRunning }

// UnfinishedCLIRun says whether a run is under way, or was when its process
// died: Recover tells the two apart.
func UnfinishedCLIRun(p paths.Paths) bool {
	return slices.ContainsFunc(readCLIRuns(p, func(string, ...any) {}), cliRunning)
}

func (d Deps) wholeSecond() time.Time { return d.Now().UTC().Truncate(time.Second) }

// recordCLIRun writes down a run from the command line as it starts, and
// returns what writes down how it ended. A rollback has no version to go to
// ("") but the one kept; with none kept it isn't recorded. The caller holds
// the upgrade lock until the end is written.
func (d Deps) recordCLIRun(to string) (ended func(error)) {
	if !d.CLI {
		return func(error) {}
	}
	from := d.Running
	if st, err := release.LoadState(d.Paths, d.Running); err == nil {
		from = st.Installed.Version
		switch {
		case to == "" && st.Previous != nil:
			// Also while a swap is pending: once an upgrade has recorded itself,
			// the release kept and the one Recover puts back are the same.
			to = st.Previous.Version
		case to != "" && st.Pending != nil:
			from = st.Pending.From.Version // Recover puts it back
		}
	}
	if to == "" {
		return func(error) {}
	}
	runs := append(readCLIRuns(d.Paths, d.Logf), contract.CLIRun{
		From: contract.ReleaseVersion(from), To: contract.ReleaseVersion(to),
		Status: contract.JobRunning, StartedAt: d.wholeSecond(),
	})
	d.writeCLIRuns(runs)
	return func(err error) {
		r := &runs[len(runs)-1]
		r.Status, r.FinishedAt = contract.JobSucceeded, d.wholeSecond()
		if err != nil {
			r.Status, r.Message = contract.JobFailed, err.Error()
		}
		d.writeCLIRuns(runs)
	}
}

// settleCLIRuns ends a run whose process died, such as one a dropped SSH
// session killed. The caller has just got the upgrade lock, which a live run
// holds. A run that got as far as recording its release did what it was for.
func (d Deps) settleCLIRuns() {
	runs := readCLIRuns(d.Paths, d.Logf)
	if !slices.ContainsFunc(runs, cliRunning) {
		return
	}
	st, err := release.LoadState(d.Paths, d.Running)
	if err != nil {
		return // how it ended isn't known yet; the caller reports the error
	}
	for i := range runs {
		r := &runs[i]
		if !cliRunning(*r) {
			continue
		}
		r.Status, r.FinishedAt = contract.JobSucceeded, d.wholeSecond()
		if st.Pending != nil || st.Installed.Version != string(r.To) {
			r.Status = contract.JobFailed
			r.Message = "The run was cut short before it finished, for example because its SSH session ended."
		}
	}
	d.writeCLIRuns(runs)
}
