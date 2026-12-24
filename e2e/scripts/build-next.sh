#!/usr/bin/env bash
# Builds this tree as the release after build-previous.sh's, across the key
# change E2E_PREVIOUS_ROTATE=1 made (README.md, R071-D5): build.sh with
# release-previous/next-version, signed by e2e-next and carrying it alone,
# extending the previous release's channel, which names the retired e2e key
# that signed it, and with
# release/min-upgrade-from's min_upgrade_from, as release.yml builds a
# real release after a key change.
# shellcheck source=common.sh
source "$(dirname "$0")/common.sh"

prev=$E2E_WORK/release-previous
[[ -f $prev/keys/next-key && -f $prev/keys/next-set/active ]] ||
	die "no key change in $prev: run e2e/scripts/build-previous.sh with E2E_PREVIOUS_ROTATE=1 first"
min=$(grep -Ev '^[[:space:]]*(#|$)' "$E2E_ROOT/release/min-upgrade-from" || true)
[[ $(grep -c . <<<"$min") -le 1 ]] || die "release/min-upgrade-from has more than one version line"
E2E_VERSION=$(cat "$prev/next-version") \
	E2E_RELEASE_KEY=$prev/keys/next-key \
	E2E_RELEASE_KEYS_DIR=$prev/keys/next-set \
	E2E_PREVIOUS_CHANNEL=$prev/dist/channel.json \
	E2E_PREVIOUS_CHANNEL_KEY_ID=e2e \
	E2E_MIN_UPGRADE_FROM=$min \
	exec bash "$E2E_ROOT/e2e/scripts/build.sh"
