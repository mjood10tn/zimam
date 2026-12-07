#!/usr/bin/env bash
# handoff.sh against a stub of GitHub's artifacts API: prepared files served
# by python3's http.server, which answers 401 without the token. Each case
# is a run of its own. It finds an artifact by its exact name, also one that
# shows only after three misses (a 404 among them), and fails fast on two by
# one name. It gives up after 80 tries 15 s apart on an expired artifact and
# on a near-prefix name. That exact match is what keeps a re-run from an
# earlier attempt's artifact: another attempt's name never matches. sleep is
# stubbed, so the test takes seconds. Run by ci.yml's installer job.
set -Eeuo pipefail

here=$(cd "$(dirname "$0")" && pwd)
t=$(mktemp -d)
server=
trap '[[ -z $server ]] || kill "$server"; rm -rf "$t"' EXIT
fail() {
	printf 'FAIL  %s\n' "$*" >&2
	[[ ! -s $t/err ]] || cat "$t/err" >&2
	exit 1
}

api=$t/api/repos/o/r/actions
# listing <run> <file> <artifact json>... writes a run's artifact listing.
listing() {
	local IFS=,
	mkdir -p "$api/runs/$1"
	printf '{"artifacts": [%s]}\n' "${*:3}" >"$api/runs/$1/$2"
}
listing 1 artifacts '{"id": 7, "name": "vps-server-1-1-amd64", "expired": false}'
listing 2 artifacts '{"id": 8, "name": "vps-server-2-1-amd64", "expired": true}'
listing 3 artifacts '{"id": 9, "name": "vps-server-3-1-amd64", "expired": false}' \
	'{"id": 10, "name": "vps-server-3-1-amd64", "expired": false}'
# Run 4 lists nothing (404) until the stub's third sleep moves this in.
listing 4 later '{"id": 7, "name": "vps-server-4-1-amd64", "expired": false}'
# Every listed artifact can be downloaded, so only the name and expiry
# checks keep a wrong one out.
for id in 7 8 9 10; do
	mkdir -p "$api/artifacts/$id"
	printf 'the zip of artifact %s' "$id" >"$api/artifacts/$id/zip"
done

python3 -I - "$t/api" "$t/port" <<'PY' &
import functools, http.server, sys


class Stub(http.server.SimpleHTTPRequestHandler):
    def do_GET(self):
        if self.headers.get("Authorization") != "Bearer stub":
            return self.send_error(401)
        super().do_GET()

    def log_message(self, *args):
        pass


server = http.server.HTTPServer(("127.0.0.1", 0), functools.partial(Stub, directory=sys.argv[1]))
with open(sys.argv[2], "w") as f:
    f.write(str(server.server_address[1]))
server.serve_forever()
PY
server=$!
for _ in $(seq 1 50); do
	[[ ! -s $t/port ]] || break
	sleep 0.1
done
[[ -s $t/port ]] || fail "the stub API didn't start"

port=$(cat "$t/port")
export GITHUB_TOKEN=stub GITHUB_REPOSITORY=o/r GITHUB_API_URL=http://127.0.0.1:$port
# handoff.sh's sleep records how long it would have waited; with LATER set,
# its third call makes run LATER's artifact appear.
export SLEPT=$t/slept API=$api
sleep() {
	echo "$1" >>"$SLEPT"
	if [[ -n ${LATER:-} && $(wc -l <"$SLEPT") == 3 ]]; then
		mv "$API/runs/$LATER/later" "$API/runs/$LATER/artifacts"
	fi
}
export -f sleep
# handoff <run> <artifact> runs handoff.sh with its stderr in $t/err.
handoff() {
	rm -f "$SLEPT" "$t/work/got.zip"
	GITHUB_RUN_ID=$1 bash "$here/../handoff.sh" "$2" "$t/work/got.zip" 2>"$t/err"
}
slept() {
	if [[ -e $SLEPT ]]; then wc -l <"$SLEPT"; else echo 0; fi
}

# Into a directory that doesn't exist yet, as in the create jobs.
handoff 1 vps-server-1-1-amd64 || fail "didn't find vps-server-1-1-amd64"
cmp -s "$t/work/got.zip" "$api/artifacts/7/zip" || fail "saved something else than artifact 7"
[[ $(slept) == 0 ]] || fail "waited for an artifact that was there"
echo "PASS  finds the artifact by its name, sending the token, and saves it"

LATER=4 handoff 4 vps-server-4-1-amd64 || fail "didn't find the artifact that showed on the fourth try"
[[ $(slept) == 3 ]] || fail "waited $(slept) times, not 3"
echo "PASS  keeps asking through misses and finds the artifact on the fourth try"

! handoff 3 vps-server-3-1-amd64 || fail "took one of two artifacts by one name"
grep -q 'more than one artifact of this run is named vps-server-3-1-amd64' "$t/err" || fail "unclear refusal"
[[ $(slept) == 0 ]] || fail "waited before refusing two artifacts by one name"
echo "PASS  refuses two artifacts by one name at once"

for case in '2 vps-server-2-1-amd64 expired' '1 vps-server-1-1-amd6 near-prefix'; do
	read -r run name why <<<"$case"
	! handoff "$run" "$name" || fail "$why: took an artifact"
	grep -q "no artifact $name in this run after 20 minutes" "$t/err" || fail "$why: unclear timeout"
	[[ ! -e $t/work/got.zip ]] || fail "$why: saved a file"
	[[ $(sort -u "$SLEPT") == 15 && $(slept) == 80 ]] || fail "$why: didn't wait 80 times 15 s"
	echo "PASS  $why: gives up after 80 tries 15 s apart"
done
