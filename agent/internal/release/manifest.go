package release

import (
	"bytes"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/url"
	"time"
)

// Manifest is manifest.json (design §3, R07-D1). The release tool writes it
// with this type, and the agent and the tool read it back with Verify. A
// v1 manifest (v0.1–v0.6) has none of the v2 fields, and omitempty keeps
// one byte for byte when it is encoded again, so resign leaves it v1.
type Manifest struct {
	ManifestVersion  int               `json:"manifest_version,omitempty"`
	KeyID            string            `json:"key_id,omitempty"`
	Version          string            `json:"version"`
	Protocol         int               `json:"protocol"`
	MinAgentVersion  string            `json:"min_agent_version"`
	MinUpgradeFrom   string            `json:"min_upgrade_from,omitempty"`
	PanelPHPMin      string            `json:"panel_php_min"`
	NotesURL         string            `json:"notes_url,omitempty"`
	TemplateVersions *TemplateVersions `json:"template_versions,omitempty"`
	Expires          time.Time         `json:"expires"`
	Artifacts        map[string]string `json:"artifacts"`
}

// TemplateVersions are the release's templates.Version and the newest
// version marked security (R07-D12), so the panel can tell that an upgrade
// re-renders sites. Agents decode manifests strictly, so every v2 field is
// here from v0.7.0 on.
type TemplateVersions struct {
	Current  int `json:"current"`
	Security int `json:"security"`
}

// ManifestV2 is the manifest_version this release writes.
const ManifestV2 = 2

// decodeStrict decodes exactly one JSON object into v: no unknown fields,
// and nothing but whitespace after it (the run-2 audit's note).
func decodeStrict(data []byte, v any) error {
	dec := json.NewDecoder(bytes.NewReader(data))
	dec.DisallowUnknownFields()
	if err := dec.Decode(v); err != nil {
		return err
	}
	if _, err := dec.Token(); !errors.Is(err, io.EOF) {
		return errors.New("there is data after the JSON object")
	}
	return nil
}

// checkFields checks what a manifest says about itself and the key that
// signed it.
func (m *Manifest) checkFields(signer string) error {
	v2 := m.KeyID != "" || m.MinUpgradeFrom != "" || m.NotesURL != "" || m.TemplateVersions != nil
	switch m.ManifestVersion {
	case 0:
		if v2 {
			return errors.New("release manifest: v2 fields without manifest_version 2")
		}
		return nil
	case ManifestV2:
	default:
		return fmt.Errorf("release manifest: manifest_version %d isn't one this agent reads", m.ManifestVersion)
	}
	if m.KeyID != signer {
		return fmt.Errorf("release manifest: it names the key %q but is signed by %q", m.KeyID, signer)
	}
	if m.MinUpgradeFrom != "" && !ValidVersion(m.MinUpgradeFrom) {
		return fmt.Errorf("release manifest: min_upgrade_from %q is not a SemVer version", m.MinUpgradeFrom)
	}
	if m.NotesURL != "" && !httpURL(m.NotesURL) {
		return fmt.Errorf("release manifest: notes_url %q isn't an http(s) URL", m.NotesURL)
	}
	if t := m.TemplateVersions; t == nil || t.Current < 1 {
		return errors.New("release manifest: template_versions needs current 1 or more")
	} else if t.Security < 0 || t.Security > t.Current {
		return errors.New("release manifest: template_versions' security must be from 0 to current")
	}
	return nil
}

func httpURL(s string) bool {
	u, err := url.Parse(s)
	return err == nil && (u.Scheme == "https" || u.Scheme == "http") && u.Host != ""
}

// CheckV2 checks a v2 manifest's own fields before it is signed, as Verify
// will check them once it is: the release tool runs it.
func (m *Manifest) CheckV2() error {
	if m.ManifestVersion != ManifestV2 || !ValidKeyID(m.KeyID) {
		return fmt.Errorf("release manifest: a v2 manifest needs manifest_version 2 and a key id, not %q", m.KeyID)
	}
	return m.checkFields(m.KeyID)
}
