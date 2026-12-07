package main

import (
	"bytes"
	"crypto/ed25519"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"os"
	"path/filepath"
	"time"

	"github.com/mjood10tn/zimam/agent/internal/release"
)

// maxResignDays keeps a re-signed manifest to the 45 days a build gives it
// (design §3, OQ3).
const maxResignDays = 45

// resign gives a published release's manifest a new expiry, -days from now,
// and signs it again (R01-D18, R07-D11). The directory must verify as it is,
// except for the expiry: the signature, every artifact's hash and the file
// set. The new manifest differs from the old one only in the expires value
// and, with -key-id, the key it names, and is verified again once written.
//
// Without -keys, the manifest must already be signed by -key. With -keys
// (a key directory, every key in it trusted) and -key-id (the id there of
// -key), it may be signed by any of those keys, and a v2 manifest then names
// -key-id: re-signing after a rotation. A v1 manifest names no key, and the
// agents that read it carry only the key that signed it, so it stays v1 and
// only that key re-signs it. With -renew-under, a manifest more than that
// many days from its expiry is left alone (R07-D11: 30).
func resign(args []string, stdout, stderr io.Writer) error {
	f := flags("resign", stderr)
	key := f.String("key", "", "")
	days := f.Int("days", 0, "")
	keysDir := f.String("keys", "", "")
	keyID := f.String("key-id", "", "")
	renewUnder := f.Int("renew-under", 0, "")
	if f.Parse(args) != nil || *key == "" || *days < 1 || *days > maxResignDays || f.NArg() != 1 ||
		(*keysDir == "") != (*keyID == "") || *renewUnder < 0 {
		return errUsage
	}
	priv, err := readPrivateKey(*key)
	if err != nil {
		return err
	}
	pub := priv.Public().(ed25519.PublicKey)
	dir := f.Arg(0)
	manifestPath := filepath.Join(dir, "manifest.json")
	data, err := os.ReadFile(manifestPath)
	if err != nil {
		return err
	}
	sig, err := os.ReadFile(manifestPath + ".sig")
	if err != nil {
		return err
	}
	var keys release.KeySet
	if *keysDir == "" {
		keys, err = resignKeys(pub, data, sig)
	} else {
		keys, err = loadKeys(*keysDir, false)
	}
	if err != nil {
		return err
	}
	m, err := verifyIgnoringExpiry(keys, data, sig)
	if err != nil {
		return err
	}
	if *keyID != "" {
		if !pub.Equal(keys[*keyID]) {
			return fmt.Errorf("the signing key isn't %s in %s", *keyID, *keysDir)
		}
		switch {
		case m.ManifestVersion >= release.ManifestV2:
			// After verify, KeyID is the key that signed it.
		case len(sig) != ed25519.SignatureSize || !ed25519.Verify(pub, data, sig):
			return fmt.Errorf("release %s has a v1 manifest, which names no key: only the key that signed it may re-sign it", m.Version)
		}
	}
	if left := time.Until(m.Expires); *renewUnder > 0 && left > time.Duration(*renewUnder)*24*time.Hour {
		fmt.Fprintf(stdout, "release %s left alone: it expires %s, more than %d days away\n", m.Version, m.Expires.Format(time.RFC3339), *renewUnder)
		return checkDir(m, dir)
	}
	if err := checkDir(m, dir); err != nil {
		return err
	}
	// Re-encoding must give back the exact bytes, so that setting expires
	// and encoding again changes nothing else.
	if again, err := encodeManifest(m); err != nil {
		return err
	} else if !bytes.Equal(again, data) {
		return errors.New("manifest.json isn't in the form the release tool writes, so it can't be re-signed with only its expiry changed")
	}
	old := m.Expires
	if *keyID != "" && m.ManifestVersion >= release.ManifestV2 {
		m.KeyID = *keyID
		keys = release.KeySet{*keyID: pub}
	}
	m.Expires = time.Now().UTC().Add(time.Duration(*days) * 24 * time.Hour).Truncate(time.Second)
	newData, err := encodeManifest(m)
	if err != nil {
		return err
	}
	if err := replaceFile(manifestPath, newData); err != nil {
		return err
	}
	if err := replaceFile(manifestPath+".sig", ed25519.Sign(priv, newData)); err != nil {
		return err
	}
	// The check verify makes, at the real time, on what was written.
	if data, err = os.ReadFile(manifestPath); err != nil {
		return err
	}
	if sig, err = os.ReadFile(manifestPath + ".sig"); err != nil {
		return err
	}
	if m, err = release.Verify(data, sig, keys, time.Now()); err != nil {
		return fmt.Errorf("the re-signed manifest: %w", err)
	}
	if err := checkDir(m, dir); err != nil {
		return fmt.Errorf("the re-signed manifest: %w", err)
	}
	fmt.Fprintf(stdout, "release %s re-signed: expires %s, was %s\n",
		m.Version, m.Expires.Format(time.RFC3339), old.Format(time.RFC3339))
	return nil
}

// verifyIgnoringExpiry runs release.Verify at the zero time, which is before
// every expiry, so every check but the expiry applies.
func verifyIgnoringExpiry(keys release.KeySet, data, sig []byte) (*release.Manifest, error) {
	return release.Verify(data, sig, keys, time.Time{})
}

// resignKeys is the key set resign verifies with: the signing key under the
// id the manifest names, read only after the signature over the exact
// bytes passed. A v1 manifest names none.
func resignKeys(pub ed25519.PublicKey, data, sig []byte) (release.KeySet, error) {
	if len(sig) != ed25519.SignatureSize || !ed25519.Verify(pub, data, sig) {
		return nil, release.ErrBadSignature
	}
	var head struct {
		KeyID string `json:"key_id"`
	}
	if err := json.Unmarshal(data, &head); err != nil {
		return nil, fmt.Errorf("release manifest: %w", err)
	}
	return release.KeySet{head.KeyID: pub}, nil
}

// replaceFile writes data to a new file beside name, then renames it over
// name, so name never holds a partial write.
func replaceFile(name string, data []byte) error {
	tmp, err := os.CreateTemp(filepath.Dir(name), "."+filepath.Base(name)+".*")
	if err != nil {
		return err
	}
	defer os.Remove(tmp.Name())
	if _, err := tmp.Write(data); err != nil {
		tmp.Close()
		return err
	}
	if err := tmp.Chmod(0o644); err != nil {
		tmp.Close()
		return err
	}
	if err := tmp.Close(); err != nil {
		return err
	}
	return os.Rename(tmp.Name(), name)
}
