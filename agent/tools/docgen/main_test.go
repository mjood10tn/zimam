package main

import (
	"strings"
	"testing"
	"testing/fstest"

	"github.com/mjood10tn/zimam/agent/contract"
)

var fixtureSchemas = fstest.MapFS{
	"a.read.params.json": {Data: []byte(`{"type":"object","properties":{},"additionalProperties":false}`)},
	"b.job.params.json": {Data: []byte(`{"type":"object","additionalProperties":false,
		"properties":{
			"name":{"type":"string","pattern":"^[a-z]+$","maxLength":23},
			"count":{"anyOf":[{"type":"integer","minimum":1,"maximum":20},{"type":"null"}]},
			"mode":{"type":"string","enum":["x","y"]},
			"tags":{"type":"array","items":{"type":"string","pattern":"^a|b$"}},
			"max_time":{"anyOf":[{"anyOf":[{"const":0},{"type":"integer","minimum":60,"maximum":86400}]},{"type":"null"}]},
			"branch":{"type":"string","pattern":"^a$","not":{"pattern":"\\.\\."}}},
		"required":["name"]}`)},
	"c.direct.params.json": {Data: []byte(`{"type":"object","properties":{},"additionalProperties":false}`)},
}

var fixtureCommands = []contract.Descriptor{
	{Name: "a.read", Kind: contract.KindRead},
	{Name: "b.job", Kind: contract.KindJob, Audited: true},
	{Name: "c.direct", Kind: contract.KindDirect, Audited: true},
	{Name: "e2e.sleep", Kind: contract.KindJob, E2EOnly: true},
}

func TestDocgenRendersEveryCommand(t *testing.T) {
	out, err := render(fixtureCommands, fixtureSchemas)
	if err != nil {
		t.Fatal(err)
	}
	got := string(out)
	for _, want := range []string{
		"### `a.read`", "### `b.job`", "### `c.direct`",
		"Kind: read. Audited: no.", "Kind: job. Audited: yes.", "Kind: direct. Audited: yes.",
		"- `name` (string, required): pattern `^[a-z]+$`, max length 23",
		"- `count` (integer or null): minimum 1, maximum 20",
		"- `mode` (string): one of `x`, `y`",
		"- `tags` (array of string): each item pattern `^a|b$`",
		"- `max_time` (integer or null): `0`, or integer minimum 60, maximum 86400",
		"- `branch` (string): pattern `^a$`, not matching `\\.\\.`",
		"schema rules",
	} {
		if !strings.Contains(got, want) {
			t.Errorf("output lacks %q:\n%s", want, got)
		}
	}
	if n := strings.Count(got, "\n### "); n != 3 {
		t.Errorf("got %d command headings, want 3", n)
	}
}

func TestDocgenSkipsE2EOnly(t *testing.T) {
	// e2e.sleep has no schema file; a missing file would be an error if it were rendered.
	out, err := render(fixtureCommands, fixtureSchemas)
	if err != nil {
		t.Fatal(err)
	}
	if strings.Contains(string(out), "e2e.sleep") {
		t.Error("an e2e-only command is in the output")
	}
}

func TestDocgenFailsOnMissingSchema(t *testing.T) {
	_, err := render([]contract.Descriptor{{Name: "x.y", Kind: contract.KindRead}}, fstest.MapFS{})
	if err == nil {
		t.Error("want an error for a command with no schema file")
	}
}
