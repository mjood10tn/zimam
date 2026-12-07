package main

import (
	"bufio"
	"bytes"
	"fmt"
	"io"
	"os"
	"path/filepath"
	"strings"

	"github.com/mjood10tn/zimam/agent/internal/release"
)

// loadKeys reads a key directory laid out as release/keys (R07-D2): one PEM
// public key per <id>.pub, and an active file listing, one id per line,
// the keys agents carry. With active it returns that set, which must also
// be one an agent can carry; otherwise every key in the directory, for
// checking signatures of earlier releases.
func loadKeys(dir string, active bool) (release.KeySet, error) {
	if !active {
		names, err := filepath.Glob(filepath.Join(dir, "*.pub"))
		if err != nil {
			return nil, err
		}
		keys := release.KeySet{}
		for _, name := range names {
			id := strings.TrimSuffix(filepath.Base(name), ".pub")
			if !release.ValidKeyID(id) {
				return nil, fmt.Errorf("%s: %q isn't a key id", name, id)
			}
			if keys[id], err = readPublicKey(name); err != nil {
				return nil, err
			}
		}
		if len(keys) == 0 {
			return nil, fmt.Errorf("%s holds no <id>.pub keys", dir)
		}
		return keys, nil
	}
	data, err := os.ReadFile(filepath.Join(dir, "active"))
	if err != nil {
		return nil, err
	}
	keys := release.KeySet{}
	lines := bufio.NewScanner(bytes.NewReader(data))
	for lines.Scan() {
		id := strings.TrimSpace(lines.Text())
		if id == "" || strings.HasPrefix(id, "#") {
			continue
		}
		if !release.ValidKeyID(id) {
			return nil, fmt.Errorf("%s/active: %q isn't a key id", dir, id)
		}
		if keys[id] != nil {
			return nil, fmt.Errorf("%s/active lists %s twice", dir, id)
		}
		if keys[id], err = readPublicKey(filepath.Join(dir, id+".pub")); err != nil {
			return nil, err
		}
	}
	// ParseKeySet is what the agent runs on the stamp: no keys, the same
	// key twice and more than two keys fail here, not on a server.
	if _, err := release.ParseKeySet(keys.String()); err != nil {
		return nil, fmt.Errorf("%s/active: %w", dir, err)
	}
	return keys, nil
}

// keyset prints the stamp build-release.sh gives the agent with -X
// release.ReleaseKeys: the active keys of a key directory.
func keyset(args []string, stdout, stderr io.Writer) error {
	f := flags("keyset", stderr)
	dir := f.String("keys", "", "")
	if f.Parse(args) != nil || *dir == "" || f.NArg() != 0 {
		return errUsage
	}
	keys, err := loadKeys(*dir, true)
	if err != nil {
		return err
	}
	_, err = fmt.Fprintln(stdout, keys.String())
	return err
}
