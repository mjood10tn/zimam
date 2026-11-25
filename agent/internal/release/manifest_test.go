package release

import (
	"crypto/ed25519"
	"encoding/base64"
	"errors"
	"strings"
	"testing"
)

// testManifestV2 is testManifest in manifest v2 (R07-D1), naming keyID.
func testManifestV2(keyID string) Manifest {
	m := testManifest()
	m.ManifestVersion = 2
	m.KeyID = keyID
	m.MinUpgradeFrom = "0.0.9"
	m.NotesURL = "https://github.com/example/zimam/releases/tag/v0.1.0"
	m.TemplateVersions = &TemplateVersions{Current: 3, Security: 3}
	return m
}

func TestVerifyPicksKeyByID(t *testing.T) {
	pubA, privA := testKey(t)
	pubB, privB := testKey(t)
	keys := KeySet{"a": pubA, "b": pubB}
	for _, tc := range []struct {
		id   string
		priv ed25519.PrivateKey
	}{{"a", privA}, {"b", privB}} {
		manifest, sig := signed(t, tc.priv, testManifestV2(tc.id))
		m, err := Verify(manifest, sig, keys, testNow)
		if err != nil {
			t.Fatalf("signed by %s: %v", tc.id, err)
		}
		if m.KeyID != tc.id || m.MinUpgradeFrom != "0.0.9" || m.TemplateVersions.Current != 3 {
			t.Fatalf("read as %+v", m)
		}
	}
	// Named a, signed by b: both keys are in the set, but the manifest
	// names the key that signed it, or nothing.
	manifest, sig := signed(t, privB, testManifestV2("a"))
	if _, err := Verify(manifest, sig, keys, testNow); err == nil || !strings.Contains(err.Error(), `names the key "a"`) {
		t.Fatalf("named a, signed by b: err = %v", err)
	}
}

func TestVerifyRefusesUnknownKeyID(t *testing.T) {
	pubA, privA := testKey(t)
	_, privC := testKey(t)
	keys := KeySet{"a": pubA}
	// Signed by a key the agent doesn't carry: the signature fails.
	manifest, sig := signed(t, privC, testManifestV2("c"))
	if _, err := Verify(manifest, sig, keys, testNow); !errors.Is(err, ErrBadSignature) {
		t.Fatalf("unknown key: err = %v, want ErrBadSignature", err)
	}
	// Signed by a, but naming an id the agent doesn't know.
	manifest, sig = signed(t, privA, testManifestV2("c"))
	if _, err := Verify(manifest, sig, keys, testNow); err == nil || !strings.Contains(err.Error(), `"c"`) {
		t.Fatalf("unknown id: err = %v", err)
	}
	// No keys at all.
	if _, err := Verify(manifest, sig, KeySet{}, testNow); !errors.Is(err, ErrBadSignature) {
		t.Fatalf("empty set: err = %v, want ErrBadSignature", err)
	}
}

func TestVerifyRefusesTrailingData(t *testing.T) {
	pub, priv := testKey(t)
	keys := KeySet{"a": pub}
	for _, v := range []Manifest{testManifest(), testManifestV2("a")} {
		manifest, _ := signed(t, priv, v)
		for _, tail := range []string{`{}`, `x`, "\n{\"version\":\"9.9.9\"}", `[]`} {
			data := append([]byte(string(manifest)), tail...)
			_, err := Verify(data, ed25519.Sign(priv, data), keys, testNow)
			if err == nil || !strings.Contains(err.Error(), "after the JSON object") {
				t.Fatalf("v%d with %q after it: err = %v", v.ManifestVersion, tail, err)
			}
		}
		// Whitespace after the object, as the tool writes a final newline, is fine.
		data := append([]byte(string(manifest)), "\n  \n"...)
		if _, err := Verify(data, ed25519.Sign(priv, data), keys, testNow); err != nil {
			t.Fatalf("v%d with trailing whitespace: %v", v.ManifestVersion, err)
		}
	}
}

// v0.1–v0.6 manifests (no manifest_version, no key_id) still verify, with
// any key of the set: v0.7.0 itself is signed by the dev key (R07-D3).
func TestVerifyV1StillAccepted(t *testing.T) {
	devPub, devPriv := testKey(t)
	newPub, _ := testKey(t)
	manifest, sig := signed(t, devPriv, testManifest())
	m, err := Verify(manifest, sig, KeySet{"dev": devPub, "zimam-2027": newPub}, testNow)
	if err != nil {
		t.Fatal(err)
	}
	if m.ManifestVersion != 0 || m.KeyID != "" {
		t.Fatalf("read as %+v", m)
	}
	if strings.Contains(string(manifest), "manifest_version") || strings.Contains(string(manifest), "key_id") {
		t.Fatalf("a v1 manifest encodes v2 fields: %s", manifest)
	}
}

func TestVerifyRefusesUnknownManifestVersion(t *testing.T) {
	pub, priv := testKey(t)
	for _, v := range []int{1, 3, -1} {
		m := testManifestV2("a")
		m.ManifestVersion = v
		manifest, sig := signed(t, priv, m)
		if _, err := Verify(manifest, sig, KeySet{"a": pub}, testNow); err == nil || !strings.Contains(err.Error(), "manifest_version") {
			t.Fatalf("manifest_version %d: err = %v", v, err)
		}
	}
	// v2 fields without manifest_version 2 are a malformed v1 manifest.
	m := testManifestV2("a")
	m.ManifestVersion = 0
	manifest, sig := signed(t, priv, m)
	if _, err := Verify(manifest, sig, KeySet{"a": pub}, testNow); err == nil || !strings.Contains(err.Error(), "manifest_version") {
		t.Fatalf("v2 fields in v1: err = %v", err)
	}
}

func TestVerifyChecksV2Fields(t *testing.T) {
	pub, priv := testKey(t)
	for name, change := range map[string]func(*Manifest){
		"min_upgrade_from":  func(m *Manifest) { m.MinUpgradeFrom = "0.1" },
		"notes_url":         func(m *Manifest) { m.NotesURL = "javascript:alert(1)" },
		"template_versions": func(m *Manifest) { m.TemplateVersions = nil },
		"security":          func(m *Manifest) { m.TemplateVersions = &TemplateVersions{Current: 2, Security: 3} },
	} {
		m := testManifestV2("a")
		change(&m)
		manifest, sig := signed(t, priv, m)
		if _, err := Verify(manifest, sig, KeySet{"a": pub}, testNow); err == nil || !strings.Contains(err.Error(), name) {
			t.Errorf("%s: err = %v", name, err)
		}
	}
}

func TestParseKeySet(t *testing.T) {
	a, _ := testKey(t)
	b, _ := testKey(t)
	enc := base64.StdEncoding.EncodeToString
	stamp := "dev:" + enc(a) + ",zimam-2027:" + enc(b)
	keys, err := ParseKeySet(stamp)
	if err != nil {
		t.Fatal(err)
	}
	if len(keys) != 2 || !keys["dev"].Equal(a) || !keys["zimam-2027"].Equal(b) {
		t.Fatalf("parsed %v", keys)
	}
	if got := keys.String(); got != stamp {
		t.Fatalf("String() = %q, want %q", got, stamp)
	}
	c, _ := testKey(t)
	for _, bad := range []string{
		"",
		"dev",
		"dev:" + enc(a[:31]),
		"Dev:" + enc(a),
		"dev:" + enc(a) + ",dev:" + enc(b),
		"dev:" + enc(a) + ",new:" + enc(a),
		"a:" + enc(a) + ",b:" + enc(b) + ",c:" + enc(c),
		"dev:" + enc(a) + ",",
	} {
		if _, err := ParseKeySet(bad); err == nil {
			t.Errorf("ParseKeySet(%q) passed", bad)
		}
	}
}
