package logs

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"slices"
	"strings"
	"testing"
	"time"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/helper"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
)

// replyLimit is the panel's longest line, less room for the envelope.
const replyLimit = 1<<20 - 1<<10

func wantFits(t *testing.T, res contract.LogsReadResult) {
	t.Helper()
	b, err := json.Marshal(res)
	if err != nil {
		t.Fatal(err)
	}
	if len(b) > replyLimit {
		t.Fatalf("the reply is %d bytes, over %d", len(b), replyLimit)
	}
}

// wide is n lines that encode to six times their size.
func wide(n, width int) []byte {
	var b bytes.Buffer
	for i := range n {
		fmt.Fprintf(&b, "%04d %s\n", i, strings.Repeat("<", width))
	}
	return b.Bytes()
}

// pageAll follows a file log's offsets from p until there is nothing more,
// and answers every line's offset in file order.
func pageAll(t *testing.T, e Env, p contract.LogsReadParams) []int64 {
	t.Helper()
	var all []int64
	for range 1000 {
		res := read(t, e, p)
		wantFits(t, res)
		if len(res.Lines) == 0 {
			return all
		}
		var page []int64
		for _, l := range res.Lines {
			page = append(page, l.Offset)
		}
		if p.Direction == contract.LogForward {
			all = append(all, page...)
			p.Offset = off(*res.ForwardOffset)
			continue
		}
		all = append(page, all...)
		if res.BackOffset == nil {
			return all
		}
		p.Offset = off(*res.BackOffset)
	}
	t.Fatal("paging never ended")
	return nil
}

// Every page of a file or an archive fits in one reply, and paging either way
// still reaches every line once.
func TestFileReplyFitsAndPagesOn(t *testing.T) {
	content := wide(450, 1000)
	var want []int64
	for i := range 450 {
		want = append(want, int64(i*len(content)/450))
	}
	for _, archive := range []contract.ArchiveName{"", "audit.log-20261101-1761955200.gz"} {
		for _, dir := range []contract.LogDirection{contract.LogBack, contract.LogForward} {
			e := newEnv(t)
			p := e.e.D.Paths.AuditLog()
			e.write(p, content)
			e.write(p+"-20261101-1761955200.gz", gz(t, content))
			params := contract.LogsReadParams{Source: "file.zimam-audit", Archive: archive, Direction: dir}
			if dir == contract.LogForward {
				params.Offset = off(0)
			}
			if got := pageAll(t, e.e, params); !slices.Equal(got, want) {
				t.Errorf("%s %q: %d lines, want each of 450 once", dir, archive, len(got))
			}
		}
	}
}

// A search stops with "size" when its matches fill the reply, and forward
// continues with the first match left out.
func TestSearchStopsAtTheReplySize(t *testing.T) {
	e := newEnv(t)
	content := wide(100, maxLineBytes-5)
	e.write(e.e.D.Paths.AuditLog(), content)
	res := read(t, e.e, contract.LogsReadParams{Source: "file.zimam-audit", Direction: contract.LogBack, Search: "<<"})
	wantFits(t, res)
	if res.SearchStopped != "size" || len(res.Lines) == 0 {
		t.Fatalf("stopped %q with %d lines, want size", res.SearchStopped, len(res.Lines))
	}
	if want := int64(len(res.Lines) * len(content) / 100); *res.ForwardOffset != want {
		t.Errorf("forward offset %d, want %d, the first match left out", *res.ForwardOffset, want)
	}
}

// bigHelper answers the helper's tail and search with lines too many for one
// reply.
type bigHelper struct{ *fakeHelper }

func bigLines() []helper.Line {
	var out []helper.Line
	for i := range 60 {
		out = append(out, helper.Line{Offset: int64(i) * 20000, Text: strings.Repeat("<", maxLineBytes)})
	}
	return out
}

func (h bigHelper) Tail(context.Context, helper.Account, string, int64, int) (helper.Lines, error) {
	return helper.Lines{Lines: bigLines(), Size: 60 * 20000}, nil
}

func (h bigHelper) Search(context.Context, helper.Account, string, int64, contract.LogSearch, int) (helper.SearchResult, error) {
	return helper.SearchResult{Matches: bigLines(), Next: 60 * 20000, Stopped: "end"}, nil
}

func TestHelperReplyFits(t *testing.T) {
	e := newEnv(t)
	e.h.files["logs/php-error.log"] = []byte("x\n")
	e.e.Helper = bigHelper{e.h}
	p := contract.LogsReadParams{Source: "site.php-error", Name: "shop", Direction: contract.LogBack}
	res := read(t, e.e, p)
	wantFits(t, res)
	// The newest lines stay, and "back" starts at the first one kept.
	if n := len(res.Lines); n == 0 || res.Lines[n-1].Offset != 59*20000 || *res.BackOffset != res.Lines[0].Offset || *res.ForwardOffset != 60*20000 {
		t.Errorf("tail: %d lines, back %v, forward %v", n, res.BackOffset, res.ForwardOffset)
	}
	p.Search = "<"
	res = read(t, e.e, p)
	wantFits(t, res)
	if n := len(res.Lines); n == 0 || res.SearchStopped != "size" || *res.ForwardOffset != int64(n)*20000 {
		t.Errorf("search: %d lines, stopped %q, forward %v", n, res.SearchStopped, res.ForwardOffset)
	}
}

// streamOnly refuses a journalctl whose output would be held whole, as a
// real run does past 64 MiB.
type streamOnly struct{ *sysexec.FakeRunner }

func (r streamOnly) Run(ctx context.Context, c sysexec.Cmd) (sysexec.Result, error) {
	if c.Stdout == nil {
		return sysexec.Result{}, sysexec.ErrOutputTooLarge
	}
	return r.FakeRunner.Run(ctx, c)
}

func entryLine(i int, message string) string {
	return fmt.Sprintf(`{"__CURSOR":"s=a;i=%d","__REALTIME_TIMESTAMP":"1762160400000000","MESSAGE":%q}`, i, message) + "\n"
}

func journalEnv(t *testing.T, out string, args ...string) Env {
	e := newEnv(t)
	e.run.Add(sysexec.Script{Path: journalctl, Args: journalArgs(args...), Result: sysexec.Result{Stdout: []byte(out)}})
	e.e.D.Run = streamOnly{e.run}
	return e.e
}

// A journal page fits in one reply, and its cursors name the first and last
// entry it kept.
func TestJournalReplyFits(t *testing.T) {
	message := strings.Repeat("<", maxLineBytes)
	var newest, oldest strings.Builder
	for i := 1; i <= 100; i++ {
		oldest.WriteString(entryLine(i, message))
		newest.WriteString(entryLine(101-i, message))
	}
	ids := func(res contract.LogsReadResult) (first, last contract.JournalCursor) {
		wantFits(t, res)
		if len(res.Entries) == 0 || *res.BackCursor != res.Entries[0].Cursor || *res.ForwardCursor != res.Entries[len(res.Entries)-1].Cursor {
			t.Fatalf("cursors don't name the first and last of %d entries", len(res.Entries))
		}
		return res.Entries[0].Cursor, res.Entries[len(res.Entries)-1].Cursor
	}
	// Back from the end keeps the newest.
	first, last := ids(read(t, journalEnv(t, newest.String(), "--reverse", "-n", "200"), contract.LogsReadParams{Source: "journal.nginx", Direction: contract.LogBack}))
	if last != "s=a;i=100" || first == "s=a;i=1" {
		t.Errorf("back: %s to %s", first, last)
	}
	// Forward keeps the oldest.
	res := read(t, journalEnv(t, oldest.String(), "--after-cursor=s=a;i=0", "-n", "+200"), contract.LogsReadParams{Source: "journal.nginx", Direction: contract.LogForward, Cursor: "s=a;i=0"})
	if first, last = ids(res); first != "s=a;i=1" || last == "s=a;i=100" {
		t.Errorf("forward: %s to %s", first, last)
	}
	// A search stops with "size".
	res = read(t, journalEnv(t, oldest.String(), "-n", "20000"), contract.LogsReadParams{Source: "journal.nginx", Direction: contract.LogBack, Search: "<<"})
	if first, _ = ids(res); first != "s=a;i=1" || res.SearchStopped != "size" {
		t.Errorf("search: from %s, stopped %q", first, res.SearchStopped)
	}
}

// An entry too long to hold is marked at its own cursor, so the page reads and
// paging goes past it. A long identifier is cut.
func TestLongJournalEntryMarked(t *testing.T) {
	long := `{"__CURSOR":"s=a;i=2","__REALTIME_TIMESTAMP":"1762160400000000","FIELD":"` + strings.Repeat("x", 17<<20) + `"}` + "\n"
	wideUnit := `{"__CURSOR":"s=a;i=3","SYSLOG_IDENTIFIER":"` + strings.Repeat("<", 200000) + `","MESSAGE":"after"}` + "\n"
	res := read(t, journalEnv(t, wideUnit+long+entryLine(1, "before"), "--reverse", "-n", "200"), contract.LogsReadParams{Source: "journal.nginx", Direction: contract.LogBack})
	wantFits(t, res)
	if len(res.Entries) != 3 || res.Entries[1].Cursor != "s=a;i=2" || res.Entries[1].Message != entryTooLong || res.Entries[1].Time.IsZero() || res.Entries[2].Message != "after" || len(res.Entries[2].Unit) > 256 {
		t.Fatalf("%d entries, want the long one marked between its neighbours", len(res.Entries))
	}
	// Following: alone on a page, it still moves the cursor on.
	res = read(t, journalEnv(t, long, "--after-cursor=s=a;i=1", "-n", "+200"), contract.LogsReadParams{Source: "journal.nginx", Direction: contract.LogForward, Cursor: "s=a;i=1"})
	if res.ForwardCursor == nil || *res.ForwardCursor != "s=a;i=2" {
		t.Errorf("forward cursor %v, want s=a;i=2", res.ForwardCursor)
	}
}

// journalctl's output reaches the reader in pieces that split lines anywhere,
// the cursor of a long one too.
func TestEntrySplitterAcrossWrites(t *testing.T) {
	var got []contract.JournalEntry
	w := &entryWriter{emit: func(e contract.JournalEntry) { got = append(got, e) }}
	out := entryLine(1, "one") + `{"X":"` + strings.Repeat("x", maxEntryBytes) + `","__CURSOR":"s=a;i=2","__REALTIME_TIMESTAMP":"1"}` + "\n" + entryLine(3, "three")
	for chunk := range slices.Chunk([]byte(out), 7) {
		if _, err := w.Write(chunk); err != nil {
			t.Fatal(err)
		}
	}
	if err := w.close(); err != nil {
		t.Fatal(err)
	}
	if len(got) != 3 || got[0].Message != "one" || got[1].Cursor != "s=a;i=2" || got[1].Message != entryTooLong || got[2].Message != "three" {
		t.Errorf("entries %+v", got)
	}
}

// countingReader adds what is read from it to n.
type countingReader struct {
	r io.Reader
	n *int
}

func (c countingReader) Read(b []byte) (int, error) {
	k, err := c.r.Read(b)
	*c.n += k
	return k, err
}

type countingHelper struct {
	*fakeHelper
	n *int
}

func (h countingHelper) Read(ctx context.Context, a helper.Account, name string, from, limit int64) (helper.ReadResult, error) {
	res, err := h.fakeHelper.Read(ctx, a, name, from, limit)
	*h.n += len(res.Data)
	return res, err
}

// A line longer than a window shows as cut pieces, one window each: paging
// goes from end to end both ways, and no page reads more than one window.
func TestPagingPassesALineLongerThanTheWindow(t *testing.T) {
	long := strings.Repeat("x", 3*window+100) + "\n"
	for name, lines := range map[string][]string{
		"first":       {long, "b\n"},
		"last":        {"a\n", long},
		"two of them": {"a\n", long, long, "b\n"},
	} {
		content := []byte(strings.Join(lines, ""))
		var starts []int64
		at := 0
		for _, l := range lines {
			starts = append(starts, int64(at))
			at += len(l)
		}
		n := 0
		e := newEnv(t)
		e.h.files["logs/php-error.log"] = content
		e.e.Helper = countingHelper{e.h, &n}
		open := func(from int64) (io.ReadCloser, int64, error) {
			r := bytes.NewReader(content[min(from, int64(len(content))):])
			return io.NopCloser(countingReader{r, &n}), int64(len(content)), nil
		}
		plain := func(p contract.LogsReadParams) contract.LogsReadResult {
			res, err := readPlain(context.Background(), open, p)
			if err != nil {
				t.Fatal(err)
			}
			return res
		}
		php := func(p contract.LogsReadParams) contract.LogsReadResult {
			p.Source, p.Name = "site.php-error", "shop"
			return read(t, e.e, p)
		}
		for what, c := range map[string]struct {
			page func(contract.LogsReadParams) contract.LogsReadResult
			dir  contract.LogDirection
		}{
			"file back":      {plain, contract.LogBack},
			"file forward":   {plain, contract.LogForward},
			"helper forward": {php, contract.LogForward},
		} {
			p := contract.LogsReadParams{Direction: c.dir}
			if c.dir == contract.LogForward {
				p.Offset = off(0)
			}
			var got []int64
			pieces := 0
			for range 100 {
				n = 0
				res := c.page(p)
				if n > window {
					t.Fatalf("%s, %s: one page read %d bytes", name, what, n)
				}
				if len(res.Lines) == 0 {
					break
				}
				for _, l := range res.Lines {
					got = append(got, l.Offset)
					if l.Cut && len(l.Text) == maxLineBytes {
						pieces++
					} else if len(l.Text) > 100+1 {
						t.Errorf("%s, %s: a line of %d bytes, cut %v", name, what, len(l.Text), l.Cut)
					}
				}
				if c.dir == contract.LogForward {
					p.Offset = off(*res.ForwardOffset)
				} else if res.BackOffset == nil {
					break
				} else {
					p.Offset = off(*res.BackOffset)
				}
			}
			// One cut piece for each full window of a long line.
			if want := 3 * (len(strings.Join(lines, "")) / len(long)); pieces != want {
				t.Errorf("%s, %s: %d cut pieces, want %d", name, what, pieces, want)
			}
			slices.Sort(got)
			for _, s := range starts {
				if !slices.Contains(got, s) {
					t.Errorf("%s, %s: offsets %v miss the line at %d", name, what, got, s)
				}
			}
			if len(slices.Compact(slices.Clone(got))) != len(got) {
				t.Errorf("%s, %s: offsets %v repeat", name, what, got)
			}
		}
	}
}

// A line still being written is left for a later read, however much of the
// window it fills, and nothing is older than the start of the file.
func TestUnfinishedLineLeftForLater(t *testing.T) {
	e := newEnv(t)
	e.write(e.e.D.Paths.AuditLog(), []byte(strings.Repeat("x", window-1)))
	for _, p := range []contract.LogsReadParams{{Direction: contract.LogBack}, {Direction: contract.LogForward, Offset: off(0)}} {
		p.Source = "file.zimam-audit"
		res := read(t, e.e, p)
		if len(res.Lines) != 0 || p.Direction == contract.LogBack && res.BackOffset != nil {
			t.Errorf("%s: %d lines, back %v", p.Direction, len(res.Lines), res.BackOffset)
		}
	}
}

// journalctl prints a field too long for it as null: the entry says so. An
// entry without a message stays empty.
func TestNullJournalMessage(t *testing.T) {
	out := `{"__CURSOR":"s=a;i=2","MESSAGE":null}` + "\n" + `{"__CURSOR":"s=a;i=1"}` + "\n"
	res := read(t, journalEnv(t, out, "--reverse", "-n", "200"), contract.LogsReadParams{Source: "journal.nginx", Direction: contract.LogBack})
	if len(res.Entries) != 2 || res.Entries[0].Message != "" || res.Entries[1].Message != entryTooLong {
		t.Errorf("entries %+v", res.Entries)
	}
}

// killable is a journalctl that is killed once its context ends.
type killable struct {
	*sysexec.FakeRunner
	killed *bool
}

func (r killable) Run(ctx context.Context, c sysexec.Cmd) (sysexec.Result, error) {
	res, err := r.FakeRunner.Run(ctx, c)
	if ctx.Err() != nil {
		*r.killed = true
		return res, ctx.Err()
	}
	return res, err
}

// Once nothing more can be kept, journalctl is stopped and what was read is
// the answer, a line it was in the middle of included.
func TestJournalStoppedOnceAnswered(t *testing.T) {
	var wide, many strings.Builder
	for i := range 100 {
		wide.WriteString(entryLine(i, strings.Repeat("<", maxLineBytes)))
	}
	for i := range MaxSearchMatches + 1 {
		many.WriteString(entryLine(i, "hit"))
	}
	cut := `{"__CURSOR":"s=a;i=`
	for name, c := range map[string]struct {
		out     string
		args    []string
		p       contract.LogsReadParams
		timeout bool
		stopped string
	}{
		"full page": {out: wide.String() + cut, args: []string{"--reverse", "-n", "200"}},
		"matches":   {out: many.String() + cut, args: []string{"-n", "20000"}, p: contract.LogsReadParams{Search: "hit"}, stopped: "matches"},
		"time":      {out: entryLine(1, "hit") + entryLine(2, "hit") + cut, args: []string{"-n", "20000"}, p: contract.LogsReadParams{Search: "hit"}, timeout: true, stopped: "time"},
	} {
		t.Run(name, func(t *testing.T) {
			if c.timeout {
				clock, at := searchClock, time.Unix(0, 0)
				t.Cleanup(func() { searchClock = clock })
				searchClock = func() time.Time { at = at.Add(searchTimeout * 2 / 3); return at }
			}
			killed := false
			e := journalEnv(t, c.out, c.args...)
			e.D.Run = killable{e.D.Run.(streamOnly).FakeRunner, &killed}
			c.p.Source, c.p.Direction = "journal.nginx", contract.LogBack
			res := read(t, e, c.p)
			if !killed || len(res.Entries) == 0 || res.SearchStopped != c.stopped {
				t.Errorf("killed %v, %d entries, stopped %q", killed, len(res.Entries), res.SearchStopped)
			}
		})
	}
}

// journalctl's own failure and the caller giving up are still errors.
func TestJournalErrorsStayErrors(t *testing.T) {
	p := contract.LogsReadParams{Source: "journal.nginx", Direction: contract.LogBack}
	e := newEnv(t)
	e.run.Add(sysexec.Script{Path: journalctl, AnyArgs: true, Result: sysexec.Result{Stdout: []byte(entryLine(1, "one")), ExitCode: 1}})
	if _, err := Read(context.Background(), e.e, p); err == nil {
		t.Error("a failed journalctl was answered")
	}
	ctx, cancel := context.WithCancel(context.Background())
	cancel()
	killed := false
	e.e.D.Run = killable{sysexec.NewFakeRunner(sysexec.Script{Path: journalctl, AnyArgs: true}), &killed}
	if _, err := Read(ctx, e.e, p); !errors.Is(err, context.Canceled) {
		t.Errorf("a canceled read: %v", err)
	}
}

// A search in an archive goes on from its offset, so a search that filled a
// reply doesn't start over.
func TestArchiveSearchGoesOnFromItsOffset(t *testing.T) {
	e := newEnv(t)
	content := wide(100, maxLineBytes-5)
	p := e.e.D.Paths.AuditLog()
	e.write(p+"-20261101-1761955200.gz", gz(t, content))
	params := contract.LogsReadParams{Source: "file.zimam-audit", Archive: "audit.log-20261101-1761955200.gz", Direction: contract.LogBack, Search: "<<"}
	var got []int64
	for range 100 {
		res := read(t, e.e, params)
		for _, l := range res.Lines {
			got = append(got, l.Offset)
		}
		if res.SearchStopped != "size" {
			break
		}
		params.Offset = off(*res.ForwardOffset)
	}
	if len(got) != 100 || !slices.IsSorted(got) || len(slices.Compact(got)) != 100 {
		t.Errorf("%d matches, want each of 100 once", len(got))
	}
}
