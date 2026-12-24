#!/usr/bin/env bash
# Builds the releases scenarios/v07-upgrade.sh moves a server between (v0.7.0
# plan, Task 14): three builds of this tree, 0.7.0-e2e.1, .2 and .3, with
# throwaway keys that rotate as R07-D4 rotates real ones:
#   .1  signed by e2e-a, its agents carry {e2e-a};
#   .2  signed by e2e-a, carrying {e2e-a, e2e-b}: the bridge release;
#   .3  signed by e2e-b, carrying {e2e-b}, with min_upgrade_from .2.
# Each release's channel extends the one before, as release.yml's do. A
# third key, e2e-c, is in no set: the probes sign a manifest with it.
# Releases go to $E2E_WORK/releases/<version>/, served by serve-release.sh
# with E2E_RELEASES; keys to $E2E_WORK/upgrade-keys. The panel is built
# once: its tarball holds no version, only its name does. Also builds the
# probe client, for E2E_GOARCH (this host's by default).
# Needs state.env from up.sh, for the bridge address.
# shellcheck source=common.sh
source "$(dirname "$0")/common.sh"
load_state

w=$E2E_WORK
keys=$w/upgrade-keys
releases=$w/releases
versions=(0.7.0-e2e.1 0.7.0-e2e.2 0.7.0-e2e.3)
rm -rf "${keys:?}" "${releases:?}" "${w:?}/upgrade-panel"
mkdir -p "$keys" "$releases" "$w/bin"
chmod 0700 "$keys"

release() { (cd "$E2E_ROOT/agent" && go run ./tools/release "$@"); }

log "throwaway keys e2e-a, e2e-b and e2e-c"
for id in a b c; do
	mkdir "$keys/$id"
	release keygen -out "$keys/$id" >/dev/null
done
# set <n> <id>... writes key set n: every key's .pub (the release after a
# rotation checks the channel before it with the retired key, by name), and
# an active file naming the ones agents carry.
set_of() {
	local dir=$keys/set$1 id
	shift
	mkdir "$dir"
	for id in a b; do
		cp "$keys/$id/release-key.pub" "$dir/e2e-$id.pub"
	done
	printf 'e2e-%s\n' "$@" >"$dir/active"
}
set_of 1 a
set_of 2 a b
set_of 3 b

log "the panel, once"
bash "$E2E_ROOT/.github/scripts/build-panel.sh" "${versions[0]}" "$w/upgrade-panel"

# build <n> <signing key> [min_upgrade_from] [retired key of the previous
# channel] builds release n with set n.
build() {
	local n=$1 key=$2 min=${3:-} retired=${4:-} version=${versions[$1 - 1]} tarball previous=
	tarball=$w/upgrade-panel/zimam-panel-$version.tar.gz
	[[ -f $tarball ]] || cp "$w/upgrade-panel/zimam-panel-${versions[0]}.tar.gz" "$tarball"
	((n == 1)) || previous=$releases/${versions[$n - 2]}/channel.json
	log "release $version, signed by e2e-$key, carrying $(paste -sd, "$keys/set$n/active")"
	RELEASE_KEYS_DIR=$keys/set$n PREVIOUS_CHANNEL=$previous MIN_UPGRADE_FROM=$min RELEASE_KEY_ID=e2e-$key \
		PREVIOUS_CHANNEL_KEY_ID=$retired \
		bash "$E2E_ROOT/.github/scripts/build-release.sh" "$version" "http://$BRIDGE:$E2E_PORT" "$keys/$key/release-key" "$tarball" --e2e
	mv "$E2E_ROOT/dist" "$releases/$version"
}
build 1 a
build 2 a
build 3 b "${versions[1]}" e2e-a

log "the probe client, for ${E2E_GOARCH:-this host}"
[[ -z ${E2E_GOARCH:-} ]] || export GOARCH=$E2E_GOARCH
(cd "$E2E_ROOT/e2e/probeclient" && CGO_ENABLED=0 go build -trimpath -o "$w/bin/probeclient" .)
ls -l "$releases"/*
