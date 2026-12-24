package main

import (
	"errors"
	"fmt"
	"io"
	"io/fs"
	"maps"
	"os"
	"path/filepath"
	"slices"
	"time"

	"github.com/mjood10tn/zimam/agent/internal/release"
)

// channel writes channel.json (R07-D6): the previous release's channel
// plus the release the manifest describes, named as signed by the
// manifest's key. sign then signs it. Without -previous, the channel starts
// with this release.
//
// The previous channel is checked with the active keys, because whatever it
// lists ends up signed by this release's key. For the first release after a
// rotation, -retired-key names the one retired key that signed it instead.
// -previous-lists is the latest published release, which the previous
// channel must list, or it isn't the one that release published.
func channel(args []string, stdout, stderr io.Writer) error {
	f := flags("channel", stderr)
	keysDir := f.String("keys", "", "")
	previous := f.String("previous", "", "")
	lists := f.String("previous-lists", "", "")
	retired := f.String("retired-key", "", "")
	manifestPath := f.String("manifest", "", "")
	out := f.String("out", "", "")
	if f.Parse(args) != nil || *keysDir == "" || *manifestPath == "" || *out == "" || f.NArg() != 0 {
		return errUsage
	}
	if *previous == "" && (*lists != "" || *retired != "") {
		return errors.New("-previous-lists and -retired-key are about the previous channel: give it with -previous")
	}
	keys, err := loadKeys(*keysDir, true)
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
		if prev, err = readPrevious(*previous, *keysDir, *retired, keys); err != nil {
			return fmt.Errorf("the previous channel: %w", err)
		}
		if *lists != "" && !prev.Lists(*lists) {
			return fmt.Errorf("the previous channel doesn't list %s, the latest release", *lists)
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

// readPrevious reads the previous channel: signed by an active key, or by
// the retired key named, and then by no other.
func readPrevious(name, keysDir, retired string, active release.KeySet) (*release.Channel, error) {
	if retired == "" {
		c, err := readChannel(name, active)
		if errors.Is(err, release.ErrBadChannelSignature) {
			return nil, fmt.Errorf("%w for the active keys in %s. Only for the first release after a key rotation, name the retired key that signed it with -retired-key (build-release.sh: PREVIOUS_CHANNEL_KEY_ID)", err, keysDir)
		}
		return c, err
	}
	if !release.ValidKeyID(retired) {
		return nil, fmt.Errorf("-retired-key: %q isn't a key id", retired)
	}
	if active[retired] != nil {
		return nil, fmt.Errorf("-retired-key: %s is active, not retired: leave it out", retired)
	}
	key, err := readPublicKey(filepath.Join(keysDir, retired+".pub"))
	if err != nil {
		return nil, err
	}
	c, err := readChannel(name, release.KeySet{retired: key})
	if errors.Is(err, release.ErrBadChannelSignature) {
		return nil, fmt.Errorf("%w for the retired key %s. Once a release has been signed by an active key, name no retired key", err, retired)
	}
	return c, err
}

// latest prints the tags of a channel's latest releases, one per minor, for
// resign.yml. It prints nothing unless an active key signed the channel and
// it lists -lists, the latest published release: an older channel is validly
// signed too.
func latest(args []string, stdout, stderr io.Writer) error {
	f := flags("latest", stderr)
	keysDir := f.String("keys", "", "")
	lists := f.String("lists", "", "")
	if f.Parse(args) != nil || *keysDir == "" || *lists == "" || f.NArg() != 1 {
		return errUsage
	}
	keys, err := loadKeys(*keysDir, true)
	if err != nil {
		return err
	}
	c, err := readChannel(f.Arg(0), keys)
	if err != nil {
		return err
	}
	if !c.Lists(*lists) {
		return fmt.Errorf("the channel doesn't list %s, the latest release", *lists)
	}
	for _, v := range slices.Sorted(maps.Values(c.Latest)) {
		fmt.Fprintln(stdout, "v"+v)
	}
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
