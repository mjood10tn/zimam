package main

import (
	"encoding/json"
	"strings"
	"testing"
)

// schemas builds a version of contract/schema from the files' JSON.
func schemas(t *testing.T, files map[string]string) map[string]schema {
	t.Helper()
	out := map[string]schema{}
	for name, raw := range files {
		var s schema
		if err := json.Unmarshal([]byte(raw), &s); err != nil {
			t.Fatalf("%s: %v", name, err)
		}
		out[name] = s
	}
	return out
}

// fields is an object schema with the properties and the required fields.
func fields(properties, required string) string {
	return `{"type":"object","additionalProperties":false,"properties":{` + properties + `},"required":[` + required + `]}`
}

// check compares two versions of one file, and wants exactly the breaking
// changes that hold these texts, in order.
func check(t *testing.T, file, was, is string, want ...string) {
	t.Helper()
	got := breaking(schemas(t, map[string]string{file: was}), schemas(t, map[string]string{file: is}))
	if len(got) != len(want) {
		t.Fatalf("got %q, want %d changes: %q", got, len(want), want)
	}
	for i := range want {
		if !strings.HasPrefix(got[i], file+": ") || !strings.Contains(got[i], want[i]) {
			t.Errorf("got %q, want %q in it", got[i], want[i])
		}
	}
}

const (
	params = "site.php.params.json"
	result = "site.php.result.json"
	name   = `"name":{"type":"string","pattern":"^[a-z]+$"}`
	kind   = `"kind":{"enum":["a","b"],"type":"string"}`
)

func TestRemovedCommandIsBreaking(t *testing.T) {
	got := breaking(schemas(t, map[string]string{params: fields(name, ""), result: fields(name, "")}), nil)
	if len(got) != 2 || got[0] != params+": is gone" {
		t.Errorf("got %q", got)
	}
}

func TestNewCommandIsFine(t *testing.T) {
	if got := breaking(nil, schemas(t, map[string]string{params: fields(name, `"name"`)})); len(got) != 0 {
		t.Errorf("got %q", got)
	}
}

func TestRemovedFieldIsBreaking(t *testing.T) {
	for _, file := range []string{params, result} {
		check(t, file, fields(name+","+kind, ""), fields(kind, ""), ".name: is gone")
		// A renamed field, in a list of objects.
		check(t, file, fields(`"l":{"type":"array","items":`+fields(name, "")+`}`, ""),
			fields(`"l":{"type":"array","items":`+fields(`"title":{"type":"string"}`, "")+`}`, ""), ".l[].name: is gone")
	}
	check(t, result, fields(name, `"name"`), fields(name, ""), ".name: may be left out now")
	check(t, params, fields(name, `"name"`), fields(name, ""))
}

func TestNarrowedPatternIsBreaking(t *testing.T) {
	check(t, params, fields(name, ""), fields(`"name":{"type":"string","pattern":"^[a-z]{3}$"}`, ""), `.name: pattern changed from "^[a-z]+$" to "^[a-z]{3}$"`)
	check(t, params, fields(`"name":{"type":"string"}`, ""), fields(name, ""), `.name: pattern added`)
	check(t, params, fields(name, ""), fields(`"name":{"type":"string"}`, ""))
}

func TestNarrowedValuesAreBreaking(t *testing.T) {
	check(t, params, fields(kind, ""), fields(`"kind":{"enum":["b","c"],"type":"string"}`, ""), `.kind: no longer takes "a"`)
	check(t, params, fields(kind, ""), fields(`"kind":{"enum":["a","b","c"],"type":"string"}`, ""))
	check(t, params, fields(`"kind":{"type":"string"}`, ""), fields(kind, ""), ".kind: enum added")
	check(t, params, fields(kind, ""), fields(`"kind":{"type":"integer"}`, ""), `.kind: type changed from "string" to "integer"`)
	const n = `"n":{"type":"integer","minimum":1,"maximum":20}`
	check(t, params, fields(n, ""), fields(`"n":{"type":"integer","minimum":2,"maximum":10}`, ""), ".n: maximum changed from 20 to 10", ".n: minimum changed from 1 to 2")
	check(t, params, fields(n, ""), fields(`"n":{"type":"integer","minimum":0,"maximum":30}`, ""))
	check(t, params, fields(`"n":{"type":"integer"}`, ""), fields(n, ""), ".n: maximum added", ".n: minimum added")
	check(t, params, `{"type":"object"}`, fields("", ""), "additionalProperties added")
	// A keyword the tool has no rule for: any change of it.
	check(t, params, fields(`"n":{"type":"integer","multipleOf":2}`, ""), fields(`"n":{"type":"integer","multipleOf":4}`, ""), ".n: multipleOf changed from 2 to 4")
}

func TestNewRequiredParamIsBreaking(t *testing.T) {
	check(t, params, fields(name, `"name"`), fields(name+","+kind, `"kind","name"`), ".kind: is required now")
	check(t, params, fields(name, ""), fields(name, `"name"`), ".name: is required now")
	check(t, result, fields(name, `"name"`), fields(name+","+kind, `"kind","name"`))
}

func TestNewOptionalFieldIsFine(t *testing.T) {
	for _, file := range []string{params, result} {
		check(t, file, fields(name, `"name"`), fields(name+","+kind, `"name"`))
	}
}

func TestAlternatives(t *testing.T) {
	const orNull = `"name":{"anyOf":[{"type":"string","pattern":"^[a-z]+$"},{"type":"null"}]}`
	check(t, params, fields(name, ""), fields(orNull, ""))
	check(t, result, fields(name, ""), fields(orNull, ""), ".name: may be something else now")
	for _, file := range []string{params, result} {
		check(t, file, fields(orNull, ""), fields(orNull, ""))
		check(t, file, fields(orNull, ""), fields(name, ""), ".name: no longer takes {\"type\":\"null\"}")
	}
}

// The envelope's request goes to the agent, as params do; the lines come
// from it, as results do.
func TestEnvelope(t *testing.T) {
	envelope := func(request, line string) string {
		return `{"$defs":{"request":` + request + `,"log":` + line + `},"oneOf":[{"$ref":"#/$defs/log"}]}`
	}
	was := envelope(fields(name, ""), fields(name, `"name"`))
	check(t, "envelope.json", was, was)
	check(t, "envelope.json", was, envelope(fields(name, `"name"`), fields(name, "")),
		"log.name: may be left out now", "request.name: is required now")
	check(t, "envelope.json", was, `{"$defs":{"request":`+fields(name, "")+`},"oneOf":[]}`, "log: is gone", "no longer takes")
}

func TestListedExceptionAllowed(t *testing.T) {
	changes := []string{params + ": .name: is gone", params + ": .kind: is required now"}
	listed := []exception{{Change: params + ": .name: is gone", Why: "nothing ever sent it"}}
	if got := unlisted(changes, listed); len(got) != 1 || got[0] != changes[1] {
		t.Errorf("got %q", got)
	}
}
