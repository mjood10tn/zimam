#!/usr/bin/env bash
# Builds a signed release into dist/ at the top of the repository (design §3):
# the static agents for amd64 and arm64, install.sh with the release key set
# and base URL filled in, the panel tarball from build-panel.sh, manifest.json
# (v2, naming its key: R07-D1) and channel.json (R07-D6), each with its
# signature. release.yml runs it on a tag; e2e and local checks run it with a
# throwaway key.
#
# The key set comes from a key directory, release/keys unless
# RELEASE_KEYS_DIR names another (e2e's throwaway set): its active file lists
# the ids agents and install.sh carry, and the signing key must be one of
# them (R07-D2). The environment may also give:
#   PREVIOUS_CHANNEL  the latest release's channel.json, its .sig beside it,
#                     which this release's channel extends, signed by an
#                     active key; without it the channel starts with this
#                     release;
#   PREVIOUS_CHANNEL_LISTS   the latest published release's version, which
#                     PREVIOUS_CHANNEL must list;
#   PREVIOUS_CHANNEL_KEY_ID  only for the first release after a key
#                     rotation: the one retired key that signed
#                     PREVIOUS_CHANNEL;
#   MIN_UPGRADE_FROM  the manifest's min_upgrade_from (R07-D4);
#   RELEASE_KEY_ID    the id the signing key must have (release.yml sets it
#                     from the environment's variable), so a release is never
#                     signed by another active key than the one intended.
#
# The key is on disk while this runs, so it runs nothing but Go, git and the
# shell: no Composer, npm or PHP. The panel tarball is only hashed and
# copied, never unpacked. It needs go, git and GNU date.
#
# Usage: build-release.sh <version> <base-url> <private-key> <panel-tarball> [--e2e]
set -Eeuo pipefail

usage() {
	echo "usage: build-release.sh <version> <base-url> <private-key> <panel-tarball> [--e2e]" >&2
	exit 2
}

die() {
	echo "build-release: $*" >&2
	exit 1
}

[[ $# -eq 4 || ($# -eq 5 && $5 == --e2e) ]] || usage
version=$1
base_url=$2
key=$3
panel_tarball=$4
e2e=${5:-}

# The version names files here and directories on servers; the release
# tool then checks it is full SemVer.
[[ $version =~ ^[0-9]+\.[0-9]+\.[0-9]+(-[0-9A-Za-z.-]+)?$ ]] ||
	die "version $version isn't <major>.<minor>.<patch>[-<pre-release>]"
# The base URL ends up in install.sh, which runs as root, and in the agent:
# no quotes, spaces, \$, backticks, backslashes or &, and no trailing slash.
[[ $base_url =~ ^(https?|file)://[A-Za-z0-9._~:/@%+-]*[A-Za-z0-9._~:@%+-]$ ]] ||
	die "base URL $base_url isn't a plain http(s) or file URL without a trailing slash"
[[ -f $key ]] || die "no private key at $key"
key=$(realpath "$key")
# The tarball comes from a job that ran other people's code: take exactly
# the file build-panel.sh names, and nothing else.
tarball=zimam-panel-$version.tar.gz
[[ $(basename "$panel_tarball") == "$tarball" && -f $panel_tarball && ! -L $panel_tarball ]] ||
	die "the panel tarball must be a regular file named $tarball, not $panel_tarball"
panel_tarball=$(realpath "$panel_tarball")

root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
keys_dir=$(realpath "${RELEASE_KEYS_DIR:-$root/release/keys}")
[[ -f $keys_dir/active ]] || die "no key set at $keys_dir (an active file and <id>.pub keys)"
previous_channel=${PREVIOUS_CHANNEL:-}
[[ -z $previous_channel ]] || previous_channel=$(realpath "$previous_channel")
dist=$root/dist
installer=$root/installer/install.sh
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT

rm -rf "$dist"
mkdir -p "$dist"

echo "== release tool"
(cd "$root/agent" && go build -o "$work/release" ./tools/release)
public_pem=$("$work/release" pubkey -key "$key")
# The id of the signing key: the active key whose public half it is.
key_id=
keys_lines=
while read -r id; do
	[[ -z $id || $id == \#* ]] && continue
	pub=$(<"$keys_dir/$id.pub") || die "the active key $id has no $keys_dir/$id.pub"
	[[ $pub != "$public_pem" ]] || key_id=$id
	# install.sh's RELEASE_KEYS line: the id and the PEM's one-line body.
	keys_lines+="$id $(sed -n 2p "$keys_dir/$id.pub")"$'\n'
done <"$keys_dir/active"
[[ -n $key_id ]] || die "the signing key's public half isn't one of the active keys in $keys_dir"
[[ -z ${RELEASE_KEY_ID:-} || $RELEASE_KEY_ID == "$key_id" ]] ||
	die "the signing key is $key_id, but RELEASE_KEY_ID says $RELEASE_KEY_ID"
keyset=$("$work/release" keyset -keys "$keys_dir")
echo "signing with $key_id; agents and install.sh carry $keyset"

echo "== agents"
tags=()
[[ -z $e2e ]] || tags=(-tags e2e)
pkg=github.com/mjood10tn/zimam/agent/internal/release
ldflags="-s -w -X $pkg.Version=$version -X $pkg.ReleaseKeys=$keyset -X $pkg.BaseURL=$base_url"
for arch in amd64 arm64; do
	(cd "$root/agent" && CGO_ENABLED=0 GOOS=linux GOARCH=$arch \
		go build -trimpath -buildvcs=true "${tags[@]}" -ldflags "$ldflags" \
		-o "$dist/zimam-agent-linux-$arch" ./cmd/zimam-agent)
done

echo "== panel"
cp "$panel_tarball" "$dist/$tarball"
# panel_php_min (D7) comes from the committed composer.json and lock, never
# from the tarball, so the panel's build can't choose a signed field.
git -C "$root" show HEAD:panel/composer.json >"$work/composer.json"
git -C "$root" show HEAD:panel/composer.lock >"$work/composer.lock"

echo "== install.sh"
[[ -f $installer ]] || die "installer/install.sh is missing"
IFS= read -r -d '' script <"$installer" || true
for placeholder in @@RELEASE_KEYS@@ @@RELEASE_BASE_URL@@; do
	[[ $script == *"$placeholder"* ]] || die "installer/install.sh has no $placeholder"
done
script=${script//@@RELEASE_KEYS@@/"${keys_lines%$'\n'}"}
script=${script//@@RELEASE_BASE_URL@@/"$base_url"}
[[ $script != *@@RELEASE_* ]] || die "installer/install.sh has a placeholder this script doesn't fill"
printf '%s' "$script" >"$dist/install.sh"
chmod 0755 "$dist/install.sh"

echo "== manifest"
# OQ3: a manifest lasts 45 days; resign.yml renews it weekly once fewer
# than 30 are left (R07-D11).
expires=$(date -u -d '+45 days' +%Y-%m-%dT%H:%M:%SZ)
v2=(-key-id "$key_id" -notes-url "$base_url/tag/v$version")
[[ -z ${MIN_UPGRADE_FROM:-} ]] || v2+=(-min-upgrade-from "$MIN_UPGRADE_FROM")
"$work/release" manifest -version "$version" -expires "$expires" -composer "$work/composer.json" \
	"${v2[@]}" -out "$dist/manifest.json" \
	"$dist/zimam-agent-linux-amd64" "$dist/zimam-agent-linux-arm64" "$dist/$tarball" "$dist/install.sh"
"$work/release" sign -key "$key" "$dist/manifest.json"

echo "== channel"
previous=()
[[ -z $previous_channel ]] || previous=(-previous "$previous_channel")
[[ -z ${PREVIOUS_CHANNEL_LISTS:-} ]] || previous+=(-previous-lists "$PREVIOUS_CHANNEL_LISTS")
[[ -z ${PREVIOUS_CHANNEL_KEY_ID:-} ]] || previous+=(-retired-key "$PREVIOUS_CHANNEL_KEY_ID")
"$work/release" channel -keys "$keys_dir" "${previous[@]}" -manifest "$dist/manifest.json" -out "$dist/channel.json"
"$work/release" sign -key "$key" "$dist/channel.json"
"$work/release" verify -keys "$keys_dir" -agent-version "$version" "$dist"
ls -l "$dist"
