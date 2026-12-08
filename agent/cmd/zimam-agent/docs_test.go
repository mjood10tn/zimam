package main

import (
	"fmt"
	"go/ast"
	"go/parser"
	"go/token"
	"maps"
	"os"
	"os/exec"
	"path/filepath"
	"regexp"
	"slices"
	"strconv"
	"strings"
	"testing"
	"unicode"
)

// The public docs may only name subcommands and flags this package defines
// (R08-D2 (b)). The source is read with go/parser, so no production file
// changes: the subcommand map in main.go and every flag.FlagSet definition.

// cliSource is what the package's own source defines.
type cliSource struct {
	subs     map[string]bool
	flags    map[string]map[string]bool // flag set name -> flag names, without dashes
	problems []string                   // flag sets the scan could not attribute to a name
}

// flagNameArg is the index of the flag's name among a FlagSet method's arguments.
var flagNameArg = map[string]int{
	"String": 0, "Bool": 0, "Int": 0, "Int64": 0, "Uint": 0, "Uint64": 0, "Float64": 0, "Duration": 0,
	"Func": 0, "BoolFunc": 0,
	"StringVar": 1, "BoolVar": 1, "IntVar": 1, "Int64Var": 1, "UintVar": 1, "Uint64Var": 1,
	"Float64Var": 1, "DurationVar": 1, "Var": 1, "TextVar": 1,
}

func stringLit(e ast.Expr) (string, bool) {
	lit, ok := e.(*ast.BasicLit)
	if !ok || lit.Kind != token.STRING {
		return "", false
	}
	s, err := strconv.Unquote(lit.Value)
	return s, err == nil
}

func readCLISource(t *testing.T, dir string) cliSource {
	t.Helper()
	entries, err := os.ReadDir(dir)
	if err != nil {
		t.Fatal(err)
	}
	src := cliSource{subs: map[string]bool{}, flags: map[string]map[string]bool{}}
	fset := token.NewFileSet()
	for _, e := range entries {
		name := e.Name()
		if !strings.HasSuffix(name, ".go") || strings.HasSuffix(name, "_test.go") {
			continue
		}
		file, err := parser.ParseFile(fset, filepath.Join(dir, name), nil, 0)
		if err != nil {
			t.Fatal(err)
		}
		attributed := 0
		for _, decl := range file.Decls {
			switch d := decl.(type) {
			case *ast.GenDecl:
				collectSubcommands(d, src.subs)
			case *ast.FuncDecl:
				if d.Body != nil {
					attributed += collectFlags(fset, d.Body, &src)
				}
			}
		}
		src.problems = append(src.problems, unattributedFlagSets(fset, file, attributed)...)
	}
	return src
}

// collectSubcommands adds the keys of `var subcommands = map[…]…{…}`.
func collectSubcommands(d *ast.GenDecl, into map[string]bool) {
	for _, spec := range d.Specs {
		vs, ok := spec.(*ast.ValueSpec)
		if !ok || len(vs.Names) != 1 || vs.Names[0].Name != "subcommands" || len(vs.Values) != 1 {
			continue
		}
		lit, ok := vs.Values[0].(*ast.CompositeLit)
		if !ok {
			continue
		}
		for _, el := range lit.Elts {
			if kv, ok := el.(*ast.KeyValueExpr); ok {
				if s, ok := stringLit(kv.Key); ok {
					into[s] = true
				}
			}
		}
	}
}

// collectFlags records, in source order, each `fs := flag.NewFlagSet("x", …)`
// or `var fs = flag.NewFlagSet("x", …)` in body and the flags defined on fs,
// and reports a flag whose name is not a string literal. It returns how many
// flag sets it attributed to a name.
func collectFlags(fset *token.FileSet, body *ast.BlockStmt, src *cliSource) int {
	sets := map[string]string{} // variable -> flag set name
	bind := func(v string, value ast.Expr) {
		call, ok := value.(*ast.CallExpr)
		if !ok || len(call.Args) == 0 || !isSelector(call.Fun, "flag", "NewFlagSet") {
			return
		}
		if name, ok := stringLit(call.Args[0]); ok {
			sets[v] = name
			if src.flags[name] == nil {
				src.flags[name] = map[string]bool{}
			}
		}
	}
	ast.Inspect(body, func(n ast.Node) bool {
		switch n := n.(type) {
		case *ast.AssignStmt:
			if len(n.Lhs) != 1 || len(n.Rhs) != 1 {
				return true
			}
			if v, ok := n.Lhs[0].(*ast.Ident); ok {
				bind(v.Name, n.Rhs[0])
			}
		case *ast.ValueSpec:
			if len(n.Names) == 1 && len(n.Values) == 1 {
				bind(n.Names[0].Name, n.Values[0])
			}
		case *ast.CallExpr:
			sel, ok := n.Fun.(*ast.SelectorExpr)
			if !ok {
				return true
			}
			x, ok := sel.X.(*ast.Ident)
			if !ok || sets[x.Name] == "" {
				return true
			}
			if i, ok := flagNameArg[sel.Sel.Name]; ok && i < len(n.Args) {
				if s, ok := stringLit(n.Args[i]); ok {
					src.flags[sets[x.Name]][s] = true
				} else {
					src.problems = append(src.problems, fmt.Sprintf("%s: %s.%s names its flag with no string literal", fset.Position(n.Pos()), x.Name, sel.Sel.Name))
				}
			}
		}
		return true
	})
	return len(sets)
}

// unattributedFlagSets reports what collectFlags cannot see in file: a
// NewFlagSet that no local variable names, a *flag.FlagSet passed around
// (flags may be defined elsewhere) and flags on the global flag.CommandLine.
func unattributedFlagSets(fset *token.FileSet, file *ast.File, attributed int) []string {
	var problems []string
	newSets := 0
	ast.Inspect(file, func(n ast.Node) bool {
		sel, ok := n.(*ast.SelectorExpr)
		if !ok {
			return true
		}
		switch {
		case isSelector(sel, "flag", "NewFlagSet"):
			newSets++
		case isSelector(sel, "flag", "FlagSet"), isSelector(sel, "flag", "CommandLine"):
			problems = append(problems, fmt.Sprintf("%s: flag.%s used; its flags cannot be attributed", fset.Position(sel.Pos()), sel.Sel.Name))
		default:
			if _, def := flagNameArg[sel.Sel.Name]; def && isSelector(sel, "flag", sel.Sel.Name) {
				problems = append(problems, fmt.Sprintf("%s: flag.%s defines a global flag", fset.Position(sel.Pos()), sel.Sel.Name))
			}
		}
		return true
	})
	if newSets != attributed {
		problems = append(problems, fmt.Sprintf("%s: %d flag.NewFlagSet calls, %d attributed to a named variable", fset.Position(file.Pos()), newSets, attributed))
	}
	return problems
}

func isSelector(e ast.Expr, pkg, name string) bool {
	sel, ok := e.(*ast.SelectorExpr)
	if !ok || sel.Sel.Name != name {
		return false
	}
	x, ok := sel.X.(*ast.Ident)
	return ok && x.Name == pkg
}

// docCommand is one `zimam-agent <subcommand> [-flag …]` written in a doc.
type docCommand struct {
	sub   string // "" when the doc names no real subcommand
	flags []string
	text  string
}

var (
	// fenceRE finds a fence and the first word of its info string.
	fenceRE = regexp.MustCompile("^\\s*(?:```|~~~)\\s*([^\\s`]*)")
	// messageVerbs start a message the agent prints, never a subcommand:
	// `zimam-agent has no member but zimam`.
	messageVerbs = map[string]bool{"is": true, "has": true, "does": true, "runs": true}
	// inlineRE finds code spans in prose.
	inlineRE = regexp.MustCompile("`([^`]+)`")
	// promptRE finds a console prompt: "$ ", "# ", "user@host:~$ ".
	promptRE = regexp.MustCompile(`^(?:[\w.-]+@[\w.-]+:\S*)?[$#] `)
	// commandRE finds zimam-agent as the command word, with or without a
	// path. A command starts at the start of a segment, after a pipe, ";",
	// "&" or "(" (so "$(zimam-agent …)" counts) or after sudo anywhere.
	// Before zimam-agent may stand words that run what follows: sudo, env,
	// command, their options (sudo's -u, -g … take a value), VAR=value and
	// the shell keywords if, then, elif, else, do, while, until and "!".
	// "journalctl -u zimam-agent" and "ls /usr/local/bin/zimam-agent" are not
	// commands.
	commandRE = regexp.MustCompile(`(?:^|[|;&(]|\bsudo\s)\s*(?:(?:sudo|env|command|if|then|elif|else|do|while|until|!|-[CDghprTtUu]\s+\S+|-\S+|\w+=\S*)\s+)*(?:[^\s|;&(]*/)?zimam-agent[ \t]+([^|;&<>]+)`)
)

// commandsIn finds the commands in a doc's code: inline spans and fenced
// blocks untagged or tagged bash, sh, shell or console (only prompt lines),
// with "\" continuations joined. It never reads prose, diagrams or program
// output, so "zimam-agent runs as root" is not a command.
func commandsIn(doc string, subs map[string]bool) []docCommand {
	var segs []string
	fenced, shell, console, pending := false, false, false, ""
	for _, line := range strings.Split(doc, "\n") {
		if m := fenceRE.FindStringSubmatch(line); m != nil {
			fenced = !fenced
			tag := strings.ToLower(m[1])
			shell = slices.Contains([]string{"", "bash", "sh", "shell", "console"}, tag)
			console = tag == "console"
			pending = ""
			continue
		}
		if !fenced {
			for _, m := range inlineRE.FindAllStringSubmatch(line, -1) {
				segs = append(segs, m[1])
			}
			continue
		}
		line = strings.TrimSpace(line)
		switch {
		case !shell:
			continue
		case console && pending == "":
			prompt := promptRE.FindString(line)
			if prompt == "" {
				continue // output
			}
			line = line[len(prompt):]
		case !console && strings.HasPrefix(line, "#"):
			continue // a comment
		}
		if joined, more := strings.CutSuffix(line, "\\"); more {
			pending += joined + " "
			continue
		}
		segs = append(segs, strings.TrimPrefix(pending+line, "$ "))
		pending = ""
	}
	var out []docCommand
	for _, seg := range segs {
		for _, m := range commandRE.FindAllStringSubmatch(seg, -1) {
			toks := strings.Fields(m[1])
			// An unquoted "#" starts a comment, and "--" ends the flags.
			if i := slices.IndexFunc(toks, func(s string) bool { return s == "--" || strings.HasPrefix(s, "#") }); i >= 0 {
				toks = toks[:i]
			}
			// A subcommand starts with a letter: "$SUB", "[…]", "(Go, root)"
			// and "0.7.1 is older than 0.8.0" are placeholders or prose.
			if len(toks) == 0 || !unicode.IsLetter(rune(toks[0][0])) {
				continue
			}
			for i := range toks {
				toks[i] = strings.Trim(toks[i], `[],.)"'`)
			}
			n := 1
			if len(toks) > 1 && subs[toks[0]+" "+strings.TrimSuffix(toks[1], ":")] {
				n = 2
			}
			if strings.HasSuffix(toks[n-1], ":") {
				continue // a message: `zimam-agent version: "x" isn't a SemVer version`
			}
			cmd := docCommand{text: "zimam-agent " + strings.TrimSpace(m[1])}
			if sub := strings.Join(toks[:n], " "); subs[sub] {
				cmd.sub = sub
			} else if messageVerbs[toks[0]] {
				continue // a message: `zimam-agent has members besides zimam: alice.`
			} else {
				n = len(toks) // unknown subcommand: its flags are not judged
			}
			for _, tok := range toks[n:] {
				if !strings.HasPrefix(tok, "-") {
					continue
				}
				// Go's flag package takes one dash or two.
				if name, _, _ := strings.Cut(strings.TrimLeft(tok, "-"), "="); name != "" {
					cmd.flags = append(cmd.flags, name)
				}
			}
			out = append(out, cmd)
		}
	}
	return out
}

// unknownProblems lists what doc names that the source does not define.
func unknownProblems(src cliSource, name, doc string) []string {
	var problems []string
	for _, c := range commandsIn(doc, src.subs) {
		if c.sub == "" {
			problems = append(problems, name+": unknown subcommand in `"+c.text+"`")
			continue
		}
		for _, f := range c.flags {
			if !src.flags[c.sub][f] {
				problems = append(problems, fmt.Sprintf("%s: `zimam-agent %s` has no flag %q", name, c.sub, f))
			}
		}
	}
	return problems
}

// coverageProblems lists the subcommands and flags that doc leaves out.
func coverageProblems(src cliSource, name, doc string) []string {
	named := map[string]map[string]bool{}
	for _, c := range commandsIn(doc, src.subs) {
		if named[c.sub] == nil {
			named[c.sub] = map[string]bool{}
		}
		for _, f := range c.flags {
			named[c.sub][f] = true
		}
	}
	var problems []string
	for sub := range src.subs {
		if named[sub] == nil {
			problems = append(problems, name+": does not name `zimam-agent "+sub+"`")
		}
		for f := range src.flags[sub] {
			if !named[sub][f] {
				problems = append(problems, name+": does not name `zimam-agent "+sub+"` --"+f)
			}
		}
	}
	slices.Sort(problems)
	return problems
}

// publicDocs reads the tracked public docs, the same set docs-check.sh scans
// (any file under docs/, README.md, SECURITY.md, CONTRIBUTING.md). A
// local-only file is never listed, so never read. A missing git fails.
func publicDocs(t *testing.T) map[string]string {
	t.Helper()
	root, err := exec.Command("git", "rev-parse", "--show-toplevel").Output()
	if err != nil {
		t.Fatalf("git is needed to list the tracked docs: %v", err)
	}
	cmd := exec.Command("git", "ls-files", "-z", "--", "docs", "README.md", "SECURITY.md", "CONTRIBUTING.md")
	cmd.Dir = strings.TrimSpace(string(root))
	list, err := cmd.Output()
	if err != nil {
		t.Fatalf("git ls-files: %v", err)
	}
	docs := map[string]string{}
	for _, f := range strings.Split(strings.TrimRight(string(list), "\x00"), "\x00") {
		b, err := os.ReadFile(filepath.Join(cmd.Dir, f))
		if err != nil {
			t.Fatal(err)
		}
		docs[f] = string(b)
	}
	if docs["docs/reference/cli.md"] == "" {
		t.Fatal("docs/reference/cli.md is not tracked")
	}
	return docs
}

func readFixture(t *testing.T, name string) string {
	t.Helper()
	b, err := os.ReadFile(filepath.Join("testdata", "docs", name))
	if err != nil {
		t.Fatal(err)
	}
	return string(b)
}

func TestSourceFlagsAreFound(t *testing.T) {
	src := readCLISource(t, ".")
	for sub, flag := range map[string]string{
		"panel setup-link": "clear-ip-allowlist",
		"bootstrap":        "repair",
		"version":          "at-least",
	} {
		if !src.flags[sub][flag] {
			t.Errorf("--%s of %q not found in the source", flag, sub)
		}
	}
	for _, sub := range []string{"serve", "change revert", "hook cert-deployed", "backup run", "job run"} {
		if !src.subs[sub] {
			t.Errorf("subcommand %q not found in the source", sub)
		}
	}
	for set := range src.flags {
		if !src.subs[set] {
			t.Errorf("flag set %q is not a subcommand", set)
		}
	}
	for _, p := range src.problems {
		t.Error(p)
	}
}

func TestSourceScanReportsFlagSetsItCannotAttribute(t *testing.T) {
	dir := t.TempDir()
	write := func(name, code string) {
		if err := os.WriteFile(filepath.Join(dir, name), []byte("package main\n\nimport \"flag\"\n\n"+code), 0o644); err != nil {
			t.Fatal(err)
		}
	}
	write("ok.go", `func a() { var fs = flag.NewFlagSet("a", flag.ContinueOnError); fs.Bool("one", false, "") }`)
	write("helper.go", `func b(fs *flag.FlagSet) { fs.Bool("two", false, "") }`)
	write("chained.go", `func c() { flag.NewFlagSet("c", 0).Bool("three", false, "") }`)
	write("global.go", `var _ = flag.String("four", "", "")`)
	write("commandline.go", `func e() { flag.CommandLine.Bool("five", false, "") }`)
	write("nonliteral.go", `const six = "six"; func d() { fs := flag.NewFlagSet("d", 0); fs.Bool(six, false, "") }`)
	src := readCLISource(t, dir)
	if !src.flags["a"]["one"] {
		t.Errorf("--one of a `var fs = flag.NewFlagSet` is not found: %v", src.flags)
	}
	got := strings.Join(src.problems, "\n")
	for _, want := range []string{"helper.go", "chained.go", "global.go", "commandline.go", "nonliteral.go"} {
		if !strings.Contains(got, want) {
			t.Errorf("no problem reported for %s:\n%s", want, got)
		}
	}
	if strings.Contains(got, "ok.go") {
		t.Errorf("a problem reported for ok.go:\n%s", got)
	}
}

func TestDocsNameOnlyRealSubcommandsAndFlags(t *testing.T) {
	src := readCLISource(t, ".")
	docs := publicDocs(t)
	for _, name := range slices.Sorted(maps.Keys(docs)) {
		for _, p := range unknownProblems(src, name, docs[name]) {
			t.Error(p)
		}
	}

	bad := readFixture(t, "bad.md")
	got := strings.Join(unknownProblems(src, "bad.md", bad), "\n")
	wants := []string{"unknown subcommand in `zimam-agent frobnicate"}
	// Each line of the fixture names its own made-up flag.
	for _, m := range regexp.MustCompile(`-(made-up[\w-]*)`).FindAllStringSubmatch(bad, -1) {
		wants = append(wants, fmt.Sprintf("has no flag %q", m[1]))
	}
	for _, want := range wants {
		if !strings.Contains(got, want) {
			t.Errorf("the fixture's problems lack %q:\n%s", want, got)
		}
	}
}

// TestDocsAcceptWhatIsNotACommand checks that commands in other forms (a
// service name, a path, a substitution) and the agent's messages are not
// taken for zimam-agent subcommands, and that valid continued lines and
// one-dash flags pass.
func TestDocsAcceptWhatIsNotACommand(t *testing.T) {
	src := readCLISource(t, ".")
	ok := readFixture(t, "ok.md")
	if p := unknownProblems(src, "ok.md", ok); len(p) != 0 {
		t.Errorf("valid fixture rejected:\n%s", strings.Join(p, "\n"))
	}
	if c := commandsIn(ok, src.subs); len(c) < 5 {
		t.Errorf("the fixture's real commands were not found: %+v", c)
	}
}

func TestCLIReferenceCoversEveryFlag(t *testing.T) {
	src := readCLISource(t, ".")
	const ref = "docs/reference/cli.md"
	for _, p := range coverageProblems(src, ref, publicDocs(t)[ref]) {
		t.Error(p)
	}

	got := strings.Join(coverageProblems(src, "fixture", readFixture(t, "cli-missing-repair.md")), "\n")
	if !strings.Contains(got, "--repair") {
		t.Errorf("a reference without --repair passed:\n%q", got)
	}
}
