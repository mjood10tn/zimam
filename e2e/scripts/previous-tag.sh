#!/usr/bin/env bash
# Prints the tag the upgrade run starts from: the highest final release
# (vX.Y.Z, no pre-release) whose commit doesn't contain <rev>, wherever it
# sits: on a patch branch that master never merged (v0.7.2) counts too.
# git sorts by version, so v0.10.0 is above v0.9.0. A commit that is itself
# tagged contains its own tag, so it gets the one before.
#
# The tree's own version isn't written anywhere in it, so it is taken from
# the history: the highest final tag below <rev> is where this tree came
# from, and a candidate on a higher minor line than that one is a later
# release on another branch (v0.9.0 seen from a v0.8 branch), which this tree
# can't upgrade from. With no tag below <rev> nothing is left out that way.
#
# usage: previous-tag.sh [<rev>]   (default HEAD, in this checkout)
# build-previous.sh calls it; E2E_PREVIOUS_TAG skips it. It needs the tags
# (fetch-depth: 0 on GitHub). Without a match it stops with a message.
# shellcheck source=common.sh
source "$(dirname "$0")/common.sh"

rev=${1:-HEAD}
final='^v([0-9]+)\.([0-9]+)\.[0-9]+$'

# tags <git tag options> lists the final tags, highest first. A failing git
# ends the subshell it runs in, so every caller adds `|| exit 1`.
tags() {
	local out
	out=$(git -C "$E2E_ROOT" tag --list 'v*' --sort=-v:refname "$@") || die "previous-tag: git tag failed"
	grep -E "$final" <<<"$out" || true
}

git -C "$E2E_ROOT" rev-parse -q --verify "$rev^{commit}" >/dev/null || die "previous-tag: no commit $rev"
below=$(tags --merged "$rev" --no-contains "$rev") || exit 1
later=$(tags --no-contains "$rev") || exit 1

cap_major=- cap_minor=-
read -r from <<<"$below" || true
if [[ $from =~ $final ]]; then cap_major=${BASH_REMATCH[1]} cap_minor=${BASH_REMATCH[2]}; fi
while read -r t; do
	[[ $t =~ $final ]] || continue
	[[ $cap_major == - ]] || ((BASH_REMATCH[1] < cap_major || (BASH_REMATCH[1] == cap_major && BASH_REMATCH[2] <= cap_minor))) || continue
	printf '%s\n' "$t"
	exit 0
done <<<"$later"
die "no release tag before $rev: fetch the tags (fetch-depth: 0), or set E2E_PREVIOUS_TAG"
