package contract

import (
	"bytes"
	"encoding/json"
	"maps"
	"os"
	"reflect"
	"slices"
	"testing"
)

// holds reports whether a value of type t can hold one of type want.
func holds(t, want reflect.Type) bool {
	switch {
	case t == want:
		return true
	case t.Kind() == reflect.Pointer || t.Kind() == reflect.Slice || t.Kind() == reflect.Array || t.Kind() == reflect.Map:
		return holds(t.Elem(), want)
	case t.Kind() == reflect.Struct:
		for i := range t.NumField() {
			if holds(t.Field(i).Type, want) {
				return true
			}
		}
	}
	return false
}

// TestProbeInventory holds e2e/probes/inventory.json to the registry
// (R10-D5). Every command is there with its kind and Audited flag, which
// e2e/scenarios/audit.py goes by (R10-D6), and with a probe of its
// validation. A command that takes a site's name also has a probe of links
// planted in the site's home, or says why none can matter. run-all.sh checks
// that the probes named there ran and sent the command.
func TestProbeInventory(t *testing.T) {
	const dir = "../../e2e/probes/"
	raw, err := os.ReadFile(dir + "inventory.json")
	if err != nil {
		t.Fatal(err)
	}
	var inventory map[string]struct {
		Kind       Kind     `json:"kind"`
		Audited    bool     `json:"audited"`
		Validation []string `json:"validation"`
		Paths      []string `json:"paths"`
		NoPaths    string   `json:"no_paths"`
	}
	dec := json.NewDecoder(bytes.NewReader(raw))
	dec.DisallowUnknownFields()
	if err := dec.Decode(&inventory); err != nil {
		t.Fatal(err)
	}
	for _, d := range All() {
		if d.E2EOnly {
			continue
		}
		e, ok := inventory[d.Name]
		delete(inventory, d.Name)
		if !ok {
			t.Errorf("%s isn't in the inventory", d.Name)
			continue
		}
		if e.Kind != d.Kind || e.Audited != d.Audited {
			t.Errorf("%s is %s, audited %t in the inventory; the registry says %s, %t", d.Name, e.Kind, e.Audited, d.Kind, d.Audited)
		}
		if len(e.Validation) == 0 {
			t.Errorf("%s has no validation probe", d.Name)
		}
		if len(e.Paths) > 0 && e.NoPaths != "" {
			t.Errorf("%s has both paths and no_paths", d.Name)
		}
		if holds(reflect.TypeOf(d.Params()), reflect.TypeFor[SiteName]()) && len(e.Paths) == 0 && e.NoPaths == "" {
			t.Errorf("%s takes a site's name: name the probe of links in its home in paths, or say in no_paths why there is none", d.Name)
		}
		for _, probe := range slices.Concat(e.Validation, e.Paths) {
			if _, err := os.Stat(dir + probe); err != nil {
				t.Errorf("%s: %v", d.Name, err)
			}
		}
	}
	for _, name := range slices.Sorted(maps.Keys(inventory)) {
		t.Errorf("%s is in the inventory, but isn't a command", name)
	}
}
