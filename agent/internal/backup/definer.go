package backup

import (
	"bufio"
	"bytes"
	"io"
	"regexp"
)

const definerName = "(?:`(?:[^`]|``)*`|\"(?:[^\"]|\"\")*\")"
const definer = "DEFINER=" + definerName + "@" + definerName

// A match is replaced by its two groups, ${1}${2}; the rest of the line stays.
var (
	viewStart     = []byte("/*!50001 CREATE ALGORITHM=")
	viewDefiner   = regexp.MustCompile(`^(/\*!50013 )` + definer + ` (SQL SECURITY )`)
	blockDefiners = []*regexp.Regexp{
		regexp.MustCompile(`^(/\*!50003 CREATE\*/ )/\*!50017 ` + definer + `\*/ (/\*!50003 TRIGGER )`),
		regexp.MustCompile(`^(/\*!50106 CREATE\*/ )/\*!50117 ` + definer + `\*/ (/\*!50106 EVENT )`),
		regexp.MustCompile(`^(CREATE )` + definer + ` ((?:FUNCTION|PROCEDURE) )`),
	}
	keepGroups = []byte("${1}${2}")
)

// definerFilter removes the DEFINER= clause that mysqldump writes into a
// view, trigger, event, procedure or function, so the account that loads the
// dump owns the object (spec D3). It is not a security check: nothing relies
// on it to keep a dump from naming another account. It reads line by line and
// knows mysqldump's layout only; the accepted limit (spec D3) is that a line
// inside a routine body, in a multi-line string, that looks like a clause is
// changed too.
type definerFilter struct {
	br              *bufio.Reader
	out             []byte // data waiting for Read; points into br's buffer or a copy
	err             error
	inBlock         bool   // after a line that is exactly "DELIMITER ;;"
	atStmtStart     bool   // the next line starts a statement of the block
	afterViewStart  bool   // the previous line began a view's CREATE ALGORITHM=
	midLine         bool   // the piece being read continues a long line
	lineIsViewStart bool   // the current line began a view's CREATE ALGORITHM=
	tail            []byte // last two bytes of the current line so far
}

func newDefinerFilter(r io.Reader) io.Reader {
	return &definerFilter{br: bufio.NewReaderSize(r, 64<<10)}
}

func (f *definerFilter) Read(p []byte) (int, error) {
	for len(f.out) == 0 {
		if f.err != nil {
			return 0, f.err
		}
		f.fill()
	}
	n := copy(p, f.out)
	f.out = f.out[n:]
	return n, nil
}

// fill reads one piece of a line (a whole line, or 64 KiB of a long one) and
// sets f.out to what the loader should see.
func (f *definerFilter) fill() {
	piece, err := f.br.ReadSlice('\n')
	if err == bufio.ErrBufferFull {
		err = nil
	}
	f.err = err
	complete := bytes.HasSuffix(piece, []byte{'\n'})
	content := bytes.TrimSuffix(piece, []byte{'\n'})
	f.out = piece
	opened := false // this line opens a block, so the next one starts a statement

	if !f.midLine {
		f.lineIsViewStart = bytes.HasPrefix(content, viewStart)
		switch {
		case f.inBlock && f.atStmtStart && complete && string(content) == "DELIMITER ;":
			f.inBlock = false
		case !f.inBlock && complete && string(content) == "DELIMITER ;;":
			f.inBlock, opened = true, true
		case !f.inBlock && f.afterViewStart:
			f.out = viewDefiner.ReplaceAll(piece, keepGroups)
		case f.inBlock && f.atStmtStart:
			for _, re := range blockDefiners {
				if re.Match(piece) {
					f.out = re.ReplaceAll(piece, keepGroups)
					break
				}
			}
		}
	}
	f.tail = append(f.tail, content[max(0, len(content)-2):]...)
	if len(f.tail) > 2 {
		f.tail = f.tail[len(f.tail)-2:]
	}
	f.midLine = !complete
	if complete {
		f.atStmtStart = opened || f.inBlock && string(f.tail) == ";;"
		f.afterViewStart, f.tail = f.lineIsViewStart, f.tail[:0]
	}
}
