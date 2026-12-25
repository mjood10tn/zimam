package templates

import (
	"fmt"
	"io/fs"
	"maps"
	"regexp"
	"slices"
	"testing"
	"text/template"
	tree "text/template/parse"
)

// oneWay are the branches that only ever go one way, with what rules out the
// other side. An entry that no longer names such a branch fails.
var oneWay = map[string]string{
	`fail2ban/zimam.local {{range .Cloudflare}} false`:                    "stands inside {{if .Cloudflare}}",
	`fail2ban/zimam.local {{range .Jails}} false`:                         "fail2ban.config's params hold every jail",
	`fail2ban/zimam.local {{if eq (safe .Name) "zimam-site-auth"}} false`: "the contract knows no fourth jail",
	`nginx/htpasswd {{range .Users}} false`:                               "password protection that is on needs a user",
	`nginx/security.conf {{range .IPAllow}} false`:                        "stands inside {{if .IPAllow}}",
	`nginx/site.conf {{range $i, $a := .Aliases}} false`:                  "used inside {{if and .Aliases .RedirectAliases}}",
	`nginx/zimam-realip.conf {{range .Ranges}} false`:                     "a list of Cloudflare's ranges is never empty",
	`site/worker.sh {{range .Argv}} false`:                                "stands inside {{if .Argv}}",
	`ssh/10-zimam.conf {{range .Ports}} false`:                            "ssh.settings needs a port",
}

// TestGoldenCoverage renders every golden case with a marker in each file and
// at the start of each branch (R10-D3). A file no case renders, and an
// {{if}}, {{range}} or {{with}} no case takes both ways, fails: its output
// would reach a server without anyone having read it.
func TestGoldenCoverage(t *testing.T) {
	files, err := fs.Sub(embedded, "files")
	if err != nil {
		t.Fatal(err)
	}
	marked, err := parse(files)
	if err != nil {
		t.Fatal(err)
	}
	seen := markBranches(t, marked)

	for name, files := range goldenCases {
		for _, f := range files {
			var data any
			if f.data != nil {
				data = f.data()
			}
			if _, err := render(marked, f.tmpl, data); err != nil {
				t.Errorf("%s: %v", name, err)
			}
		}
	}
	for _, s := range siteFiles {
		if _, err := render(marked, s.tmpl, s.data); err != nil {
			t.Errorf("%s: %v", s.file, err)
		}
	}

	excused := map[string]bool{}
	for _, what := range slices.Sorted(maps.Keys(seen)) {
		if seen[what] {
			continue
		}
		if key := position.ReplaceAllString(what, ""); oneWay[key] != "" && !excused[key] {
			excused[key] = true
		} else {
			t.Errorf("no golden case renders %s", what)
		}
	}
	for what := range oneWay {
		if !excused[what] {
			t.Errorf("oneWay lists %s, which a golden case renders or no template has", what)
		}
	}
}

// position is where a branch stands in its file, which moves with every edit.
var position = regexp.MustCompile(`:\d+:\d+`)

// markBranches puts a call to a function that notes it at the start of every
// template in set and of both sides of its branches. It returns what there is
// to see, by place, true once a render went through it.
func markBranches(t *testing.T, set *template.Template) map[string]bool {
	seen := map[string]bool{}
	set.Funcs(template.FuncMap{"seen": func(what string) string { seen[what] = true; return "" }})
	mark := func(list *tree.ListNode, what string) *tree.ListNode {
		seen[what] = false
		trees, err := tree.Parse("mark", fmt.Sprintf("{{seen %q}}", what), "", "", map[string]any{"seen": fmt.Sprint})
		if err != nil {
			t.Fatal(err)
		}
		if list == nil {
			list = &tree.ListNode{NodeType: tree.NodeList}
		}
		list.Nodes = slices.Insert(list.Nodes, 0, trees["mark"].Root.Nodes[0])
		return list
	}
	for _, tm := range set.Templates() {
		if tm.Tree == nil {
			continue
		}
		var walk func(list *tree.ListNode)
		branch := func(kind string, b *tree.BranchNode) {
			walk(b.List)
			if b.ElseList != nil {
				walk(b.ElseList)
			}
			place, _ := tm.ErrorContext(b)
			what := fmt.Sprintf("%s {{%s %s}}", place, kind, b.Pipe)
			b.List, b.ElseList = mark(b.List, what+" true"), mark(b.ElseList, what+" false")
		}
		walk = func(list *tree.ListNode) {
			for _, n := range list.Nodes {
				switch n := n.(type) {
				case *tree.IfNode:
					branch("if", &n.BranchNode)
				case *tree.RangeNode:
					branch("range", &n.BranchNode)
				case *tree.WithNode:
					branch("with", &n.BranchNode)
				}
			}
		}
		walk(tm.Tree.Root)
		mark(tm.Tree.Root, tm.Name())
	}
	return seen
}
