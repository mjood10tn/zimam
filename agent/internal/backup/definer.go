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
var viewDefiner = regexp.MustCompile(`^(/\*!50013 )` + definer + ` (SQL SECURITY )`)
var blockDefiners = []*regexp.Regexp{
	regexp.MustCompile(`^(/\*!50003 CREATE\*/ )/\*!50017 ` + definer + `\*/ (/\*!50003 TRIGGER )`),
	regexp.MustCompile(`^(/\*!50106 CREATE\*/ )/\*!50117 ` + definer + `\*/ (/\*!50106 EVENT )`),
	regexp.MustCompile(`^(CREATE )` + definer + ` ((?:FUNCTION|PROCEDURE) )`),
}

const viewStart = "/*!50001 CREATE ALGORITHM="

// definerFilter removes the DEFINER= clause that mysqldump writes into a
// view, trigger, event, procedure or function, so the account that loads the
// dump owns the object. It is not a security check: nothing relies on it to
// keep a dump from naming another account. It reads line by line and knows
// mysqldump's layout only; the accepted limit is that a line inside a routine
// body, in a multi-line string, that looks like a clause is changed too.
type definerFilter struct {
	br      *bufio.Reader
	out     []byte // data waiting for Read; points into br's buffer or a copy
	err     error
	inBlock bool   // after a line that is exactly "DELIMITER ;;"
	stmt    bool   // the next line starts a statement of the block
	algo    bool   // the previous line began a view's CREATE ALGORITHM=
	cont    bool   // the line being read is a continuation of a long one
	curAlgo bool   // the current line began a view's CREATE ALGORITHM=
	tail    []byte // last two bytes of the current line so far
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

	if !f.cont {
		f.curAlgo = bytes.HasPrefix(content, []byte(viewStart))
		switch {
		case f.inBlock && f.stmt && complete && string(content) == "DELIMITER ;":
			f.inBlock = false
		case !f.inBlock && complete && string(content) == "DELIMITER ;;":
			f.inBlock, opened = true, true
		case !f.inBlock && f.algo:
			f.out = replaceDefiner(piece, viewDefiner)
		case f.inBlock && f.stmt:
			for _, re := range blockDefiners {
				if out := replaceDefiner(piece, re); len(out) != len(piece) {
					f.out = out
					break
				}
			}
		}
	}
	f.tail = append(f.tail, content...)
	if len(f.tail) > 2 {
		f.tail = f.tail[len(f.tail)-2:]
	}
	f.cont = !complete
	if complete {
		f.stmt = opened || f.inBlock && string(f.tail) == ";;"
		f.algo, f.tail = f.curAlgo, f.tail[:0]
	}
}

func replaceDefiner(line []byte, re *regexp.Regexp) []byte {
	m := re.FindSubmatchIndex(line)
	if m == nil {
		return line
	}
	out := append([]byte{}, line[m[2]:m[3]]...)
	out = append(out, line[m[4]:m[5]]...)
	return append(out, line[m[1]:]...)
}
