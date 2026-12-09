// Command docgen writes docs/reference/commands.md from the registry and the
// JSON Schemas in contract/schema. Run it from agent/ (CI's contract job does,
// then fails on a diff). It uses only the standard library and is not linked
// into the agent.
package main

import (
	"bytes"
	"encoding/json"
	"flag"
	"fmt"
	"io"
	"io/fs"
	"maps"
	"os"
	"slices"
	"strings"

	"github.com/mjood10tn/zimam/agent/contract"
)

func main() {
	os.Exit(run(os.Args[1:], os.Stderr))
}

func run(args []string, stderr io.Writer) int {
	fl := flag.NewFlagSet("docgen", flag.ContinueOnError)
	fl.SetOutput(stderr)
	schemas := fl.String("schemas", "../contract/schema", "directory with the generated JSON Schemas")
	out := fl.String("out", "../docs/reference/commands.md", "file to write")
	if err := fl.Parse(args); err != nil {
		return 2
	}
	page, err := render(contract.All(), os.DirFS(*schemas))
	if err == nil {
		err = os.WriteFile(*out, page, 0o644)
	}
	if err != nil {
		fmt.Fprintln(stderr, "docgen:", err)
		return 1
	}
	return 0
}

const header = `# Agent commands

The panel talks to the agent only through the commands on this page. This page is generated from the agent's command registry and the JSON Schemas in ` + "`contract/schema/`" + `. Do not edit it by hand; CI fails when it drifts.

Every command's parameters are strict: an unknown field, a duplicate key or a value outside its limits is refused. Kinds: a ` + "`read`" + ` command answers directly, a ` + "`job`" + ` command runs in its own systemd unit, and a ` + "`direct`" + ` command changes state but still answers directly. Commands marked audited write an entry to the audit log.

This page lists the schema rules. The agent also applies checks a schema cannot express, so a value that fits the rules here can still be refused.

"Or null" means the agent accepts null. "Secret" means the agent removes the value from the audit log.

## Command list

`

const footer = "\nLast checked against v0.7.1.\n"

// render returns the page for descs (skipping E2EOnly ones), reading each
// command's params schema from schemas.
func render(descs []contract.Descriptor, schemas fs.FS) ([]byte, error) {
	var b bytes.Buffer
	b.WriteString(header)
	for _, d := range descs {
		if d.E2EOnly {
			continue
		}
		raw, err := fs.ReadFile(schemas, d.Name+".params.json")
		if err != nil {
			return nil, fmt.Errorf("%s: %w", d.Name, err)
		}
		dec := json.NewDecoder(bytes.NewReader(raw))
		dec.UseNumber()
		var s map[string]any
		if err := dec.Decode(&s); err != nil {
			return nil, fmt.Errorf("%s: %w", d.Name, err)
		}
		audited := "no"
		if d.Audited {
			audited = "yes"
		}
		fmt.Fprintf(&b, "### `%s`\n\nKind: %s. Audited: %s.\n\n", d.Name, d.Kind, audited)
		lines := properties(s, "")
		if len(lines) == 0 {
			b.WriteString("Params: none.\n\n")
			continue
		}
		b.WriteString("Params:\n\n")
		for _, l := range lines {
			b.WriteString(l + "\n")
		}
		b.WriteString("\n")
	}
	b.WriteString(strings.TrimPrefix(footer, "\n"))
	return b.Bytes(), nil
}

// properties lists the properties of an object schema, nested ones with a
// dotted name. A nullable wrapper (anyOf with null) is looked through.
func properties(s map[string]any, prefix string) []string {
	props, _ := s["properties"].(map[string]any)
	req, _ := s["required"].([]any)
	var out []string
	for _, name := range slices.Sorted(maps.Keys(props)) {
		p := props[name].(map[string]any)
		branches, nullable := flatten(p)
		var altTypes string
		var alt []string
		if len(branches) == 1 {
			p = branches[0]
		} else if len(branches) > 1 {
			p = map[string]any{}
			altTypes, alt = alternatives(branches)
		}
		typ, _ := p["type"].(string)
		items, _ := p["items"].(map[string]any)
		desc := typ + altTypes
		if typ == "array" && items != nil {
			it, _ := items["type"].(string)
			desc = "array of " + it
		}
		if nullable {
			desc += " or null"
		}
		if slices.Contains(req, any(name)) {
			desc += ", required"
		}
		if secret, _ := props[name].(map[string]any)["x-zimam-secret"].(bool); secret {
			desc += ", secret"
		}
		cons := append(constraints(p, ""), alt...)
		if items != nil {
			cons = append(cons, constraints(items, "each item ")...)
		}
		line := fmt.Sprintf("- `%s%s` (%s)", prefix, name, desc)
		if len(cons) > 0 {
			line += ": " + strings.Join(cons, ", ")
		}
		out = append(out, line)
		if typ == "object" {
			out = append(out, properties(p, prefix+name+".")...)
		}
		if items != nil && items["type"] == "object" {
			out = append(out, properties(items, prefix+name+"[].")...)
		}
	}
	return out
}

func constraints(p map[string]any, lead string) []string {
	var c []string
	add := func(key, label string) {
		if v, ok := p[key]; ok {
			c = append(c, fmt.Sprintf("%s%s %v", lead, label, v))
		}
	}
	if v, ok := p["pattern"]; ok {
		c = append(c, fmt.Sprintf("%spattern `%v`", lead, v))
	}
	if v, ok := p["format"]; ok {
		c = append(c, fmt.Sprintf("%sformat %v", lead, v))
	}
	if e, ok := p["enum"].([]any); ok {
		c = append(c, lead+"one of "+codeList(e))
	}
	if n, ok := p["not"].(map[string]any); ok {
		if e, ok := n["enum"].([]any); ok {
			c = append(c, lead+"not "+codeList(e))
		}
		if v, ok := n["pattern"]; ok {
			c = append(c, fmt.Sprintf("%snot matching `%v`", lead, v))
		}
	}
	add("minLength", "min length")
	add("maxLength", "max length")
	add("minimum", "minimum")
	add("maximum", "maximum")
	add("minItems", "min items")
	add("maxItems", "max items")
	return c
}

func codeList(e []any) string {
	parts := make([]string, len(e))
	for i, v := range e {
		parts[i] = fmt.Sprintf("`%v`", v)
	}
	return strings.Join(parts, ", ")
}

// flatten returns the non-null branches of an anyOf, looking through nested
// anyOf, and whether null is one of them. A schema without anyOf is its own
// only branch.
func flatten(p map[string]any) (branches []map[string]any, nullable bool) {
	list, ok := p["anyOf"].([]any)
	if !ok {
		return []map[string]any{p}, false
	}
	for _, br := range list {
		m := br.(map[string]any)
		if m["type"] == "null" {
			nullable = true
			continue
		}
		inner, n := flatten(m)
		branches = append(branches, inner...)
		nullable = nullable || n
	}
	return branches, nullable
}

// alternatives describes a choice between several branches: the type names
// joined with "or", and one text that lists each branch, a const as its
// value.
func alternatives(branches []map[string]any) (types string, text []string) {
	var names, parts []string
	for _, b := range branches {
		name, _ := b["type"].(string)
		if c, ok := b["const"]; ok {
			if name == "" {
				name = "integer"
			}
			parts = append(parts, fmt.Sprintf("`%v`", c))
		} else {
			parts = append(parts, strings.TrimSpace(name+" "+strings.Join(constraints(b, ""), ", ")))
		}
		if !slices.Contains(names, name) {
			names = append(names, name)
		}
	}
	return strings.Join(names, " or "), []string{strings.Join(parts, ", or ")}
}
