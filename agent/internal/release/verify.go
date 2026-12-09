package release

import (
	"crypto/sha256"
	"crypto/subtle"
	"encoding/hex"
	"errors"
	"fmt"
	"io"
	"maps"
	"slices"
	"time"

	"github.com/mjood10tn/zimam/agent/contract"
)

var (
	ErrBadSignature = errors.New("the release manifest's signature is not valid")
	ErrExpired      = errors.New("the release manifest has expired")
)

// Verify checks the signature over the exact bytes with the keys of the
// set before reading anything from them, then that a v2 manifest names
// the key that signed it (R07-D1, D2), then the versions, the expiry and
// the protocol. The agent's own minimum is CheckAgent's: an upgrade reads
// manifests newer than the agent reading them.
func Verify(manifest, sig []byte, keys KeySet, now time.Time) (*Manifest, error) {
	signer, err := keys.signer(manifest, sig)
	if err != nil {
		return nil, err
	}
	var m Manifest
	if err := decodeStrict(manifest, &m); err != nil {
		return nil, fmt.Errorf("release manifest: %w", err)
	}
	if err := m.checkFields(signer); err != nil {
		return nil, err
	}
	// An invalid min_agent_version would sort below every agent and let
	// each one through.
	if !ValidVersion(m.Version) {
		return nil, fmt.Errorf("release manifest: version %q is not a SemVer version", m.Version)
	}
	if !ValidVersion(m.MinAgentVersion) {
		return nil, fmt.Errorf("release manifest: min_agent_version %q is not a SemVer version", m.MinAgentVersion)
	}
	if !now.Before(m.Expires) {
		return nil, ErrExpired
	}
	if !slices.Contains(contract.SupportedProtocols, m.Protocol) {
		return nil, fmt.Errorf("release protocol %d is not supported by this agent", m.Protocol)
	}
	return &m, nil
}

// CheckAgent refuses an agent older than the release's min_agent_version:
// bootstrap installs the panel of its own release.
func (m *Manifest) CheckAgent(agentVersion string) error {
	if CompareVersions(agentVersion, m.MinAgentVersion) < 0 {
		return fmt.Errorf("the release needs agent %s or newer", m.MinAgentVersion)
	}
	return nil
}

// CheckArtifact streams r and compares its SHA-256 with the manifest entry.
func (m *Manifest) CheckArtifact(name string, r io.Reader) error {
	want, ok := m.Artifacts[name]
	if !ok {
		return fmt.Errorf("artifact %s is not in the manifest", name)
	}
	h := sha256.New()
	if _, err := io.Copy(h, r); err != nil {
		return err
	}
	got := "sha256:" + hex.EncodeToString(h.Sum(nil))
	if subtle.ConstantTimeCompare([]byte(got), []byte(want)) != 1 {
		return fmt.Errorf("artifact %s does not match the signed manifest", name)
	}
	return nil
}

// ArtifactsDigest pins a release's artifacts, not its manifest's bytes: the
// SHA-256 of "<name> <hash>\n" lines in name order. A re-signed manifest of
// the same release has the same digest (R07-D6, D11).
func (m *Manifest) ArtifactsDigest() string {
	h := sha256.New()
	for _, name := range slices.Sorted(maps.Keys(m.Artifacts)) {
		fmt.Fprintf(h, "%s %s\n", name, m.Artifacts[name])
	}
	return "sha256:" + hex.EncodeToString(h.Sum(nil))
}
