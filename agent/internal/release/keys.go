package release

import (
	"crypto/ed25519"
	"encoding/base64"
	"errors"
	"fmt"
	"maps"
	"regexp"
	"slices"
	"strings"
)

// maxKeys is the most keys an agent carries: the current one and the next
// (R07-D2, D4).
const maxKeys = 2

// keyIDRe is a key id: release/keys/<id>.pub's name and a manifest's key_id.
var keyIDRe = regexp.MustCompile(`^[a-z0-9][a-z0-9-]{0,31}$`)

// ValidKeyID reports whether id can name a release key.
func ValidKeyID(id string) bool { return keyIDRe.MatchString(id) }

// KeySet is the release keys an agent trusts, by id (R07-D2).
type KeySet map[string]ed25519.PublicKey

// ParseKeySet reads a stamp: "<id>:<base64 of the raw key>", one or two of
// them separated by commas, as build-release.sh stamps into ReleaseKeys.
func ParseKeySet(stamp string) (KeySet, error) {
	if stamp == "" {
		return nil, errors.New("no release keys")
	}
	keys := KeySet{}
	for item := range strings.SplitSeq(stamp, ",") {
		id, b64, ok := strings.Cut(item, ":")
		raw, err := base64.StdEncoding.DecodeString(b64)
		switch {
		case !ok || !ValidKeyID(id):
			return nil, fmt.Errorf("release key %q isn't <id>:<base64 key>", item)
		case err != nil || len(raw) != ed25519.PublicKeySize:
			return nil, fmt.Errorf("release key %s isn't a raw Ed25519 public key", id)
		case keys[id] != nil:
			return nil, fmt.Errorf("release key %s is listed twice", id)
		}
		for other, k := range keys {
			if k.Equal(ed25519.PublicKey(raw)) {
				return nil, fmt.Errorf("release keys %s and %s are the same key", other, id)
			}
		}
		keys[id] = raw
	}
	if len(keys) > maxKeys {
		return nil, fmt.Errorf("%d release keys; an agent carries at most %d", len(keys), maxKeys)
	}
	return keys, nil
}

// String is the set's stamp with the ids in order: what ParseKeySet reads.
func (k KeySet) String() string {
	var items []string
	for _, id := range slices.Sorted(maps.Keys(k)) {
		items = append(items, id+":"+base64.StdEncoding.EncodeToString(k[id]))
	}
	return strings.Join(items, ",")
}

// BuildKeys is the set this build carries (ReleaseKeys). A development
// build has none.
func BuildKeys() (KeySet, error) {
	keys, err := ParseKeySet(ReleaseKeys)
	if err != nil {
		return nil, fmt.Errorf("this agent carries no usable release key (a development build?), so it can't verify a release: %w", err)
	}
	return keys, nil
}

// signer returns the id of the key whose signature sig is over data's exact
// bytes. Nothing in data is read here: the caller then checks that the
// data names this key.
func (k KeySet) signer(data, sig []byte) (string, error) {
	if len(sig) != ed25519.SignatureSize {
		return "", ErrBadSignature
	}
	for _, id := range slices.Sorted(maps.Keys(k)) {
		if pub := k[id]; len(pub) == ed25519.PublicKeySize && ed25519.Verify(pub, data, sig) {
			return id, nil
		}
	}
	return "", ErrBadSignature
}
