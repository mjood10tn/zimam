# Verify the install

The install command in [Install Zimam](../guide/install.md) pipes `install.sh` from GitHub straight into `bash`. The installer checks the signature of everything it downloads after that, but nothing checks `install.sh` itself. This page shows how to check it first, then run it.

You check three things:

1. The release manifest, `manifest.json`, is signed by the Zimam release key.
2. The manifest names that key and the release you expect.
3. `install.sh` has the SHA-256 that the signed manifest lists for it.

Every command runs on a stock Ubuntu 26.04 server with what it already has: `curl`, `openssl`, `python3` and `sha256sum`. You don't need root until the last step.

### What these checks prove

The release files, the public key and the fingerprints on these pages all come from the same GitHub repository. The checks catch a release file that was changed or replaced after it was signed, for example on the way to you. They don't protect you from someone who controls the repository: that person could replace the key, its fingerprint and the files together.

For a check that doesn't depend on GitHub alone, compare the key's fingerprint with one you saved earlier, or with one you got another way.

## Download the release files

Download the three release files and the public key into a new, empty folder. The block removes `~/zimam-verify` first, so you can run it again:

```bash
rm -rf ~/zimam-verify && mkdir ~/zimam-verify && cd ~/zimam-verify &&
  base=https://github.com/mjood10tn/zimam/releases/latest/download &&
  curl -fsSLO "$base/manifest.json" &&
  curl -fsSLO "$base/manifest.json.sig" &&
  curl -fsSLO "$base/install.sh" &&
  curl -fsSLO https://raw.githubusercontent.com/mjood10tn/zimam/master/release/keys/zimam-2027.pub &&
  echo "Downloaded into $PWD"
```

It must end with `Downloaded into` and the folder's path.

To check one release instead of the latest, set `base` to `https://github.com/mjood10tn/zimam/releases/download/v<version>`, for example `.../download/v0.7.1`. This works for v0.7.1 and later. Older releases are signed by the retired `dev` key, and v0.6.x and older manifests have no `key_id`. See [Release signing keys](keys.md).

Check the key's fingerprint against the one on [Release signing keys](keys.md):

```bash
openssl pkey -pubin -in zimam-2027.pub -outform DER | sha256sum
```

It must print:

```
7b04d516bf32fd8c412cdd3dcb939436960f5d14c1f946ed265ca68ff129c0ef  -
```

## Check the signature

The signature is a raw Ed25519 signature over the exact bytes of `manifest.json`. Check it as `install.sh` does:

```bash
openssl pkeyutl -verify -pubin -inkey zimam-2027.pub -rawin -in manifest.json -sigfile manifest.json.sig
```

It must print `Signature Verified Successfully`. If it prints `Signature Verification Failure`, stop: the manifest was changed, or it was signed by another key.

## Check the manifest

Read the key id, the version and the expiry from the manifest:

```bash
python3 -I -c 'import json; m = json.load(open("manifest.json")); print(m["key_id"], m["version"], m["expires"])'
```

For v0.7.1 it printed:

```
zimam-2027 0.7.1 2027-01-20T15:34:45Z
```

Check each value:

- The key id is `zimam-2027`, the key you checked the signature with.
- The version is the release you meant to install.
- The expiry is in the future. The installer refuses an expired manifest. The expiry moves each time the manifest is re-signed, so yours may differ from the example. See [Release signing keys](keys.md).

## Check the installer

Compare the SHA-256 of `install.sh` with the one the signed manifest lists:

```bash
want=$(python3 -I -c 'import json; print(json.load(open("manifest.json"))["artifacts"]["install.sh"])')
got="sha256:$(sha256sum install.sh | cut -d' ' -f1)"
echo "manifest: $want"
echo "download: $got"
[ "$got" = "$want" ] && echo "install.sh matches the signed manifest" || echo "install.sh does NOT match: stop"
```

It must print `install.sh matches the signed manifest`. If it prints `install.sh does NOT match: stop`, don't run it. Run the download block again. If they still don't match, report it as a security problem (see [Security model](model.md#reporting-a-vulnerability)).

## Run the installer

Run the file you checked, pinned to the version you checked. The block checks the signature, the key id and the SHA-256 again, and runs the installer only if all three pass:

```bash
key_id=$(python3 -I -c 'import json; print(json.load(open("manifest.json"))["key_id"])')
version=$(python3 -I -c 'import json; print(json.load(open("manifest.json"))["version"])')
want=$(python3 -I -c 'import json; print(json.load(open("manifest.json"))["artifacts"]["install.sh"])')
got="sha256:$(sha256sum install.sh | cut -d' ' -f1)"
if openssl pkeyutl -verify -pubin -inkey zimam-2027.pub -rawin -in manifest.json -sigfile manifest.json.sig >/dev/null &&
  [ "$key_id" = zimam-2027 ] && [ "$got" = "$want" ]; then
  sudo bash install.sh --version "$version" --panel-domain panel.example.com
else
  echo "STOP: a check failed, so install.sh was not run"
fi
```

Change `panel.example.com` to your panel's domain, and add the other flags you need from [Install Zimam](../guide/install.md#options).

`--version` makes the installer download that release, not whatever is latest by then. From v0.8.0, after it checks the server and before it installs any package, the installer does its own checks on the release:

- the manifest's signature, with the release keys built into `install.sh`;
- that the manifest names the key that signed it;
- that the manifest hasn't expired;
- the agent binary's SHA-256 against the manifest;
- that the manifest's version is the one you asked for;
- on a server that already runs Zimam, that the release isn't older than the installed one, or than the newest one the server has run.

For the version comparison it puts the verified agent at `/usr/local/sbin/zimam-agent.zimam-new` and runs it. If any check fails, it stops with an `Error:` line and removes that file. It has installed no package, created no user and changed no firewall rule. If all pass, it prints the release it verified:

```
==> Release <version>, signed by <key id>, valid until <expiry>
```

The version and key should be the ones you checked above. Only then does it install its packages from Ubuntu (Nginx, Certbot, UFW and the others), create the `zimam` user and set up the firewall.

The installer of v0.7.1 and older makes the same checks, but only after it has installed its packages from Ubuntu and created the `zimam` user, and it prints no such line.

Last checked against v0.7.1.
