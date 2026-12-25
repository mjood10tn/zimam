package release

import (
	"crypto/ed25519"
	"encoding/json"
	"errors"
	"strings"
	"testing"
	"time"

	"github.com/mjood10tn/zimam/agent/contract"
)

func manifestFor(version string) *Manifest {
	m := testManifestV2("a")
	m.Version = version
	m.MinAgentVersion = version
	m.Artifacts = map[string]string{"zimam-agent-linux-amd64": sha256Of("agent " + version)}
	m.NotesURL = "https://github.com/example/zimam/releases/tag/v" + version
	return &m
}

// channelOf builds a channel by adding each version in turn, as each
// release's build does.
func channelOf(t *testing.T, versions ...string) *Channel {
	t.Helper()
	var c *Channel
	for _, v := range versions {
		var err error
		if c, err = c.Add(manifestFor(v), "a", testNow); err != nil {
			t.Fatalf("adding %s: %v", v, err)
		}
	}
	return c
}

func signedChannel(t *testing.T, priv ed25519.PrivateKey, c *Channel) (data, sig []byte) {
	t.Helper()
	data, err := EncodeChannel(c)
	if err != nil {
		t.Fatal(err)
	}
	return data, ed25519.Sign(priv, data)
}

func TestChannelListsMinorLatest(t *testing.T) {
	// 0.6.3 is a patch of an older minor, published after 0.7.0.
	c := channelOf(t, "0.6.0", "0.6.1", "0.7.0", "0.6.3", "0.7.1", "0.8.0-rc.1", "0.9.0-e2e.1", "0.9.0-e2e.2")
	want := map[string]string{"0.6": "0.6.3", "0.7": "0.7.1", "0.8": "0.8.0-rc.1", "0.9": "0.9.0-e2e.2"}
	if len(c.Latest) != len(want) {
		t.Fatalf("latest = %v, want %v", c.Latest, want)
	}
	for minor, v := range want {
		if c.Latest[minor] != v {
			t.Errorf("latest[%s] = %q, want %q", minor, c.Latest[minor], v)
		}
	}
	// A stable release hides its minor's pre-releases from Latest.
	c = channelOf(t, "0.8.0-rc.1", "0.8.0", "0.8.1-rc.1")
	if c.Latest["0.8"] != "0.8.0" {
		t.Errorf("latest[0.8] = %q, want 0.8.0", c.Latest["0.8"])
	}
	// Every version is listed, ascending, once.
	var got []string
	for _, r := range channelOf(t, "0.7.1", "0.6.0", "0.7.0").Releases {
		got = append(got, r.Version)
	}
	if strings.Join(got, " ") != "0.6.0 0.7.0 0.7.1" {
		t.Errorf("releases = %v", got)
	}
	if _, err := c.Add(manifestFor("0.8.0"), "a", testNow); err == nil {
		t.Error("the same version was added twice")
	}
}

func TestChannelSignatureChecked(t *testing.T) {
	pubA, privA := testKey(t)
	pubB, privB := testKey(t)
	keys := KeySet{"a": pubA, "b": pubB}
	c := channelOf(t, "0.7.0", "0.7.1")
	data, sig := signedChannel(t, privA, c)
	got, err := VerifyChannel(data, sig, keys)
	if err != nil {
		t.Fatal(err)
	}
	if got.Latest["0.7"] != "0.7.1" || len(got.Releases) != 2 {
		t.Fatalf("read as %+v", got)
	}
	tampered := []byte(strings.Replace(string(data), "0.7.1", "0.7.9", 1))
	if _, err := VerifyChannel(tampered, sig, keys); !errors.Is(err, ErrBadChannelSignature) {
		t.Errorf("tampered: err = %v, want ErrBadSignature", err)
	}
	// Signed by b while naming a.
	if _, err := VerifyChannel(data, ed25519.Sign(privB, data), keys); err == nil || !strings.Contains(err.Error(), `names the key "a"`) {
		t.Errorf("named a, signed by b: err = %v", err)
	}
	trailing := append([]byte(string(data)), "{}"...)
	if _, err := VerifyChannel(trailing, ed25519.Sign(privA, trailing), keys); err == nil || !strings.Contains(err.Error(), "after the JSON object") {
		t.Errorf("trailing data: err = %v", err)
	}
	// A signed channel whose latest map disagrees with its releases.
	c.Latest["0.7"] = "0.7.0"
	data, sig = signedChannel(t, privA, c)
	if _, err := VerifyChannel(data, sig, keys); err == nil || !strings.Contains(err.Error(), "latest") {
		t.Errorf("inconsistent latest: err = %v", err)
	}
}

// The channel pins a release's artifacts, not its manifest's bytes, so a
// manifest re-signed with a new expiry (R07-D11) still matches its entry.
func TestChannelSurvivesResign(t *testing.T) {
	c := channelOf(t, "0.7.0")
	m := manifestFor("0.7.0")
	if err := c.Check(m); err != nil {
		t.Fatal(err)
	}
	resigned := *m
	resigned.Expires = m.Expires.Add(45 * 24 * time.Hour)
	resigned.KeyID = "b"
	if err := c.Check(&resigned); err != nil {
		t.Fatalf("re-signed manifest: %v", err)
	}
	changed := *m
	changed.Artifacts = map[string]string{"zimam-agent-linux-amd64": sha256Of("something else")}
	if err := c.Check(&changed); err == nil || !strings.Contains(err.Error(), "artifacts") {
		t.Fatalf("changed artifact: err = %v", err)
	}
	if err := c.Check(manifestFor("0.7.1")); err == nil || !strings.Contains(err.Error(), "0.7.1") {
		t.Fatalf("unlisted version: err = %v", err)
	}
}

func TestChannelRoundTrips(t *testing.T) {
	c := channelOf(t, "0.7.0")
	data, err := EncodeChannel(c)
	if err != nil {
		t.Fatal(err)
	}
	var raw map[string]any
	if err := json.Unmarshal(data, &raw); err != nil {
		t.Fatal(err)
	}
	if raw["channel_version"] != float64(1) || raw["key_id"] != "a" {
		t.Fatalf("encoded as %s", data)
	}
}

// versions is a channel's releases, joined.
func versions(c *Channel) string {
	var vs []string
	for _, r := range c.Releases {
		vs = append(vs, r.Version)
	}
	return strings.Join(vs, " ")
}

// A stable server sees no pre-release, even one a channel lists, and no
// minor that has only pre-releases (R10-D9).
func TestStableChannelHidesPreReleases(t *testing.T) {
	c := channelOf(t, "0.9.2", "1.0.0-rc.1", "0.9.3-rc.1")
	seen := c.For(contract.ChannelStable)
	if got := versions(seen); got != "0.9.2" {
		t.Errorf("releases = %q, want 0.9.2 only", got)
	}
	if len(seen.Latest) != 1 || seen.Latest["0.9"] != "0.9.2" {
		t.Errorf("latest = %v, want 0.9: 0.9.2 only", seen.Latest)
	}
	if versions(c) != "0.9.2 0.9.3-rc.1 1.0.0-rc.1" || len(c.Latest) != 2 {
		t.Errorf("the channel itself changed: %q, %v", versions(c), c.Latest)
	}
}

func TestPreReleaseChannelShowsThem(t *testing.T) {
	c := channelOf(t, "0.9.2", "1.0.0-rc.1").For(contract.ChannelPreRelease)
	if got := versions(c); got != "0.9.2 1.0.0-rc.1" || c.Latest["1.0"] != "1.0.0-rc.1" {
		t.Errorf("releases = %q, latest = %v", got, c.Latest)
	}
}
