package main

import (
	"os"
	"path/filepath"
	"strings"
	"testing"
)

// signedChannel builds a release signed by private, and the channel that
// starts with it.
func signedChannel(t *testing.T, keys, private, keyID, version string) string {
	t.Helper()
	dir := distV2(t, private, keyID, version)
	out := filepath.Join(dir, "channel.json")
	mustRun(t, "channel", "-keys", keys, "-manifest", filepath.Join(dir, "manifest.json"), "-out", out)
	mustRun(t, "sign", "-key", private, out)
	return out
}

// After a rotation, a previous channel signed by the retired key is taken
// only when the person who builds names that key.
func TestChannelPreviousNeedsAnActiveOrNamedKey(t *testing.T) {
	oldPrivate, oldPublic := keyPair(t)
	newPrivate, newPublic := keyPair(t)
	pubs := map[string]string{"old": oldPublic, "new": newPublic}
	before, after := keysDirOf(t, pubs, "old"), keysDirOf(t, pubs, "new")
	byOld := signedChannel(t, before, oldPrivate, "old", "0.7.0")
	byNew := signedChannel(t, after, newPrivate, "new", "0.7.0")
	manifestPath := filepath.Join(distV2(t, newPrivate, "new", "0.7.1"), "manifest.json")
	build := func(previous string, extra ...string) (string, int) {
		args := []string{"channel", "-keys", after, "-manifest", manifestPath, "-out", filepath.Join(t.TempDir(), "channel.json")}
		if previous != "" {
			args = append(args, "-previous", previous)
		}
		_, stderr, code := runTool(t, append(args, extra...)...)
		return stderr, code
	}

	if stderr, code := build(byOld); code == 0 || !strings.Contains(stderr, "-retired-key") {
		t.Errorf("retired key, not named: exit %d: %s", code, stderr)
	}
	if stderr, code := build(byOld, "-retired-key", "old"); code != 0 {
		t.Errorf("retired key, named: exit %d: %s", code, stderr)
	}
	for name, c := range map[string]struct {
		previous, retired, want string
	}{
		"an active key named":           {byNew, "new", "is active"},
		"named after the first release": {byNew, "old", "signature"},
		"an unknown key named":          {byOld, "nope", "nope"},
		"a path named":                  {byOld, "../old", "key id"},
		"no previous channel":           {"", "old", "-previous"},
	} {
		if stderr, code := build(c.previous, "-retired-key", c.retired); code == 0 || !strings.Contains(stderr, c.want) {
			t.Errorf("%s: exit %d: %s", name, code, stderr)
		}
	}
}

// A previous channel that lacks the latest published release is not the
// one that release published.
func TestChannelPreviousMustListTheLatestRelease(t *testing.T) {
	private, public := keyPair(t)
	keys := keysDir(t, public)
	previous := signedChannel(t, keys, private, "test", "0.7.0")
	next := distV2(t, private, "test", "0.7.2")
	args := []string{"channel", "-keys", keys, "-manifest", filepath.Join(next, "manifest.json"), "-out", filepath.Join(next, "channel.json")}

	mustRun(t, append(args, "-previous", previous, "-previous-lists", "0.7.0")...)
	if _, stderr, code := runTool(t, append(args, "-previous", previous, "-previous-lists", "0.7.1")...); code == 0 || !strings.Contains(stderr, "0.7.1") {
		t.Errorf("latest release missing: exit %d: %s", code, stderr)
	}
	if _, _, code := runTool(t, append(args, "-previous-lists", "0.7.0")...); code == 0 {
		t.Error("-previous-lists without -previous: exit 0")
	}
}

// latest is how resign.yml reads a channel: verified with the active keys,
// and listing the latest published release.
func TestLatestReadsOnlyAVerifiedChannel(t *testing.T) {
	private, public := keyPair(t)
	_, otherPublic := keyPair(t)
	keys := keysDir(t, public)
	first := signedChannel(t, keys, private, "test", "0.7.0")
	second := distV2(t, private, "test", "0.8.0")
	channelPath := filepath.Join(second, "channel.json")
	mustRun(t, "channel", "-keys", keys, "-previous", first, "-manifest", filepath.Join(second, "manifest.json"), "-out", channelPath)
	mustRun(t, "sign", "-key", private, channelPath)

	if got := mustRun(t, "latest", "-keys", keys, "-lists", "0.8.0", channelPath); got != "v0.7.0\nv0.8.0\n" {
		t.Errorf("latest = %q", got)
	}
	refused := func(name, keys, version, want string) {
		t.Helper()
		stdout, stderr, code := runTool(t, "latest", "-keys", keys, "-lists", version, channelPath)
		if code == 0 || stdout != "" || !strings.Contains(stderr, want) {
			t.Errorf("%s: exit %d, stdout %q: %s", name, code, stdout, stderr)
		}
	}
	refused("latest release missing", keys, "0.9.0", "0.9.0")
	retired := keysDirOf(t, map[string]string{"test": public, "new": otherPublic}, "new")
	refused("signed by a retired key", retired, "0.8.0", "signature")
	data, err := os.ReadFile(channelPath)
	if err != nil {
		t.Fatal(err)
	}
	writeFile(t, channelPath, strings.Replace(string(data), `"0.8": "0.8.0"`, `"0.8": "0.7.0"`, 1))
	refused("edited", keys, "0.8.0", "signature")
}
