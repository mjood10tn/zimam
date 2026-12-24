# Release signing keys

Each release has a `manifest.json` that lists the SHA-256 of every release file. The manifest is signed with an Ed25519 release key, and `manifest.json.sig` holds the signature. `channel.json`, the list of releases the panel offers as upgrades, is signed the same way.

`install.sh` and every agent carry the public keys of the release keys they trust, at most two. They install or upgrade only to a release whose manifest is signed by one of those keys and hasn't expired. A manifest from v0.7.0 or later must also name the key that signed it. See [Verify the install](verify-install.md) to make the same checks by hand.

## Keys

| Key id | State | Fingerprint |
| --- | --- | --- |
| `zimam-2027` | Active. Signs v0.7.1 and later. | `7b04d516bf32fd8c412cdd3dcb939436960f5d14c1f946ed265ca68ff129c0ef` |
| `dev` | Retired. Signed v0.1.0 to v0.7.0. Kept in the repository so those releases can still be checked. v0.7.1 agents don't trust it. | `96dd16ed5b6982fcff279c8f717adbe05c4f6bb8a5c793ac3a078e479987e1fd` |

The public keys are in the repository as `release/keys/<key id>.pub` (PEM). `release/keys/active` lists the ids that new builds carry. Manifests from v0.7.0 on name their key in `key_id`. Manifests from v0.1.0 to v0.6.x have no `key_id`, and only `dev` signed them.

### Print a key's fingerprint

The fingerprint is the SHA-256 of the public key in DER form. In a clone of the repository:

```bash
openssl pkey -pubin -in release/keys/zimam-2027.pub -outform DER | sha256sum
openssl pkey -pubin -in release/keys/dev.pub -outform DER | sha256sum
```

## How long a signature lasts

- A release's manifest is signed for 45 days. The date is its `expires` field.
- Every Monday, a scheduled job re-signs the latest release of each minor version (for example the newest 0.7.x) once its manifest has fewer than 30 days left. It re-signs only manifests signed by the current key. The new manifest lasts another 45 days.
- A re-sign changes only `expires` and the signature (and `key_id`, when a release is moved to a new key). The release files and their SHA-256 values stay the same.
- The schedule doesn't re-sign an older release in the same minor, or a release signed by a retired key. For example v0.7.0, signed by `dev`, is left to expire. Once a manifest expires, the installer and the agent refuse it, so it can no longer be installed or upgraded to. Use a newer release instead.

## Key changes

### Rotation

A new key replaces the current one through a bridge release:

1. The new key is added to `release/keys/` and to `active`, beside the current key.
2. The bridge release is signed by the current key. Its agents and `install.sh` carry both keys. Its release notes say that older servers upgrade to it first.
3. The release after it is signed by the new key, and its agents carry only the new key, or the new key and the next one. Only a server on the bridge release or newer can upgrade to it (`min_upgrade_from`).

The release after the bridge release extends a channel that the old key signed. The person who builds it names that key once, in `PREVIOUS_CHANNEL_KEY_ID` (a variable of the `release` environment, which `.github/scripts/build-release.sh` also reads), and removes it after that release. Without it, the build stops; with it left in place, the next build stops too. From the time the old key leaves `active` until that release is published, the weekly re-sign fails, so re-sign by hand any release that needs it.

A server on the bridge release or newer upgrades as usual. A server older than the bridge release trusts only the old key, so it can't read the newest `channel.json`, and the panel's update check fails. To move it forward, either:

- run `sudo zimam-agent upgrade <bridge version>`, which checks the bridge release against its own `channel.json`, signed by the old key, then upgrade as usual. This works only while the bridge release's manifest hasn't expired: once the current key is the new one, the schedule no longer re-signs the bridge release, so it expires within 45 days; or
- run the latest installer again, which carries the new key. See [Upgrades](../guide/upgrades.md).

### If a key is compromised

There is no online revocation. An agent checks releases only against the keys it was built with, until it is upgraded or the installer replaces it. Agents download releases only from the repository's GitHub release address, over HTTPS. Until a server is moved off the compromised key, a release signed with that key and served from that address would pass its checks.

If a release key is compromised:

1. A new key is made. A bridge release is signed by the new key, and its agents carry both the compromised key and the new key. The release after it drops the compromised key, and from then on agents refuse anything it signs.
2. A GitHub security advisory names the key id, the time it was exposed and the bridge release.
3. A server that trusts only the compromised key can't check the bridge release, because the new key signed it, so the panel's upgrade fails. Recover it by running the latest installer again: it carries the new key and is downloaded from GitHub over HTTPS. Check it first with [Verify the install](verify-install.md), using the new key that the advisory names. The advisory says the same.

Last checked against v0.9.2.
