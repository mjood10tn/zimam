#!/usr/bin/env bash
# shellcheck disable=SC2329 # the tamper steps run through tamper "$@"
# The upgrade's refusals (v0.7.0 plan, Task 14; R07-D1, D5, D6, D7): each
# attempt goes to the real agent as a zimam.upgrade job from zimam, as the
# panel would send it, against a release the probe tampers with on the
# release server, and must fail and change nothing: an fs-hash.sh snapshot
# plus release.json, the agent's binary and the panel's current release
# before and after. scenarios/v07-upgrade.sh runs it, LXD only (the release
# server is this host's $E2E_WORK/www), with build-upgrades.sh's releases
# and keys:
#   signed  on a server running .1 on the pre-release channel (R10-D9),
#           with .2 the latest release: a manifest
#           with another manifest's signature, one signed by a key the
#           agent doesn't carry (e2e-c), one with data after its JSON
#           object, an expired one, and a tampered panel tarball are
#           refused; a version like ../0.1.0 is refused before any job; a
#           channel with a bad signature is ignored by zimam.refresh_updates
#           (the cached channel stays as it was);
#   floor   on a server rolled back to .1, whose floor is .2: a signed
#           release between the two (0.7.0-e2e.1.1, .1's artifacts, in a
#           signed channel) is refused as below the floor.
# Every tampered file is put back afterwards, and zimam-maintenance.timer,
# stopped for the run so a timer run can't change a snapshot between its
# two halves, is started again when the probe ends, however it ends (unless
# it was already stopped).
# shellcheck source=lib.sh
source "$(dirname "$0")/lib.sh"
load_state
[[ $E2E_TARGET == lxd ]] || die "probes/upgrade.sh tampers with the release server on this host: LXD only"

www=$E2E_WORK/www
keys=$E2E_WORK/upgrade-keys
releases=$E2E_WORK/releases
v1=0.7.0-e2e.1
v2=0.7.0-e2e.2
tool=$E2E_WORK/bin/release
[[ -x $tool ]] || (cd "$E2E_ROOT/agent" && go build -o "$tool" ./tools/release)
lxc file push -q --mode 0755 "$E2E_ROOT/e2e/scripts/fs-hash.sh" "$E2E_CONTAINER/usr/local/bin/zimam-fs-hash"

# One EXIT trap for the whole probe, since a second trap replaces the first:
# the case's own undo (put the tampered release server files back, below),
# then the timer. The timer is only started again when this probe stopped
# it; a timer that was stopped before stays stopped.
undo=
timer_was_active=
cleanup() {
	local status=$?
	trap - EXIT
	if [[ -n $undo ]]; then
		"$undo" || {
			echo "e2e: the probe's undo step failed" >&2
			((status)) || status=1
		}
	fi
	if [[ -n $timer_was_active ]]; then
		in_c systemctl start zimam-maintenance.timer || {
			echo "e2e: zimam-maintenance.timer wasn't started again" >&2
			((status)) || status=1
		}
	fi
	exit "$status"
}
trap cleanup EXIT

# A timer run mustn't change files between a snapshot and its twin. Stop the
# timer before the first snapshot, then wait (60 s at most) for a run under
# way: stopping the timer doesn't stop the service it started.
if in_c systemctl is-active --quiet zimam-maintenance.timer; then timer_was_active=1; fi
in_c systemctl stop zimam-maintenance.timer
end=$((SECONDS + 60))
while :; do
	state=$(in_c systemctl show -p ActiveState --value zimam-maintenance.service) || die "can't read zimam-maintenance.service's state"
	[[ $state == @(activating|active|deactivating) ]] || break
	((SECONDS < end)) || die "zimam-maintenance.service was still running after 60 s"
	sleep 2
done

# snapshot prints what a refused upgrade must leave as it was.
snapshot() {
	in_c zimam-fs-hash
	in_c sha256sum /var/lib/zimam/release.json /usr/local/sbin/zimam-agent
	in_c readlink /home/zimam/panel/current
	in_c ls -A /var/lib/zimam/downloads
}

# refused <name> <version> <message> submits zimam.upgrade to the version
# and expects the job to fail with a message matching the regex, leaving
# the snapshot unchanged.
refused() {
	local name=$1 version=$2 want=$3 job status
	snapshot >"$E2E_WORK/up-before.txt"
	if job=$(submit zimam.upgrade "{\"version\":\"$version\"}"); then
		status=$(job_end "$job" 300)
	else
		status="not accepted"
	fi
	snapshot >"$E2E_WORK/up-after.txt"
	if [[ $status == failed* && $status =~ $want ]]; then
		pass "$name: the upgrade to $version failed: ${status#failed }"
	else
		fail "$name: the upgrade to $version ended '$status', want failed with /$want/"
	fi
	if diff -u "$E2E_WORK/up-before.txt" "$E2E_WORK/up-after.txt" >"$E2E_WORK/up-diff.txt"; then
		pass "$name: nothing changed"
	else
		fail "$name: the refused upgrade changed files: $(head -n 40 "$E2E_WORK/up-diff.txt")"
	fi
}

# tamper <version> runs the rest of the line on a copy of the release's
# served directory, then puts the release back.
tamper() {
	local dir=$www/download/v$1
	shift
	rm -rf "$dir.orig" && cp -a "$dir" "$dir.orig"
	"$@" "$dir"
	refused "$name" "$version" "$want"
	rm -rf "$dir" && mv "$dir.orig" "$dir"
}

# edit_manifest <python statement on m> <key> <dir> rewrites the manifest
# and signs it with the key; extra=<bytes> appends bytes after the JSON.
edit_manifest() {
	python3 -I -c '
import json, sys
path, stmt = sys.argv[1], sys.argv[2]
m = json.load(open(path))
exec(stmt)
open(path, "w").write(json.dumps(m, indent=2) + "\n" + sys.argv[3])' "$3/manifest.json" "$1" "${extra:-}"
	"$tool" sign -key "$keys/$2/release-key" "$3/manifest.json" >/dev/null
}

other_signature() { cp "$releases/$v1/manifest.json.sig" "$1/manifest.json.sig"; }
unknown_key() { edit_manifest 'm["key_id"] = "e2e-c"' c "$1"; }
trailing() { extra='{}' edit_manifest 'pass' a "$1"; }
expired() { edit_manifest 'm["expires"] = "2026-01-01T00:00:00Z"' a "$1"; }
tampered_panel() { printf 'tampered' >>"$1/zimam-panel-$v2.tar.gz"; }

case ${1:-} in
signed)
	[[ $(in_c /usr/local/sbin/zimam-agent version) == "$v1" ]] || die "probes/upgrade.sh signed runs on $v1"
	version=$v2
	name="another manifest's signature" want="signature is not valid" tamper "$v2" other_signature
	name="a key the agent doesn't carry" want="signature is not valid" tamper "$v2" unknown_key
	name="data after the manifest" want="data after the JSON object" tamper "$v2" trailing
	name="an expired manifest" want="has expired" tamper "$v2" expired
	name="a tampered panel tarball" want="does not match the signed manifest" tamper "$v2" tampered_panel
	probe "a version with a path in it" validation_failed \
		"{$env_ok,\"command\":\"zimam.upgrade\",\"params\":{\"version\":\"../0.1.0\"}}" version

	# A channel with a bad signature: the refresh fails and the cached
	# channel stays (the cache records the failed attempt and its error, so
	# only its channel and checked_at are compared). A good refresh first, so
	# there is a cached channel.
	run_job zimam.refresh_updates '{}'
	cached() {
		in_c python3 -I -c 'import json; c = json.load(open("/var/lib/zimam/channel.json")); print(json.dumps([c.get("channel"), c.get("checked_at")], sort_keys=True))' | sha256sum
	}
	sig=$www/download/pre-release/channel.json.sig
	cp "$sig" "$sig.orig"
	undo_sig() { mv "$sig.orig" "$sig"; }
	undo=undo_sig
	cp "$releases/$v1/channel.json.sig" "$sig"
	before=$(cached)
	job=$(submit zimam.refresh_updates '{}') && status=$(job_end "$job" 300) || status="not accepted"
	after=$(cached)
	mv "$sig.orig" "$sig"
	undo=
	if [[ $status == failed* && $before == "$after" ]]; then
		pass "a channel with a bad signature: the refresh failed (${status#failed }) and the cached channel stayed"
	else
		fail "a channel with a bad signature: the refresh ended '$status'; the cached channel was $before, now $after"
	fi
	;;
floor)
	[[ $(in_c /usr/local/sbin/zimam-agent version) == "$v1" ]] || die "probes/upgrade.sh floor runs on $v1"
	floor=$(in_c python3 -I -c 'import json; print(json.load(open("/var/lib/zimam/release.json"))["floor"])')
	[[ $floor == "$v2" ]] || die "probes/upgrade.sh floor needs the floor at $v2, not $floor"
	# 0.7.0-e2e.1.1 sorts between .1 and .2: .1's artifacts under its name,
	# in a channel extending .1's, both signed by e2e-a.
	between=0.7.0-e2e.1.1
	dir=$www/download/v$between
	rm -rf "$dir" && cp -a "$releases/$v1" "$dir"
	mv "$dir/zimam-panel-$v1.tar.gz" "$dir/zimam-panel-$between.tar.gz"
	edit_manifest "m[\"version\"] = \"$between\"; m[\"artifacts\"][\"zimam-panel-$between.tar.gz\"] = m[\"artifacts\"].pop(\"zimam-panel-$v1.tar.gz\")" a "$dir"
	"$tool" channel -keys "$keys/set1" -previous "$releases/$v1/channel.json" -manifest "$dir/manifest.json" -out "$dir/channel.json" >/dev/null
	"$tool" sign -key "$keys/a/release-key" "$dir/channel.json" >/dev/null
	latest=$www/download/pre-release
	rm -rf "$latest.orig" && cp -a "$latest" "$latest.orig"
	undo_latest() { rm -rf "$latest" "$dir" && mv "$latest.orig" "$latest"; }
	undo=undo_latest
	cp "$dir/channel.json" "$dir/channel.json.sig" "$latest/"
	refused "a release below the floor" "$between" "older than"
	rm -rf "$latest" "$dir" && mv "$latest.orig" "$latest"
	undo=
	;;
*)
	die "usage: probes/upgrade.sh signed|floor"
	;;
esac
exit "$failed"
