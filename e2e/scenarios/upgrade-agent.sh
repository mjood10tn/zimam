#!/usr/bin/env bash
# The upgrade from the previous release across a key change, by the panel
# and by the CLI (v0.7.1 plan, R071-D5). The previous release is the real
# previous tag's code, rebuilt by build-previous.sh with
# E2E_PREVIOUS_ROTATE=1: signed by e2e, carrying {e2e, e2e-next}. This
# tree's is signed by e2e-next, carries {e2e-next}, extends the previous
# channel and has release/min-upgrade-from's min_upgrade_from, as the real
# rotation does (README.md). On a fresh container or server after up.sh,
# build-previous.sh and that build:
#   1. serve the previous release, install it with curl | bash, set it up
#      in Chromium, and provision up-static and up-php through the socket;
#      both answer 200;
#   2. serve this tree's release as the latest, the previous one under
#      download/v<previous>/; a request loop against both sites runs until
#      step 5 ends, and every answer must be 200;
#   3. the panel upgrades the server (updates.spec.ts): the agent and the
#      panel run the new release, release.json says installed new, previous
#      old, floor new, from this tree's manifest, which names e2e-next and
#      the file's min_upgrade_from;
#   4. the panel rolls back: the old release runs again, the floor stays;
#   5. zimam-agent upgrade <new>, as root, moves it forward again;
#   6. the audit log has zimam.upgrade by user:1 and by cli:root, and
#      zimam.rollback by user:1, all ok.
# No step rewrites a served file, so this runs on a VPS too.
# shellcheck source=../probes/lib.sh
source "$(dirname "$0")/../probes/lib.sh"
load_state

prev=$E2E_WORK/release-previous
agent=/usr/local/sbin/zimam-agent
manifest_field() {
	python3 -I -c 'import json, sys; print(json.load(open(sys.argv[1])).get(sys.argv[2]) or "")' "$1" "$2"
}
old=$(manifest_field "$prev/dist/manifest.json" version) || die "no previous release in $prev: run e2e/scripts/build-previous.sh first"
new=$(manifest_field "$E2E_WORK/dist/manifest.json" version) || die "no release in $E2E_WORK/dist: run e2e/scripts/build.sh first"
[[ -n $old && -n $new ]] || die "the releases name no version"
min=$(grep -Ev '^[[:space:]]*(#|$)' "$E2E_ROOT/release/min-upgrade-from" || true)
new_sha=sha256:$(sha256sum "$E2E_WORK/dist/manifest.json" | cut -d' ' -f1)
log "from $old to $new across a key change, min_upgrade_from '${min}'"

# This tree's release must be the key change, or the run proves nothing.
key_id=$(manifest_field "$E2E_WORK/dist/manifest.json" key_id)
prev_key=$(manifest_field "$prev/dist/manifest.json" key_id)
got_min=$(manifest_field "$E2E_WORK/dist/manifest.json" min_upgrade_from)
[[ $prev_key == e2e && $key_id == e2e-next ]] ||
	die "the previous release is signed by '$prev_key' and this one by '$key_id', not e2e and e2e-next: build them with E2E_PREVIOUS_ROTATE=1 (README.md)"
[[ $got_min == "$min" ]] || die "this release's min_upgrade_from is '$got_min', not release/min-upgrade-from's '$min'"
pass "releases: $old signed by e2e, $new signed by e2e-next with min_upgrade_from '${min}'"

# site_ok <name> succeeds when the site answers 200 with its placeholder,
# trying for up to 20 s (a reload can meet a worker shutting down).
site_ok() {
	local try
	for try in $(seq 10); do
		if curl -fsS -m 10 --resolve "$1.$E2E_DOMAIN:80:$CIP" "http://$1.$E2E_DOMAIN/" 2>/dev/null | grep -q "Zimam site $1 is ready."; then
			return 0
		fi
		((try < 10)) && sleep 2
	done
	return 1
}

check_sites() {
	local site
	for site in up-static up-php; do
		if site_ok "$site"; then
			pass "$1: $site answers 200 with its placeholder"
		else
			fail "$1: $site doesn't answer with its placeholder"
		fi
	done
}

# release_state prints release.json's installed version, previous version,
# floor and installed manifest_sha256.
release_state() {
	in_c python3 -I -c '
import json
s = json.load(open("/var/lib/zimam/release.json"))
i = s["installed"]
print(i["version"], (s.get("previous") or {}).get("version", "-"), s["floor"], i.get("manifest_sha256") or "-")'
}

# expect_new <when> checks the agent, the panel's current release and
# release.json after a move to this tree's release: installed new from its
# manifest, previous old, floor new.
expect_new() {
	local got current state want="$new $old $new $new_sha"
	got=$(in_c "$agent" version)
	current=$(in_c readlink /home/zimam/panel/current) || current=none
	state=$(release_state) || state=unreadable
	if [[ $got == "$new" && $current == "releases/$new" && $state == "$want" ]]; then
		pass "$1: the agent and the panel run $new; release.json says installed $new from this tree's manifest, previous $old, floor $new"
	else
		fail "$1: the agent runs $got, the panel's current is $current, release.json says '$state'; want $new, releases/$new, '$want'"
	fi
}

# 1. The previous release, set up, with two sites.
E2E_DIST=$prev/dist bash "$E2E_ROOT/e2e/scripts/serve-release.sh"
bash "$E2E_ROOT/e2e/scripts/install.sh" || die "FAIL install: the installer for $old exited $(cat "$E2E_WORK/install.status")"
last=$(tail -n 1 "$E2E_WORK/install.out")
[[ $last =~ $E2E_SETUP_LINK ]] || die "FAIL install: the installer's last line isn't a setup link: $(hide_setup_links "$last")"
printf '%s\n' "$last" >"$E2E_WORK/setup-link"
installed=$(in_c "$agent" version)
[[ $installed == "$old" ]] || die "FAIL install: the installed agent reports $installed, not $old"
bash "$E2E_ROOT/e2e/scripts/browser.sh" --project setup || die "FAIL setup: the setup project failed on $old"
lxc file push -q --mode 0755 "$E2E_WORK/bin/probeclient" "$E2E_CONTAINER$PROBECLIENT"
php=$(request system.status '{}' | python3 -I -c 'import json, sys; print(json.load(sys.stdin)["data"]["php"]["default"])')
[[ $php =~ ^[0-9]+\.[0-9]+$ ]] || die "FAIL sites: system.status names the default PHP '$php'"
run_job site.provision "{\"name\":\"up-static\",\"domain\":\"up-static.$E2E_DOMAIN\",\"type\":\"static\"}"
run_job site.provision "{\"name\":\"up-php\",\"domain\":\"up-php.$E2E_DOMAIN\",\"type\":\"php\",\"php_version\":\"$php\"}"
check_sites "on $old"
((failed == 0)) || die "FAIL: $old isn't ready for the upgrade"
pass "install: $old installed, set up, with up-static and up-php"
first=$(audit_lines)

# 2. This tree's release is the latest; the previous one stays served.
E2E_RELEASES=$prev bash "$E2E_ROOT/e2e/scripts/serve-release.sh"
loop=$E2E_WORK/request-loop.txt
: >"$loop"
(
	while :; do
		for site in up-static up-php; do
			printf '%s %s\n' "$site" "$(curl -sS -m 5 -o /dev/null -w '%{http_code}' --resolve "$site.$E2E_DOMAIN:80:$CIP" "http://$site.$E2E_DOMAIN/" 2>/dev/null || echo none)" >>"$loop"
		done
		sleep 0.5
	done
) &
looper=$!
stop_loop() {
	kill "$looper" 2>/dev/null || true
	wait "$looper" 2>/dev/null || true
}
trap stop_loop EXIT

# This build's version is a pre-release, which a server from v1.0.0 on is
# offered only on the pre-release channel (R10-D9); 0.9.x offers any version.
[[ $old == 0.9.* ]] || run_job zimam.channel '{"channel":"pre-release"}'

# 3. The panel's upgrade, across the key change.
E2E_UPGRADE_FROM=$old E2E_UPGRADE_TO=$new bash "$E2E_ROOT/e2e/scripts/browser.sh" --project v07-upgrade || fail "upgrade: the v07-upgrade project failed"
expect_new "panel upgrade"
check_sites "on $new"

# 4. The panel's rollback; the floor stays.
E2E_UPGRADE_FROM=$old E2E_UPGRADE_TO=$new bash "$E2E_ROOT/e2e/scripts/browser.sh" --project v07-rollback || fail "rollback: the v07-rollback project failed"
state=$(release_state) || state=unreadable
current=$(in_c readlink /home/zimam/panel/current) || current=none
if [[ $(in_c "$agent" version) == "$old" && $current == "releases/$old" && $state == "$old "*" $new "* ]]; then
	pass "rollback: the agent and the panel run $old again; release.json says '${state% *}'"
else
	fail "rollback: the agent runs $(in_c "$agent" version), the panel's current is $current, release.json says '$state'"
fi
check_sites "after the rollback"

# 5. zimam-agent upgrade, as root, on the old agent that carries both keys.
code=0
in_c "$agent" upgrade "$new" >"$E2E_WORK/upgrade-cli.out" 2>"$E2E_WORK/upgrade-cli.err" || code=$?
if [[ $code == 0 ]]; then
	pass "cli upgrade: zimam-agent upgrade $new on $old exited 0"
else
	fail "cli upgrade: zimam-agent upgrade $new on $old exited $code: $(tail -n 5 "$E2E_WORK/upgrade-cli.err")"
fi
expect_new "cli upgrade"
check_sites "after the cli upgrade"

stop_loop
trap - EXIT
bad=$(awk '$2 != 200' "$loop" | sort | uniq -c)
if [[ -s $loop && -z $bad ]]; then
	pass "requests: all $(wc -l <"$loop") requests to the sites from the first upgrade to the last answered 200"
else
	fail "requests: some requests to the sites failed: ${bad:-none made}"
fi

# 6. The audit log.
entries=$(audit_since "$first" | python3 -I -c '
import json, sys
seen = []
for line in sys.stdin:
    try:
        e = json.loads(line)
    except ValueError:
        continue
    if e.get("command") in ("zimam.upgrade", "zimam.rollback") and e.get("outcome") == "ok":
        seen.append("%s:%s" % (e["command"], e.get("actor")))
print(" ".join(sorted(set(seen))))')
missing=()
for want in zimam.upgrade:user:1 zimam.upgrade:cli:root zimam.rollback:user:1; do
	[[ " $entries " == *" $want "* ]] || missing+=("$want")
done
if ((${#missing[@]} == 0)); then
	pass "audit: the upgrades and the rollback were audited: $entries"
else
	fail "audit: missing ${missing[*]} in: $entries"
fi
exit "$failed"
