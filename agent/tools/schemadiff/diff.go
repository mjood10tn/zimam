package main

import (
	"encoding/json"
	"fmt"
	"maps"
	"reflect"
	"slices"
	"strings"
)

type schema = map[string]any

// exception is a breaking change the owner accepted, in
// contract/schema-exceptions.json. Change is the line schemadiff prints.
type exception struct {
	Change string `json:"change"`
	Why    string `json:"why"`
}

// unlisted returns the changes that no exception lists.
func unlisted(changes []string, listed []exception) []string {
	return slices.DeleteFunc(slices.Clone(changes), func(c string) bool {
		return slices.ContainsFunc(listed, func(e exception) bool { return e.Change == c })
	})
}

// breaking compares two versions of contract/schema, by file name, and
// returns what the newer one does that an older panel or agent can't expect
// (R10-D7): a command or a field gone, a required param, a value no longer
// taken. New commands, optional params and result fields are fine, and so is
// anything wider. A changed pattern, or another keyword without a rule here,
// counts as narrower: whether it is can't be told in general.
func breaking(was, is map[string]schema) []string {
	var out []string
	for _, file := range slices.Sorted(maps.Keys(was)) {
		add := func(path, what string) {
			if path != "" {
				what = path + ": " + what
			}
			out = append(out, file+": "+what)
		}
		if is[file] == nil {
			add("", "is gone")
			continue
		}
		compare("", was[file], is[file], strings.HasSuffix(file, ".result.json"), add)
	}
	return out
}

// compare reports the breaking changes from was to is, both the schema at
// path. A reply is what the agent sends: there, a field that was always
// present must stay so, and a value can't become something else.
func compare(path string, was, is schema, reply bool, add func(path, what string)) {
	wasOne, wasUnion := alternatives(was)
	isOne, isUnion := alternatives(is)
	if wasUnion == isUnion {
		keywords(path, was, is, reply, add)
	}
	switch {
	case !wasUnion && !isUnion:
	case len(wasOne) == len(isOne):
		for i := range wasOne {
			compare(path, wasOne[i], isOne[i], reply, add)
		}
	default:
		for _, a := range wasOne {
			if !slices.ContainsFunc(isOne, func(b schema) bool { return fits(a, b, reply) }) {
				add(path, "no longer takes "+text(a))
			}
		}
		if reply && len(isOne) > len(wasOne) {
			add(path, "may be something else now")
		}
	}
}

// keywords is compare for everything but a union's alternatives.
func keywords(path string, was, is schema, reply bool, add func(path, what string)) {
	all := maps.Clone(was)
	maps.Copy(all, is)
	for _, key := range slices.Sorted(maps.Keys(all)) {
		a, had := was[key]
		b, has := is[key]
		changed := func() {
			switch {
			case !had:
				add(path, key+" added")
			case has && !reflect.DeepEqual(a, b):
				add(path, fmt.Sprintf("%s changed from %s to %s", key, text(a), text(b)))
			}
		}
		switch key {
		case "$schema", "title", "description", "x-zimam-secret", "anyOf", "oneOf":
		case "$defs":
			old, now := object(a), object(b)
			for _, name := range slices.Sorted(maps.Keys(old)) {
				if now[name] == nil {
					add(name, "is gone")
					continue
				}
				// The envelope's request is the one line the panel sends.
				compare(name, object(old[name]), object(now[name]), name != "request", add)
			}
		case "properties":
			old, now := object(a), object(b)
			for _, name := range slices.Sorted(maps.Keys(old)) {
				if now[name] == nil {
					add(path+"."+name, "is gone")
					continue
				}
				compare(path+"."+name, object(old[name]), object(now[name]), reply, add)
			}
		case "required":
			old, now := list(a), list(b)
			for _, name := range now {
				if !reply && !slices.Contains(old, name) {
					add(path+"."+name.(string), "is required now")
				}
			}
			for _, name := range old {
				if reply && !slices.Contains(now, name) && object(is["properties"])[name.(string)] != nil {
					add(path+"."+name.(string), "may be left out now")
				}
			}
		case "items":
			if had && has {
				compare(path+"[]", object(a), object(b), reply, add)
			} else {
				changed()
			}
		case "additionalProperties":
			old, wasSchema := a.(schema)
			now, isSchema := b.(schema)
			switch {
			case a == false || b == true:
			case wasSchema && isSchema:
				compare(path+".*", old, now, reply, add)
			default:
				changed()
			}
		case "enum":
			for _, v := range list(a) {
				if has && !slices.Contains(list(b), v) {
					add(path, "no longer takes "+text(v))
				}
			}
			if !had {
				changed()
			}
		case "minimum", "minLength", "minItems":
			if !had || has && b.(float64) > a.(float64) {
				changed()
			}
		case "maximum", "maxLength", "maxItems":
			if !had || has && b.(float64) < a.(float64) {
				changed()
			}
		default:
			changed()
		}
	}
}

// fits reports whether a value of was is still one of is.
func fits(was, is schema, reply bool) bool {
	ok := true
	compare("", was, is, reply, func(string, string) { ok = false })
	return ok
}

// alternatives returns the schemas s is any or one of, and whether it is such
// a union; another schema is its own only alternative.
func alternatives(s schema) ([]schema, bool) {
	for _, key := range []string{"anyOf", "oneOf"} {
		if v, ok := s[key]; ok {
			var out []schema
			for _, one := range list(v) {
				out = append(out, object(one))
			}
			return out, true
		}
	}
	return []schema{s}, false
}

func object(v any) schema { o, _ := v.(schema); return o }

func list(v any) []any { l, _ := v.([]any); return l }

func text(v any) string {
	b, err := json.Marshal(v)
	if err != nil {
		return fmt.Sprint(v)
	}
	return string(b)
}
