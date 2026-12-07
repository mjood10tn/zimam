#!/usr/bin/env bash
# handoff.sh <artifact> <zip> waits for the artifact <artifact> of this run
# and saves it as <zip>, still zipped. In vps.yml a test job and its create
# job run side by side and pass each other the test job's public key and
# the server's addresses this way (OQ16, e2e/vps/README.md). The name must
# match exactly, and vps.yml's names hold the run attempt, so a re-run never
# takes an earlier attempt's artifact. It asks every 15 s for 20 minutes
# (GITHUB_TOKEN allows 1,000 requests an hour per repository), then gives
# up. A failed request or an unreadable answer is a miss; two artifacts by
# the name end the wait at once.
#
# actions/upload-artifact uploads the artifacts, since no REST endpoint
# creates one; from its v4 an artifact is listed and downloadable through
# the REST API as soon as it is uploaded, before its run ends. Needs curl,
# jq, GITHUB_TOKEN with actions: read, GITHUB_REPOSITORY and GITHUB_RUN_ID;
# GITHUB_API_URL is the runner's.
set -Eeuo pipefail

name=${1:?artifact name} zip=${2:?zip file}
: "${GITHUB_TOKEN:?}" "${GITHUB_REPOSITORY:?}" "${GITHUB_RUN_ID:?}"
api=${GITHUB_API_URL:-https://api.github.com}/repos/$GITHUB_REPOSITORY/actions

# get <curl args...> sends the token as a header read from stdin, so it is
# never in argv; curl drops it on the download's redirect to another host.
# No --retry: the next try is the retry.
get() {
	curl -fsSL --connect-timeout 10 --max-time 60 -H @- -H 'Accept: application/vnd.github+json' "$@" <<<"Authorization: Bearer $GITHUB_TOKEN"
}

# 80 tries 15 s apart, and never past 20 minutes when requests are slow.
end=$((SECONDS + 1200))
for ((try = 1; try <= 80 && SECONDS < end; try++)); do
	ids=$(get "$api/runs/$GITHUB_RUN_ID/artifacts?name=$name" |
		jq -r --arg name "$name" '.artifacts[] | select(.name == $name and (.expired | not)) | .id') || ids=
	if [[ $ids == *$'\n'* ]]; then
		printf 'e2e: more than one artifact of this run is named %s\n' "$name" >&2
		exit 1
	fi
	id=$ids
	# Both artifacts are a few hundred bytes.
	if [[ -n $id ]] && get --max-filesize 1048576 --create-dirs -o "$zip" "$api/artifacts/$id/zip"; then
		printf '== %s is artifact %s, found on try %d\n' "$name" "$id" "$try" >&2
		exit 0
	fi
	sleep 15
done
rm -f "$zip"
printf 'e2e: no artifact %s in this run after 20 minutes\n' "$name" >&2
exit 1
