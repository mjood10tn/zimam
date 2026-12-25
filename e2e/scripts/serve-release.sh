#!/usr/bin/env bash
# Serves the release build.sh made on the bridge, port 8080, in the layout
# GitHub uses: latest/download/<file> and download/v<version>/<file>. On a
# VPS the release is copied to the server and served there on 127.0.0.1,
# so nothing outside the server can reach it. E2E_DIST serves another
# build's dist instead: the upgrade run serves build-previous.sh's that
# way. The version comes from the release's manifest. E2E_RELEASES names a
# directory of more releases, one per subdirectory (build-upgrades.sh's):
# each is served under download/v<its version>/ too, beside E2E_DIST, which
# is the latest. The latest's channel is also at download/pre-release/, as
# release.yml publishes it (R10-D9).
# shellcheck source=common.sh
source "$(dirname "$0")/common.sh"
load_state
dist=${E2E_DIST:-$E2E_WORK/dist}
[[ -f $dist/manifest.json ]] || die "no release in $dist: run e2e/scripts/build.sh first"
manifest_version() {
	python3 -I -c 'import json, sys; print(json.load(open(sys.argv[1]))["version"])' "$1/manifest.json"
}
version=$(manifest_version "$dist")
# The releases under download/: the latest, and E2E_RELEASES'.
declare -A served=(["$version"]=$dist)
if [[ -n ${E2E_RELEASES:-} ]]; then
	for d in "$E2E_RELEASES"/*/; do
		[[ -f $d/manifest.json ]] && served[$(manifest_version "$d")]=${d%/}
	done
fi

if [[ $E2E_TARGET == vps ]]; then
	www=/var/tmp/zimam-e2e-www
	unit=$E2E_UNIT-www
	in_c bash -c "rm -rf $www && mkdir -p $www/latest/download"
	for f in "$dist"/*; do
		lxc file push -q "$f" "$E2E_CONTAINER$www/latest/download/${f##*/}"
	done
	in_c bash -c "mkdir -p $www/download/pre-release && cp $www/latest/download/channel.json* $www/download/pre-release/"
	for v in "${!served[@]}"; do
		in_c mkdir -p "$www/download/v$v"
		for f in "${served[$v]}"/*; do
			lxc file push -q "$f" "$E2E_CONTAINER$www/download/v$v/${f##*/}"
		done
	done
	in_c bash -c "systemctl stop $unit 2>/dev/null; systemctl reset-failed $unit 2>/dev/null;
		systemd-run -q --unit=$unit python3 -m http.server $E2E_PORT --bind 127.0.0.1 --directory $www"
	for _ in $(seq 30); do
		if in_c curl -fsS -o /dev/null "http://127.0.0.1:$E2E_PORT/latest/download/manifest.json" 2>/dev/null; then
			log "serving http://127.0.0.1:$E2E_PORT/ on the server"
			exit 0
		fi
		sleep 1
	done
	die "the release server didn't start on the server"
fi

www=$E2E_WORK/www
rm -rf "$www"
mkdir -p "$www/latest/download"
cp "$dist"/* "$www/latest/download/"
mkdir -p "$www/download/pre-release"
cp "$dist"/channel.json* "$www/download/pre-release/"
for v in "${!served[@]}"; do
	mkdir -p "$www/download/v$v"
	cp "${served[$v]}"/* "$www/download/v$v/"
done
as_root systemctl stop "$E2E_UNIT-www" 2>/dev/null || true
as_root systemctl reset-failed "$E2E_UNIT-www" 2>/dev/null || true
as_root systemd-run -q --unit="$E2E_UNIT-www" "$(type -P python3)" -m http.server "$E2E_PORT" --bind "$BRIDGE" --directory "$www"
for _ in $(seq 30); do
	if curl -fsS -o /dev/null "http://$BRIDGE:$E2E_PORT/latest/download/manifest.json" 2>/dev/null; then
		log "serving http://$BRIDGE:$E2E_PORT/"
		exit 0
	fi
	sleep 1
done
die "the release server didn't start"
