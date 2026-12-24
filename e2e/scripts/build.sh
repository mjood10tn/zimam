#!/usr/bin/env bash
# Builds what a run needs on this host, which has Go, PHP with Composer, and
# npm (design §14.2):
#   - a throwaway release key, and an e2e release whose base URL is this
#     host on the LXD bridge. With E2E_RELEASE_KEY (a private key's path,
#     outside $E2E_WORK/keys) the release is signed with that key instead:
#     the upgrade run signs both releases with the key build-previous.sh's
#     build made, as one release key signs every real release. The
#     upgrade across a key change (build-previous.sh's
#     E2E_PREVIOUS_ROTATE=1) gives four more, each optional, unset as
#     before:
#       E2E_RELEASE_KEYS_DIR  the key set the release carries (an active
#                             file and <id>.pub keys), instead of {e2e};
#       E2E_PREVIOUS_CHANNEL  the previous release's channel.json, its .sig
#                             beside it, which this release's extends;
#       E2E_PREVIOUS_CHANNEL_KEY_ID  the retired key that signed that
#                             channel, if this key set has dropped it;
#       E2E_MIN_UPGRADE_FROM  the manifest's min_upgrade_from;
#   - the panel with its dev dependencies, for the contract suite;
#   - the probe client and the root-only test binaries, for E2E_GOARCH
#     (the server's architecture; this host's by default).
# Needs state.env from up.sh, for the bridge address.
# shellcheck source=common.sh
source "$(dirname "$0")/common.sh"
load_state

w=$E2E_WORK
key=${E2E_RELEASE_KEY:-}
if [[ -n $key ]]; then
	[[ -f $key ]] || die "no private key at E2E_RELEASE_KEY=$key"
	key=$(realpath "$key")
	[[ $key != "$(realpath -m "$w/keys")"/* ]] || die "E2E_RELEASE_KEY must be outside $w/keys, which this script empties"
fi
rm -rf "${w:?}/keys" "${w:?}/panel-dist" "${w:?}/dist" "${w:?}/contract-test" "${w:?}/bin"
mkdir -p "$w/keys" "$w/bin"
chmod 0700 "$w/keys"

if [[ -n $key ]]; then
	log "the key $key and the e2e release $E2E_VERSION for http://$BRIDGE:$E2E_PORT"
	install -m 0600 "$key" "$w/keys/release-key"
	(cd "$E2E_ROOT/agent" && go run ./tools/release pubkey -key "$w/keys/release-key") >"$w/keys/release-key.pub"
else
	log "a throwaway key and the e2e release $E2E_VERSION for http://$BRIDGE:$E2E_PORT"
	(cd "$E2E_ROOT/agent" && go run ./tools/release keygen -out "$w/keys")
fi
# The key set the agent and install.sh carry (R07-D2): the one key, as e2e,
# or E2E_RELEASE_KEYS_DIR's.
keys_dir=${E2E_RELEASE_KEYS_DIR:-}
if [[ -n $keys_dir ]]; then
	[[ -f $keys_dir/active ]] || die "no key set at E2E_RELEASE_KEYS_DIR=$keys_dir"
	keys_dir=$(realpath "$keys_dir")
	[[ $keys_dir != "$(realpath -m "$w/keys")"/* ]] || die "E2E_RELEASE_KEYS_DIR must be outside $w/keys, which this script empties"
else
	keys_dir=$w/keys/set
	mkdir "$keys_dir"
	cp "$w/keys/release-key.pub" "$keys_dir/e2e.pub"
	printf 'e2e\n' >"$keys_dir/active"
fi
# The same two steps as release.yml: the panel first, then the signed release.
bash "$E2E_ROOT/.github/scripts/build-panel.sh" "$E2E_VERSION" "$w/panel-dist"
RELEASE_KEYS_DIR=$keys_dir PREVIOUS_CHANNEL=${E2E_PREVIOUS_CHANNEL:-} PREVIOUS_CHANNEL_KEY_ID=${E2E_PREVIOUS_CHANNEL_KEY_ID:-} MIN_UPGRADE_FROM=${E2E_MIN_UPGRADE_FROM:-} bash "$E2E_ROOT/.github/scripts/build-release.sh" "$E2E_VERSION" "http://$BRIDGE:$E2E_PORT" "$w/keys/release-key" \
	"$w/panel-dist/zimam-panel-$E2E_VERSION.tar.gz" --e2e
mv "$E2E_ROOT/dist" "$w/dist"

log "the panel with its dev dependencies"
mkdir "$w/contract-test"
git -C "$E2E_ROOT" archive --format=tar HEAD:panel | tar -x -C "$w/contract-test"
(
	cd "$w/contract-test" || exit
	composer install --no-interaction --no-progress --prefer-dist
	cp .env.example .env
	php artisan key:generate
)

log "the probe client and the root-only tests, for ${E2E_GOARCH:-this host}"
[[ -z ${E2E_GOARCH:-} ]] || export GOARCH=$E2E_GOARCH
(cd "$E2E_ROOT/e2e/probeclient" && CGO_ENABLED=0 go build -trimpath -o "$w/bin/probeclient" .)
(
	cd "$E2E_ROOT/agent" || exit
	for dir in $(grep -rl --include='*_test.go' '^//go:build roottest' . | xargs -n 1 dirname | sort -u); do
		CGO_ENABLED=0 go test -c -tags roottest -o "$w/bin/roottest-$(basename "$dir").test" "$dir"
	done
)
ls -l "$w/dist" "$w/bin"
