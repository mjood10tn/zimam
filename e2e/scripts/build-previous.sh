#!/usr/bin/env bash
# Builds the previous release for the upgrade run (scenarios/upgrade.sh):
# the newest earlier release on any branch (previous-tag.sh: the highest
# final vX.Y.Z whose commit doesn't contain HEAD, so a tagged commit gets
# the tag before its own), or E2E_PREVIOUS_TAG. The tag is
# checked out with git worktree add under $E2E_WORK, and built by that
# tree's own e2e/scripts/build.sh, unchanged: this tree's may rely on files
# the old one lacks. It runs with E2E_WORK set to
# $E2E_WORK/release-previous, so the old release, its throwaway key, its
# contract copy and binaries land there, and with E2E_VERSION set to the
# tag's version (E2E_PREVIOUS_VERSION overrides it). Its key,
# release-previous/keys/release-key, then signs this tree's build too
# (build.sh's E2E_RELEASE_KEY), as one key signs every real release.
# With E2E_PREVIOUS_ROTATE=1 (a tag from v0.7.0 on) the release changes key
# instead, as a real rotation does: the previous release is rebuilt to
# carry {e2e, e2e-next}, still signed by e2e, and release-previous/keys/
# gets next-key, e2e-next's private key (0600), and next-set, the key set
# {e2e-next} with every public key, for this tree's build (build.sh's
# E2E_RELEASE_KEY and E2E_RELEASE_KEYS_DIR; README.md).
# Writes release-previous/next-version: a version above the previous one
# for this tree's build, the tag's with the patch number one higher and
# the pre-release "e2e" (0.1.0 gives 0.1.1-e2e). The worktree is removed
# afterwards, whatever happens. A tag up to v0.7.1 (E2E_PREVIOUS_TAG only)
# can't install PHP on a fresh server: its sury pin holds back the libpcre2
# that sury's PHP 8.5 needs, which v0.7.2 and later fixed. Needs state.env
# from up.sh and a clone with its tags (fetch-depth: 0 on GitHub).
# shellcheck source=common.sh
source "$(dirname "$0")/common.sh"
load_state

tag=${E2E_PREVIOUS_TAG:-}
if [[ -z $tag ]]; then
	# previous-tag.sh says why on stderr when it finds none.
	tag=$(bash "$(dirname "$0")/previous-tag.sh") || exit 1
fi
git -C "$E2E_ROOT" rev-parse -q --verify "refs/tags/$tag^{commit}" >/dev/null || die "no tag $tag"
version=${E2E_PREVIOUS_VERSION:-${tag#v}}
[[ $version =~ ^([0-9]+)\.([0-9]+)\.([0-9]+)(-[0-9A-Za-z.-]+)?$ ]] ||
	die "the tag $tag doesn't name a version such as v1.2.3: set E2E_PREVIOUS_VERSION"
next=${BASH_REMATCH[1]}.${BASH_REMATCH[2]}.$((BASH_REMATCH[3] + 1))-e2e

prev=$E2E_WORK/release-previous
tree=$E2E_WORK/tree-previous
remove_tree() {
	git -C "$E2E_ROOT" worktree remove --force "$tree" 2>/dev/null || rm -rf "$tree"
	git -C "$E2E_ROOT" worktree prune
}
remove_tree
rm -rf "$prev"
mkdir -p "$prev"
cp "$E2E_WORK/state.env" "$prev/state.env"

log "the previous release: $tag as $version, in $tree"
trap remove_tree EXIT
git -C "$E2E_ROOT" worktree add -q --detach "$tree" "refs/tags/$tag"
# A tag from before common.sh read E2E_PORT sets the release server's port
# itself, which would put the wrong URL in the release when a second run on
# this host serves on another port. Only the port line of the throwaway
# checkout changes, and only when a run asks for another port; if that
# line isn't there afterwards (the tag's common.sh is laid out differently),
# the run stops here instead of building a release with the wrong URL.
if [[ -n ${E2E_PORT:-} && $E2E_PORT != 8080 ]]; then
	# shellcheck disable=SC2016 # the line's own ${...}
	sed -i 's/^E2E_PORT=8080$/E2E_PORT=${E2E_PORT:-8080}/' "$tree/e2e/scripts/common.sh"
	# shellcheck disable=SC2016
	grep -q '^E2E_PORT=${E2E_PORT:-8080}$' "$tree/e2e/scripts/common.sh" ||
		die "$tag's common.sh has no E2E_PORT line to read the port from: the build would use port 8080, not $E2E_PORT"
fi
E2E_WORK=$prev E2E_VERSION=$version bash "$tree/e2e/scripts/build.sh"

built=$(python3 -I -c 'import json, sys; print(json.load(open(sys.argv[1]))["version"])' "$prev/dist/manifest.json")
[[ $built == "$version" ]] || die "the previous build's manifest names $built, not $version"
[[ -f $prev/keys/release-key ]] || die "$tag's build.sh left no key at $prev/keys/release-key"

# The key change (R071-D5), as R07-D4 rotates real keys: the previous
# release, rebuilt by the tag's own build-release.sh from its build's
# panel, is signed by e2e and carries {e2e, e2e-next}; this tree's is then
# signed by e2e-next and carries {e2e-next} (README.md).
if [[ ${E2E_PREVIOUS_ROTATE:-} == 1 ]]; then
	grep -q RELEASE_KEYS_DIR "$tree/.github/scripts/build-release.sh" ||
		die "$tag's build-release.sh takes no key set: E2E_PREVIOUS_ROTATE needs v0.7.0 or later"
	keys=$prev/keys
	log "the key change: $tag again, signed by e2e and carrying {e2e, e2e-next}"
	mkdir "$keys/next"
	(cd "$E2E_ROOT/agent" && go run ./tools/release keygen -out "$keys/next") >/dev/null
	install -m 0600 "$keys/next/release-key" "$keys/next-key"
	for set in bridge-set next-set; do
		mkdir "$keys/$set"
		cp "$keys/release-key.pub" "$keys/$set/e2e.pub"
		cp "$keys/next/release-key.pub" "$keys/$set/e2e-next.pub"
	done
	rm -rf "$keys/next"
	printf 'e2e\ne2e-next\n' >"$keys/bridge-set/active"
	printf 'e2e-next\n' >"$keys/next-set/active"
	RELEASE_KEYS_DIR=$keys/bridge-set RELEASE_KEY_ID=e2e bash "$tree/.github/scripts/build-release.sh" "$version" "http://$BRIDGE:$E2E_PORT" \
		"$keys/release-key" "$prev/panel-dist/zimam-panel-$version.tar.gz" --e2e
	rm -rf "$prev/dist"
	mv "$tree/dist" "$prev/dist"
fi
printf '%s\n' "$next" >"$prev/next-version"
log "built $tag as $version in $prev; this tree builds as $next"
