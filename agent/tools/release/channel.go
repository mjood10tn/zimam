package main

import (
	"errors"
	"fmt"
	"io"
	"io/fs"
	"os"
	"path/filepath"
	"time"

	"github.com/mjood10tn/zimam/agent/internal/release"
)

// channel writes channel.json (R07-D6): the previous release's channel,
// whose signature is checked with every key in the directory (it may be
// a retired one), plus the release the manifest describes, named as signed
// by the manifest's key. sign then signs it. Without -previous, the
// channel starts with this release.
func channel(args []string, stdout, stderr io.Writer) error {
	f := flags("channel", stderr)
	keysDir := f.String("keys", "", "")
	previous := f.String("previous", "", "")
	manifestPath := f.String("manifest", "", "")
	out := f.String("out", "", "")
	if f.Parse(args) != nil || *keysDir == "" || *manifestPath == "" || *out == "" || f.NArg() != 0 {
		return errUsage
	}
	keys, err := loadKeys(*keysDir, false)
	if err != nil {
		return err
	}
	m, err := readSignedManifest(*manifestPath, keys)
	if err != nil {
		return err
	}
	if m.ManifestVersion != release.ManifestV2 {
		return errors.New("only a v2 manifest, which names its key, goes in the channel")
	}
	var prev *release.Channel
	if *previous != "" {
		if prev, err = readChannel(*previous, keys); err != nil {
			return fmt.Errorf("the previous channel: %w", err)
		}
	}
	next, err := prev.Add(m, m.KeyID, time.Now())
	if err != nil {
		return err
	}
	data, err := release.EncodeChannel(next)
	if err != nil {
		return err
	}
	if err := os.WriteFile(*out, data, 0o644); err != nil {
		return err
	}
	fmt.Fprintf(stdout, "channel: %d releases, latest per minor %v\n", len(next.Releases), next.Latest)
	return nil
}

// readSignedManifest verifies a manifest and its .sig with keys at a time
// just before it expires: the channel and verify read manifests already
// signed, whose expiry is the server's to check.
func readSignedManifest(name string, keys release.KeySet) (*release.Manifest, error) {
	data, err := os.ReadFile(name)
	if err != nil {
		return nil, err
	}
	sig, err := os.ReadFile(name + ".sig")
	if err != nil {
		return nil, err
	}
	return verifyIgnoringExpiry(keys, data, sig)
}

// readChannel verifies a channel.json and its .sig.
func readChannel(name string, keys release.KeySet) (*release.Channel, error) {
	data, err := os.ReadFile(name)
	if err != nil {
		return nil, err
	}
	sig, err := os.ReadFile(name + ".sig")
	if err != nil {
		return nil, err
	}
	return release.VerifyChannel(data, sig, keys)
}

// checkChannel checks a release directory's channel.json, when it has one:
// signed by a key of the set, and listing this very release.
func checkChannel(dir string, keys release.KeySet, m *release.Manifest) error {
	name := filepath.Join(dir, "channel.json")
	if _, err := os.Lstat(name); errors.Is(err, fs.ErrNotExist) {
		return nil
	}
	c, err := readChannel(name, keys)
	if err != nil {
		return err
	}
	return c.Check(m)
}
