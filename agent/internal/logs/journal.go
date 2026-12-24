package logs

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"io/fs"
	"regexp"
	"slices"
	"strconv"
	"strings"
	"time"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
)

const journalctl = "/usr/bin/journalctl"

// journalSearchWindow is how many entries a journal search looks through,
// from the cursor on or the newest ones back from the end.
const journalSearchWindow = 20000

// Read answers logs.read (§11.2).
func Read(ctx context.Context, e Env, p contract.LogsReadParams) (contract.LogsReadResult, error) {
	src, err := resolve(e, p.Source, p.Name)
	if err != nil {
		return contract.LogsReadResult{}, err
	}
	if src.kind == journal {
		return readJournal(ctx, e, src, p)
	}
	res, err := readFile(ctx, e, src, p)
	if p.Source == "site.cron" && p.Archive == "" && errors.Is(err, fs.ErrNotExist) {
		// No cron job has run yet, so there is no log: empty, not an error.
		return contract.LogsReadResult{Lines: []contract.FileLogLine{}, Entries: []contract.JournalEntry{}}, nil
	}
	return res, err
}

// readJournal runs journalctl --output=json --no-pager with the source's
// units (or -k), a priority with -p, and pages with --cursor or
// --after-cursor. Searching is done here, in Go, as plain text: journald's
// own --grep takes a regex.
func readJournal(ctx context.Context, e Env, src source, p contract.LogsReadParams) (contract.LogsReadResult, error) {
	// Only the fields read here: an entry's other fields are its writer's, and
	// there can be any number of them. No --all: without it journalctl prints a
	// field over 4096 bytes as null, with it the writer of one huge field
	// decides how much memory and time journalctl takes.
	args := []string{"--output=json", "--output-fields=MESSAGE,PRIORITY,_SYSTEMD_UNIT,SYSLOG_IDENTIFIER", "--no-pager"}
	if src.k {
		args = append(args, "-k")
	}
	for _, u := range src.units {
		args = append(args, "-u", u)
	}
	if p.Priority != nil {
		args = append(args, "-p", strconv.Itoa(int(*p.Priority)))
	}
	n := p.Limit.Lines()
	reverse := false
	switch {
	case p.Search != "" && p.Cursor != "":
		args = append(args, "--after-cursor="+string(p.Cursor), "-n", "+"+strconv.Itoa(journalSearchWindow))
	case p.Search != "":
		args = append(args, "-n", strconv.Itoa(journalSearchWindow))
	case p.Direction == contract.LogForward:
		args = append(args, "--after-cursor="+string(p.Cursor), "-n", "+"+strconv.Itoa(n))
	case p.Cursor != "":
		// From the cursor backwards: the cursor's own entry comes first.
		args = append(args, "--cursor="+string(p.Cursor), "--reverse", "-n", strconv.Itoa(n+1))
		reverse = true
	default:
		args = append(args, "--reverse", "-n", strconv.Itoa(n))
		reverse = true
	}
	// The output is read as it arrives, and only what the reply can carry is
	// kept: how much journalctl prints is up to whoever wrote the entries.
	var (
		entries []contract.JournalEntry
		size    int
		start   time.Time
		stopped = "end"
		first   = true
	)
	// Once nothing more can be kept, journalctl is stopped: what it would
	// still print is thrown away, and its time limit could end a good answer.
	run, cancel := context.WithCancel(ctx)
	defer cancel()
	keep := func(en contract.JournalEntry) {
		own := first && reverse && p.Cursor != "" && en.Cursor == p.Cursor
		first = false
		if own || stopped != "end" {
			return
		}
		if p.Search != "" {
			if start.IsZero() {
				start = searchClock()
			}
			if ctx.Err() != nil || searchClock().Sub(start) >= searchTimeout {
				stopped = "time"
				return
			}
			if !p.Search.Match(en.Message) {
				return
			}
		}
		if size += encodedSize(en); size > maxReplyBytes {
			stopped = "size"
			return
		}
		entries = append(entries, en)
		if p.Search != "" && len(entries) >= MaxSearchMatches {
			stopped = "matches"
		}
	}
	w := &entryWriter{emit: func(en contract.JournalEntry) {
		keep(en)
		if stopped != "end" {
			cancel()
		}
	}}
	_, err := e.D.Run.Run(run, sysexec.Cmd{Path: journalctl, Args: args, Stdout: w})
	switch {
	case err == nil:
		err = w.close()
	case stopped != "end" && ctx.Err() == nil && errors.Is(err, context.Canceled):
		err = w.err // stopped here: a line it was writing is no fault
	}
	if err != nil {
		return contract.LogsReadResult{}, err
	}
	if reverse {
		slices.Reverse(entries)
	}
	out := contract.LogsReadResult{Lines: []contract.FileLogLine{}, Entries: entries}
	if p.Search != "" {
		out.SearchStopped = stopped
	}
	if out.Entries == nil {
		out.Entries = []contract.JournalEntry{}
	}
	if len(out.Entries) > 0 {
		back, fwd := out.Entries[0].Cursor, out.Entries[len(out.Entries)-1].Cursor
		out.BackCursor, out.ForwardCursor = &back, &fwd
	} else if p.Cursor != "" {
		c := p.Cursor
		out.ForwardCursor = &c
	}
	return out, nil
}

const (
	// maxEntryBytes is the longest line of journalctl's output that is read;
	// an entry over it is marked instead.
	maxEntryBytes = 256 << 10
	maxUnitBytes  = 256 // a unit name, or an identifier its writer chose
	entryTooLong  = "[entry too long to show]"
)

// A longer line's own cursor and time: journalctl escapes the quotes inside a
// value, and journald takes no field named like these from a client.
var (
	cursorField = regexp.MustCompile(`"__CURSOR":"([A-Za-z0-9=;_-]{1,512})"`)
	timeField   = regexp.MustCompile(`"__REALTIME_TIMESTAMP":"([0-9]{1,19})"`)
)

// entryWriter takes journalctl's JSON lines as they arrive and hands each
// entry to emit, holding at most about maxEntryBytes of one.
type entryWriter struct {
	emit   func(contract.JournalEntry)
	line   []byte // the line so far, or a long one's last bytes
	long   bool
	cursor []byte // a long line's
	stamp  []byte
	err    error // the first line that isn't JSON
}

func (w *entryWriter) Write(p []byte) (int, error) {
	n := len(p)
	for len(p) > 0 {
		chunk, rest, ended := bytes.Cut(p, []byte("\n"))
		w.line = append(w.line, chunk...)
		w.long = w.long || len(w.line) > maxEntryBytes
		if w.long {
			if m := cursorField.FindSubmatch(w.line); m != nil && w.cursor == nil {
				w.cursor = bytes.Clone(m[1])
			}
			if m := timeField.FindSubmatch(w.line); m != nil && w.stamp == nil {
				w.stamp = bytes.Clone(m[1])
			}
			// Enough to find either field split across two writes.
			if keep := 1 << 10; len(w.line) > keep {
				w.line = w.line[:copy(w.line, w.line[len(w.line)-keep:])]
			}
		}
		if ended {
			w.end()
		}
		p = rest
	}
	return n, nil
}

// close takes a last line without its newline and answers the first line
// that couldn't be read.
func (w *entryWriter) close() error {
	w.end()
	return w.err
}

func (w *entryWriter) end() {
	switch {
	case w.long:
		// Without a cursor there is nothing to page from, so it is left out.
		if w.cursor != nil {
			en := contract.JournalEntry{Cursor: contract.JournalCursor(w.cursor), Priority: 6, Message: entryTooLong}
			en.Time = entryTime(string(w.stamp))
			w.emit(en)
		}
	case len(bytes.TrimSpace(w.line)) > 0:
		en, err := parseEntry(w.line)
		if err != nil {
			if w.err == nil {
				w.err = err
			}
			break
		}
		w.emit(en)
	}
	w.line, w.long, w.cursor, w.stamp = w.line[:0], false, nil, nil
}

// entryTime reads __REALTIME_TIMESTAMP, microseconds since 1970.
func entryTime(s string) time.Time {
	us, err := strconv.ParseInt(s, 10, 64)
	if err != nil {
		return time.Time{}
	}
	return time.UnixMicro(us).UTC()
}

// parseEntry reads one of journalctl's JSON lines. MESSAGE is a string, or an
// array of bytes when it isn't valid UTF-8, and null when it is too long for
// journalctl; an entry without a priority is taken as info (6).
func parseEntry(line []byte) (contract.JournalEntry, error) {
	var raw map[string]json.RawMessage
	if err := json.Unmarshal(line, &raw); err != nil {
		return contract.JournalEntry{}, err
	}
	str := func(k string) string {
		var s string
		if json.Unmarshal(raw[k], &s) == nil {
			return s
		}
		var b []byte
		var nums []int
		if json.Unmarshal(raw[k], &nums) == nil {
			for _, n := range nums {
				b = append(b, byte(n))
			}
			return string(bytes.ToValidUTF8(b, []byte("\ufffd")))
		}
		return ""
	}
	en := contract.JournalEntry{Cursor: contract.JournalCursor(str("__CURSOR")), Priority: 6, Message: str("MESSAGE")}
	en.Time = entryTime(str("__REALTIME_TIMESTAMP"))
	if string(raw["MESSAGE"]) == "null" {
		en.Message = entryTooLong
	}
	if pr, err := strconv.Atoi(str("PRIORITY")); err == nil {
		en.Priority = pr
	}
	en.Unit = str("_SYSTEMD_UNIT")
	if en.Unit == "" {
		en.Unit = str("SYSLOG_IDENTIFIER")
	}
	if len(en.Unit) > maxUnitBytes {
		en.Unit = strings.ToValidUTF8(en.Unit[:maxUnitBytes], "")
	}
	if len(en.Message) > maxLineBytes {
		en.Message = en.Message[:maxLineBytes]
	}
	return en, nil
}
