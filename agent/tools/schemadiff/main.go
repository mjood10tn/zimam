// Command schemadiff compares contract/schema with a release's and fails on a
// change that breaks protocol 1 (R10-D7), unless contract/schema-exceptions.json
// lists it. Run it from agent/; CI's contract job does, with the previous
// release tag's files. It uses only the standard library and is not linked into
// the agent.
package main

import (
	"bytes"
	"encoding/json"
	"errors"
	"flag"
	"fmt"
	"io"
	"os"
	"path/filepath"
)

func main() {
	os.Exit(run(os.Args[1:], os.Stdout, os.Stderr))
}

func run(args []string, stdout, stderr io.Writer) int {
	fl := flag.NewFlagSet("schemadiff", flag.ContinueOnError)
	fl.SetOutput(stderr)
	old := fl.String("old", "", "directory with the release's JSON Schemas")
	now := fl.String("new", "../contract/schema", "directory with this tree's JSON Schemas")
	list := fl.String("exceptions", "../contract/schema-exceptions.json", "the accepted breaking changes")
	if err := fl.Parse(args); err != nil {
		return 2
	}
	was, err := load(*old)
	is, isErr := load(*now)
	exceptions, listErr := accepted(*list)
	if err := errors.Join(err, isErr, listErr); err != nil {
		fmt.Fprintln(stderr, "schemadiff:", err)
		return 2
	}
	changes := breaking(was, is)
	bad := unlisted(changes, exceptions)
	for _, c := range bad {
		fmt.Fprintln(stdout, c)
	}
	if len(bad) > 0 {
		fmt.Fprintf(stderr, "schemadiff: %d breaking changes to protocol 1. Make each one additive, or, when the owner accepts it, list its line in contract/schema-exceptions.json.\n", len(bad))
		return 1
	}
	fmt.Fprintf(stdout, "schemadiff: %d files compared, no breaking change (%d accepted)\n", len(was), len(changes))
	return 0
}

// load reads a directory of schemas by file name. An empty one is an error: it
// would pass anything.
func load(dir string) (map[string]schema, error) {
	files, err := filepath.Glob(filepath.Join(dir, "*.json"))
	if err != nil {
		return nil, err
	}
	if len(files) == 0 {
		return nil, fmt.Errorf("no schemas in %q", dir)
	}
	out := map[string]schema{}
	for _, file := range files {
		raw, err := os.ReadFile(file)
		if err != nil {
			return nil, err
		}
		var s schema
		if err := json.Unmarshal(raw, &s); err != nil {
			return nil, fmt.Errorf("%s: %w", file, err)
		}
		out[filepath.Base(file)] = s
	}
	return out, nil
}

// accepted reads the list of exceptions. Each says why it was accepted.
func accepted(file string) ([]exception, error) {
	raw, err := os.ReadFile(file)
	if err != nil {
		return nil, err
	}
	var out []exception
	dec := json.NewDecoder(bytes.NewReader(raw))
	dec.DisallowUnknownFields()
	if err := dec.Decode(&out); err != nil {
		return nil, fmt.Errorf("%s: %w", file, err)
	}
	for _, e := range out {
		if e.Change == "" || e.Why == "" {
			return nil, fmt.Errorf("%s: an exception needs its change and why it was accepted", file)
		}
	}
	return out, nil
}
