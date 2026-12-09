package main

import (
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"github.com/mjood10tn/zimam/agent/internal/release"
)

// keysDir makes a key directory like release/keys whose active set is the
// one public key, under the id "test".
func keysDir(t *testing.T, public string) string {
	t.Helper()
	return keysDirOf(t, map[string]string{"test": public}, "test")
}

// keysDirOf makes a key directory holding every key of pubs, by id, with
// the ids of active in its active file.
func keysDirOf(t *testing.T, pubs map[string]string, active ...string) string {
	t.Helper()
	dir := t.TempDir()
	for id, public := range pubs {
		data, err := os.ReadFile(public)
		if err != nil {
			t.Fatal(err)
		}
		writeFile(t, filepath.Join(dir, id+".pub"), string(data))
	}
	writeFile(t, filepath.Join(dir, "active"), "# the keys agents carry\n"+strings.Join(active, "\n")+"\n")
	return dir
}

// distV2 builds a signed v2 release directory: its manifest names keyID
// and is signed by private.
func distV2(t *testing.T, private, keyID, version string) string {
	t.Helper()
	dir := t.TempDir()
	writeFile(t, filepath.Join(dir, "zimam-agent-linux-amd64"), "agent "+version)
	writeFile(t, filepath.Join(dir, "install.sh"), "#!/bin/bash\n")
	mustRun(t, "manifest", "-version", version, "-expires", time.Now().Add(time.Hour).UTC().Format(time.RFC3339),
		"-composer", composerFiles(t, "8.3", "8.3"), "-key-id", keyID, "-min-upgrade-from", "0.6.0",
		"-notes-url", "https://github.com/example/zimam/releases/tag/v"+version,
		"-out", filepath.Join(dir, "manifest.json"),
		filepath.Join(dir, "zimam-agent-linux-amd64"), filepath.Join(dir, "install.sh"))
	mustRun(t, "sign", "-key", private, filepath.Join(dir, "manifest.json"))
	return dir
}

func TestKeysetPrintsTheActiveStamp(t *testing.T) {
	devPrivate, devPublic := keyPair(t)
	newPrivate, newPublic := keyPair(t)
	dir := keysDirOf(t, map[string]string{"dev": devPublic, "zimam-2027": newPublic, "old": devPublic}, "dev", "zimam-2027")
	got := strings.TrimSpace(mustRun(t, "keyset", "-keys", dir))
	want := "dev:" + rawKey(t, devPrivate) + ",zimam-2027:" + rawKey(t, newPrivate)
	if got != want {
		t.Fatalf("keyset = %q, want %q", got, want)
	}
	if _, err := release.ParseKeySet(got); err != nil {
		t.Fatalf("the agent can't read the stamp: %v", err)
	}
	for name, active := range map[string]string{
		"unknown id":  "dev\nnope\n",
		"empty":       "# nothing\n",
		"three keys":  "dev\nzimam-2027\nold\n",
		"invalid id":  "Dev\n",
		"twice":       "dev\ndev\n",
		"same key":    "dev\nold\n",
		"path in id":  "../dev\n",
		"blank lines": "\n\n",
	} {
		writeFile(t, filepath.Join(dir, "active"), active)
		if _, stderr, code := runTool(t, "keyset", "-keys", dir); code == 0 {
			t.Errorf("%s: keyset exited 0", name)
		} else if stderr == "" {
			t.Errorf("%s: no reason given", name)
		}
	}
}

func TestManifestV2NamesItsKey(t *testing.T) {
	private, public := keyPair(t)
	dir := distV2(t, private, "test", "0.7.0")
	mustRun(t, "verify", "-keys", keysDir(t, public), "-agent-version", "0.7.0", dir)
	data, _ := os.ReadFile(filepath.Join(dir, "manifest.json"))
	for _, want := range []string{`"manifest_version": 2`, `"key_id": "test"`, `"min_upgrade_from": "0.6.0"`,
		`"notes_url": "https://github.com/example/zimam/releases/tag/v0.7.0"`, `"template_versions"`} {
		if !strings.Contains(string(data), want) {
			t.Errorf("manifest lacks %s:\n%s", want, data)
		}
	}
	// The same key under another id: the manifest names "test".
	_, stderr, code := runTool(t, "verify", "-keys", keysDirOf(t, map[string]string{"other": public}, "other"), "-agent-version", "0.7.0", dir)
	if code == 0 || !strings.Contains(stderr, `names the key "test"`) {
		t.Fatalf("exit %d: %s", code, stderr)
	}
	for name, args := range map[string][]string{
		"bad key id":           {"-key-id", "Not An Id"},
		"bad min_upgrade_from": {"-key-id", "test", "-min-upgrade-from", "0.6"},
		"bad notes URL":        {"-key-id", "test", "-notes-url", "file:///etc/passwd"},
		"v2 field without id":  {"-min-upgrade-from", "0.6.0"},
	} {
		out := filepath.Join(t.TempDir(), "manifest.json")
		args = append([]string{"manifest", "-version", "0.7.0", "-expires", "2026-12-02T00:00:00Z",
			"-composer", composerFiles(t, "8.3", "8.3"), "-out", out}, args...)
		if _, _, code := runTool(t, append(args, filepath.Join(dir, "install.sh"))...); code == 0 {
			t.Errorf("%s: manifest exited 0", name)
		}
	}
}

// The channel: each release adds itself to the previous one and signs it;
// verify checks it with the manifest beside it.
func TestChannelCommand(t *testing.T) {
	private, public := keyPair(t)
	keys := keysDir(t, public)
	first := distV2(t, private, "test", "0.7.0")
	mustRun(t, "channel", "-keys", keys, "-manifest", filepath.Join(first, "manifest.json"), "-out", filepath.Join(first, "channel.json"))
	mustRun(t, "sign", "-key", private, filepath.Join(first, "channel.json"))
	mustRun(t, "verify", "-keys", keys, "-agent-version", "0.7.0", first)

	second := distV2(t, private, "test", "0.7.1")
	mustRun(t, "channel", "-keys", keys, "-previous", filepath.Join(first, "channel.json"),
		"-manifest", filepath.Join(second, "manifest.json"), "-out", filepath.Join(second, "channel.json"))
	mustRun(t, "sign", "-key", private, filepath.Join(second, "channel.json"))
	mustRun(t, "verify", "-keys", keys, "-agent-version", "0.7.1", second)
	data, _ := os.ReadFile(filepath.Join(second, "channel.json"))
	sig, _ := os.ReadFile(filepath.Join(second, "channel.json.sig"))
	c, err := release.VerifyChannel(data, sig, release.KeySet{"test": mustPublic(t, public)})
	if err != nil {
		t.Fatal(err)
	}
	if len(c.Releases) != 2 || c.Latest["0.7"] != "0.7.1" {
		t.Fatalf("channel %+v", c)
	}

	// A previous channel whose signature fails is refused.
	writeFile(t, filepath.Join(first, "channel.json.sig"), "not a signature")
	_, stderr, code := runTool(t, "channel", "-keys", keys, "-previous", filepath.Join(first, "channel.json"),
		"-manifest", filepath.Join(second, "manifest.json"), "-out", filepath.Join(t.TempDir(), "channel.json"))
	if code == 0 || !strings.Contains(stderr, "signature") {
		t.Fatalf("bad previous signature: exit %d: %s", code, stderr)
	}

	// verify refuses a channel that doesn't list the release beside it.
	third := distV2(t, private, "test", "0.7.2")
	writeFile(t, filepath.Join(third, "channel.json"), string(data))
	mustRun(t, "sign", "-key", private, filepath.Join(third, "channel.json"))
	if _, stderr, code := runTool(t, "verify", "-keys", keys, "-agent-version", "0.7.2", third); code == 0 || !strings.Contains(stderr, "0.7.2") {
		t.Fatalf("channel without the release: exit %d: %s", code, stderr)
	}
	// ... and a channel without its signature.
	os.Remove(filepath.Join(second, "channel.json.sig"))
	if _, _, code := runTool(t, "verify", "-keys", keys, "-agent-version", "0.7.1", second); code == 0 {
		t.Fatal("unsigned channel: verify exited 0")
	}
}

func mustPublic(t *testing.T, public string) []byte {
	t.Helper()
	pub, err := readPublicKey(public)
	if err != nil {
		t.Fatal(err)
	}
	return pub
}
