package logs

import (
	"bufio"
	"bytes"
	"cmp"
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
	"sort"
	"syscall"
	"time"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/helper"
)

const (
	window       = 1 << 20  // how much of a plain file one read covers
	maxLineBytes = 16 << 10 // a longer line is cut and marked
	maxGzipBytes = 2 << 30  // decompressed bytes one archive read may go through

	// maxReplyBytes is what a reply's lines or entries may take, encoded:
	// the panel refuses a reply line over 1 MiB, and the rest of the reply
	// needs some room. One cut line always fits.
	maxReplyBytes = 960 << 10
)

// encodedSize is what v adds to a reply: its JSON, escapes included (a "<"
// takes six bytes), and a comma.
func encodedSize(v any) int {
	b, _ := json.Marshal(v) // lines and entries always encode
	return len(b) + 1
}

// fitting is how many of lines, from the first, fit in one reply.
func fitting(lines []contract.FileLogLine) int {
	size := 0
	for i, l := range lines {
		if size += encodedSize(l); size > maxReplyBytes {
			return i
		}
	}
	return len(lines)
}

// newestFitting is the newest of lines that fit in one reply.
func newestFitting(lines []contract.FileLogLine) []contract.FileLogLine {
	size := 0
	for i := len(lines) - 1; i >= 0; i-- {
		if size += encodedSize(lines[i]); size > maxReplyBytes {
			return lines[i+1:]
		}
	}
	return lines
}

// List answers logs.list (§11.2): the current file's size and time, and its
// archives, newest first. A journal source has neither.
func List(ctx context.Context, e Env, p contract.LogsListParams) (contract.LogsListResult, error) {
	src, err := resolve(e, p.Source, p.Name)
	if err != nil {
		return contract.LogsListResult{}, err
	}
	res := contract.LogsListResult{Source: p.Source, Archives: []contract.LogFile{}}
	if src.kind == journal {
		return res, nil
	}
	cur, archives, err := listing(ctx, e, src)
	if err != nil {
		return contract.LogsListResult{}, err
	}
	res.Current, res.Archives = cur, archives
	return res, nil
}

// listing is a file source's current file (nil when missing) and archives.
func listing(ctx context.Context, e Env, src source) (*contract.LogFile, []contract.LogFile, error) {
	base := path.Base(filepath.ToSlash(src.path))
	var cur *contract.LogFile
	archives := []contract.LogFile{}
	if src.kind == rootFile {
		entries, err := os.ReadDir(filepath.Dir(src.path))
		if errors.Is(err, fs.ErrNotExist) {
			return nil, archives, nil
		}
		if err != nil {
			return nil, nil, err
		}
		for _, de := range entries {
			if !de.Type().IsRegular() || (de.Name() != base && !isArchiveOf(de.Name(), base)) {
				continue
			}
			fi, err := de.Info()
			if err != nil {
				continue
			}
			f := file(de.Name(), fi.Size(), fi.ModTime())
			if de.Name() == base {
				cur = &f
			} else {
				archives = append(archives, f)
			}
		}
	} else {
		l, err := e.Helper.List(ctx, src.acct, path.Dir(src.path))
		if errors.Is(err, fs.ErrNotExist) {
			return nil, archives, nil
		}
		if err != nil {
			return nil, nil, err
		}
		for _, fi := range l.Entries {
			if !fi.Mode.IsRegular() || (fi.Name != base && !isArchiveOf(fi.Name, base)) {
				continue
			}
			f := file(fi.Name, fi.Size, fi.ModTime)
			if fi.Name == base {
				cur = &f
			} else {
				archives = append(archives, f)
			}
		}
	}
	sort.Slice(archives, func(i, j int) bool { return archives[i].Name > archives[j].Name })
	return cur, archives, nil
}

// readFile answers logs.read for a file source. An archive must be in the
// agent's own listing of the source (§5.4); it is decompressed on the fly.
func readFile(ctx context.Context, e Env, src source, p contract.LogsReadParams) (contract.LogsReadResult, error) {
	name := path.Base(filepath.ToSlash(src.path))
	if p.Archive != "" {
		_, archives, err := listing(ctx, e, src)
		if err != nil {
			return contract.LogsReadResult{}, err
		}
		found := false
		for _, a := range archives {
			found = found || a.Name == string(p.Archive)
		}
		if !found {
			return contract.LogsReadResult{}, &contract.AgentError{Code: contract.ErrNotFound, Message: fmt.Sprintf("%s has no archive %s.", p.Source, p.Archive)}
		}
		name = string(p.Archive)
	}
	dir := path.Dir(filepath.ToSlash(src.path))
	if src.kind == helperFile && p.Archive == "" {
		return readThroughHelper(ctx, e, src, p)
	}
	open := func(offset int64) (io.ReadCloser, int64, error) {
		if src.kind == rootFile {
			return openRoot(filepath.Join(filepath.FromSlash(dir), name), offset)
		}
		return openHelper(ctx, e, src.acct, path.Join(dir, name), offset)
	}
	if p.Archive != "" {
		rc, _, err := open(0)
		if err != nil {
			return contract.LogsReadResult{}, err
		}
		defer rc.Close()
		f := &fileReader{r: rc}
		zr, err := gzip.NewReader(f)
		if err != nil {
			return contract.LogsReadResult{}, fmt.Errorf("%s isn't gzip: %w", name, err)
		}
		return readStream(ctx, f, io.LimitReader(zr, maxGzipBytes), p)
	}
	return readPlain(ctx, open, p)
}

// openRoot opens a log root reads: the last element with O_NOFOLLOW, and
// O_NONBLOCK so a FIFO can't block; only a regular file is read.
func openRoot(name string, offset int64) (io.ReadCloser, int64, error) {
	f, err := os.OpenFile(name, os.O_RDONLY|syscall.O_NOFOLLOW|syscall.O_NONBLOCK, 0)
	if err != nil {
		return nil, 0, err
	}
	fi, err := f.Stat()
	if err != nil || !fi.Mode().IsRegular() {
		f.Close()
		return nil, 0, fmt.Errorf("%s isn't a regular file", name)
	}
	if offset > 0 {
		if _, err := f.Seek(min(offset, fi.Size()), io.SeekStart); err != nil {
			f.Close()
			return nil, 0, err
		}
	}
	return f, fi.Size(), nil
}

// helperReader reads a file in the home through the helper's read, one
// MiB at a time.
type helperReader struct {
	ctx  context.Context
	e    Env
	a    helper.Account
	name string
	off  int64
	size int64
}

func (r *helperReader) Read(b []byte) (int, error) {
	res, err := r.e.Helper.Read(r.ctx, r.a, r.name, r.off, int64(min(len(b), helper.MaxReadBytes)))
	if err != nil {
		return 0, err
	}
	r.size = res.Size
	if len(res.Data) == 0 {
		return 0, io.EOF
	}
	n := copy(b, res.Data)
	r.off += int64(n)
	return n, nil
}

func (r *helperReader) Close() error { return nil }

func openHelper(ctx context.Context, e Env, a helper.Account, name string, offset int64) (io.ReadCloser, int64, error) {
	fi, err := e.Helper.Stat(ctx, a, name)
	if err != nil {
		return nil, 0, err
	}
	if !fi.Mode.IsRegular() {
		return nil, 0, fmt.Errorf("%s isn't a regular file", name)
	}
	return &helperReader{ctx: ctx, e: e, a: a, name: name, off: offset, size: fi.Size}, fi.Size, nil
}

// readPlain reads an uncompressed file: back from an offset (or the end) or
// forward from one, one window of at most 1 MiB, or a search forward from an
// offset (or the start). A window inside one long line comes back as a cut
// piece of it, so a page always moves on, whatever a line's length.
func readPlain(ctx context.Context, open func(int64) (io.ReadCloser, int64, error), p contract.LogsReadParams) (contract.LogsReadResult, error) {
	n := p.Limit.Lines()
	var from int64
	if p.Offset != nil {
		from = int64(*p.Offset)
	}
	if p.Search != "" {
		rc, _, err := open(from)
		if err != nil {
			return contract.LogsReadResult{}, err
		}
		defer rc.Close()
		f := &fileReader{r: rc, base: from}
		return readStream(ctx, f, f, p)
	}
	if p.Direction == contract.LogForward {
		rc, size, err := open(from)
		if err != nil {
			return contract.LogsReadResult{}, err
		}
		defer rc.Close()
		at := min(from, size)
		buf, err := readWindow(rc, window)
		if err != nil {
			return contract.LogsReadResult{}, err
		}
		var lines []contract.FileLogLine
		end := at
		forEachLine(bytes.NewReader(buf), at, nil, func(l contract.FileLogLine, next int64) bool {
			lines, end = append(lines, l), next
			return len(lines) < n
		})
		// A full window without a line end; a shorter one is a line still
		// being written.
		if len(lines) == 0 && len(buf) == window {
			lines, end = []contract.FileLogLine{cutPiece(at, buf)}, at+window
		}
		if err := ctx.Err(); err != nil {
			return contract.LogsReadResult{}, err
		}
		if m := fitting(lines); m < len(lines) {
			lines, end = lines[:m], lines[m].Offset
		}
		return fileResult(lines, end), nil
	}
	rc, size, err := open(0)
	if err != nil {
		return contract.LogsReadResult{}, err
	}
	rc.Close()
	before := size
	if p.Offset != nil {
		before = min(from, size)
	}
	start := max(0, before-window)
	rc, _, err = open(start)
	if err != nil {
		return contract.LogsReadResult{}, err
	}
	defer rc.Close()
	buf, err := readWindow(rc, before-start)
	if err != nil {
		return contract.LogsReadResult{}, err
	}
	if err := ctx.Err(); err != nil {
		return contract.LogsReadResult{}, err
	}
	whole, stop := buf, before
	if before < size && !bytes.HasSuffix(buf, []byte("\n")) {
		// An offset inside a long line: its head ends here and is shown too.
		whole, stop = append(slices.Clip(buf), '\n'), before+1
	}
	lines := lastLines(bytes.NewReader(whole), start, stop, n, start == 0)
	if len(lines) == 0 && start > 0 {
		lines = []contract.FileLogLine{cutPiece(start, buf)}
	}
	res := fileResult(newestFitting(lines), before)
	if len(lines) == 0 {
		res.BackOffset = nil // the whole file was read: nothing is older
	}
	return res, nil
}

// readWindow reads size bytes, or what there is of them, in as few reads as
// the reader allows: through the helper each one is a process.
func readWindow(r io.Reader, size int64) ([]byte, error) {
	buf := make([]byte, size)
	k, err := io.ReadFull(r, buf)
	if errors.Is(err, io.EOF) || errors.Is(err, io.ErrUnexpectedEOF) {
		err = nil
	}
	return buf[:k], err
}

// cutPiece is the start of a window that lies inside one line, cut and marked.
func cutPiece(offset int64, b []byte) contract.FileLogLine {
	b, _, _ = bytes.Cut(b, []byte("\n"))
	return contract.FileLogLine{Offset: offset, Text: string(b[:min(len(b), maxLineBytes)]), Cut: true}
}

// readStream reads a stream that can't seek (an archive, or a search) from
// its start: back keeps the last lines before the offset, forward takes the
// lines from it, a search the matching ones. The stream r is f or what is
// decompressed from it. An archive that is damaged or cut off shows the lines
// up to there, but a file that can't be read to its end is an error.
func readStream(ctx context.Context, f *fileReader, r io.Reader, p contract.LogsReadParams) (contract.LogsReadResult, error) {
	readErr := func() error { return cmp.Or(ctx.Err(), f.err) }
	var from int64 = -1
	if p.Offset != nil {
		from = int64(*p.Offset)
	}
	if p.Search != "" {
		matches, next, stopped := search(ctx, r, f.base, from, p.Search)
		if err := readErr(); err != nil {
			return contract.LogsReadResult{}, err
		}
		res := fileResult(matches, next)
		res.SearchStopped = stopped
		return res, nil
	}
	n := p.Limit.Lines()
	canceled := func() bool { return ctx.Err() != nil }
	if p.Direction == contract.LogForward {
		var lines []contract.FileLogLine
		end := int64(0)
		forEachLine(r, f.base, canceled, func(l contract.FileLogLine, next int64) bool {
			end = next
			if l.Offset < from {
				return true
			}
			lines = append(lines, l)
			return len(lines) < n
		})
		if err := readErr(); err != nil {
			return contract.LogsReadResult{}, err
		}
		if len(lines) == 0 {
			end = max(end, from)
		}
		if m := fitting(lines); m < len(lines) {
			lines, end = lines[:m], lines[m].Offset
		}
		return fileResult(lines, end), nil
	}
	var ring []contract.FileLogLine
	end := int64(0)
	forEachLine(r, f.base, canceled, func(l contract.FileLogLine, next int64) bool {
		if from >= 0 && next > from {
			return false
		}
		end = next
		ring = append(ring, l)
		if len(ring) > n {
			ring = ring[1:]
		}
		return true
	})
	if err := readErr(); err != nil {
		return contract.LogsReadResult{}, err
	}
	return fileResult(newestFitting(ring), end), nil
}

// fileResult sets where to read next: back from the first line, null at
// the start of the file; forward from end.
func fileResult(lines []contract.FileLogLine, end int64) contract.LogsReadResult {
	res := contract.LogsReadResult{Lines: lines, Entries: []contract.JournalEntry{}}
	if res.Lines == nil {
		res.Lines = []contract.FileLogLine{}
	}
	if len(lines) > 0 && lines[0].Offset > 0 {
		back := lines[0].Offset
		res.BackOffset = &back
	} else if len(lines) == 0 && end > 0 {
		res.BackOffset = &end
	}
	res.ForwardOffset = &end
	return res
}

// fileReader reads a file from its offset base on and keeps the error that
// ended the reading before the end.
type fileReader struct {
	r    io.Reader
	base int64
	err  error
}

func (f *fileReader) Read(b []byte) (int, error) {
	n, err := f.r.Read(b)
	if err != nil && err != io.EOF {
		f.err = err
	}
	return n, err
}

// forEachLine calls fn with each complete line from r, which starts at
// offset base, and the offset after it, until fn answers false or stop
// answers true (checked before every read). A last line without its newline
// is left for a later read. At most maxLineBytes of a line are kept and
// marked cut; the rest is read and dropped, so a long line costs no more
// memory than a short one.
func forEachLine(r io.Reader, base int64, stop func() bool, fn func(l contract.FileLogLine, next int64) bool) {
	br := bufio.NewReaderSize(r, 64<<10)
	off := base
	for {
		var text []byte
		var n int64
		cut := false
		for {
			if stop != nil && stop() {
				return
			}
			chunk, err := br.ReadSlice('\n')
			n += int64(len(chunk))
			if err == nil {
				chunk = chunk[:len(chunk)-1]
			}
			if room := maxLineBytes - len(text); len(chunk) > room {
				text, cut = append(text, chunk[:max(room, 0)]...), true
			} else {
				text = append(text, chunk...)
			}
			if errors.Is(err, bufio.ErrBufferFull) {
				continue
			}
			if err != nil {
				return // EOF or a line still being written
			}
			break
		}
		next := off + n
		if !fn(contract.FileLogLine{Offset: off, Text: string(text), Cut: cut}, next) {
			return
		}
		off = next
	}
}

// lastLines reads the lines of r, which starts at base, and answers the last
// n that end at or before stop. Unless atStart, the first, partial line of
// the window is dropped.
func lastLines(r io.Reader, base, stop int64, n int, atStart bool) []contract.FileLogLine {
	var lines []contract.FileLogLine
	first := !atStart
	forEachLine(r, base, nil, func(l contract.FileLogLine, next int64) bool {
		if first {
			first = false
			return true
		}
		if next > stop {
			return false
		}
		lines = append(lines, l)
		if len(lines) > n {
			lines = lines[1:]
		}
		return true
	})
	return lines
}

// readThroughHelper reads the current PHP error log inside the home: tail
// back, read forward, search forward, all as the site user (§5.6).
func readThroughHelper(ctx context.Context, e Env, src source, p contract.LogsReadParams) (contract.LogsReadResult, error) {
	fi, err := e.Helper.Stat(ctx, src.acct, src.path)
	if err != nil {
		return contract.LogsReadResult{}, err
	}
	if !fi.Mode.IsRegular() {
		return contract.LogsReadResult{}, fmt.Errorf("%s isn't a regular file", src.path)
	}
	var from int64
	if p.Offset != nil {
		from = int64(*p.Offset)
	}
	toLines := func(hl []helper.Line) []contract.FileLogLine {
		out := make([]contract.FileLogLine, 0, len(hl))
		for _, l := range hl {
			out = append(out, contract.FileLogLine{Offset: l.Offset, Text: l.Text, Cut: l.Cut})
		}
		return out
	}
	switch {
	case p.Search != "":
		r, err := e.Helper.Search(ctx, src.acct, src.path, from, p.Search, helper.MaxSearchMatches)
		if err != nil {
			return contract.LogsReadResult{}, err
		}
		matches, next, stopped := toLines(r.Matches), r.Next, r.Stopped
		if m := fitting(matches); m < len(matches) {
			matches, next, stopped = matches[:m], matches[m].Offset, "size"
		}
		res := fileResult(matches, next)
		res.SearchStopped = stopped
		return res, nil
	case p.Direction == contract.LogForward:
		return readPlain(ctx, func(off int64) (io.ReadCloser, int64, error) {
			return openHelper(ctx, e, src.acct, src.path, off)
		}, p)
	}
	before := int64(-1)
	if p.Offset != nil {
		before = from
	}
	t, err := e.Helper.Tail(ctx, src.acct, src.path, before, p.Limit.Lines())
	if err != nil {
		return contract.LogsReadResult{}, err
	}
	end := t.Size
	if before >= 0 {
		end = min(before, t.Size)
	}
	return fileResult(newestFitting(toLines(t.Lines)), end), nil
}

// searchClock and searchTimeout are package variables so tests can drive
// a search past its time limit.
var (
	searchClock   = time.Now
	searchTimeout = 10 * time.Second
)

// MaxSearchMatches is where a search stops (§11.2).
const MaxSearchMatches = 2000

// search scans r, which starts at base, for lines holding q as plain text
// in any case (contract.LogSearch.Match, never a regex), until 2,000
// matches, a full reply, 10 seconds or the end, and says which. Lines before
// from are only read past: an archive can't be opened in the middle.
func search(ctx context.Context, r io.Reader, base, from int64, q contract.LogSearch) ([]contract.FileLogLine, int64, string) {
	start := searchClock()
	var matches []contract.FileLogLine
	next, stopped := base, "end"
	size := 0
	timedOut := func() bool {
		if ctx.Err() != nil || searchClock().Sub(start) >= searchTimeout {
			stopped = "time"
			return true
		}
		return false
	}
	forEachLine(r, base, timedOut, func(l contract.FileLogLine, after int64) bool {
		next = max(after, from)
		if l.Offset >= from && q.Match(l.Text) {
			if size += encodedSize(l); size > maxReplyBytes {
				next, stopped = l.Offset, "size" // this one is read again
				return false
			}
			matches = append(matches, l)
			if len(matches) >= MaxSearchMatches {
				stopped = "matches"
				return false
			}
		}
		return true
	})
	return matches, next, stopped
}
