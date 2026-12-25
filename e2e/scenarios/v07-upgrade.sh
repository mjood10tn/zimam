#!/usr/bin/env bash
# v0.7.0's upgrades, rollback and key rotation (plan Task 14), between the
# three builds of this tree that scripts/build-upgrades.sh makes (.1 signed
# by e2e-a carrying {a}; .2 signed by a carrying {a, b}; .3 signed by b
# carrying {b}, min_upgrade_from .2). On a fresh container after up.sh and
# build-upgrades.sh, LXD only (probes/upgrade.sh tampers with this host's
# release server):
#   1. install .1 with curl | bash, set it up in Chromium, provision
#      up-static and up-php through the socket;
#   2. with .2 the latest release, the server isn't offered it until
#      zimam.channel puts it on the pre-release channel (R10-D9), since every
#      e2e version is a pre-release; then the refusal probes (probes/upgrade.sh
#      signed): bad and unknown-key signatures, trailing data, an expired
#      manifest, a tampered tarball, a path for a version, a channel with a
#      bad signature;
#   3. up-php is set back below the security template version, its vhost
#      edited, and the panel upgrades the server to .2 (updates.spec.ts)
#      while a request loop runs against both sites: no request fails, the
#      agent, the panel and release.json move to .2, up-php is re-rendered
#      (R07-D12);
#   4. with .3 the latest, an upgrade whose health check fails (the panel's
#      HTTPS on 127.0.0.1 is blocked) swaps both back by itself: .2 stays,
#      release.json as it was;
#   5. the panel rolls back to .1 (updates.spec.ts); the floor stays .2,
#      and probes/upgrade.sh floor refuses a signed release below it;
#   6. key rotation: .1 (carrying only a) refuses .3 (signed by b), and
#      reaches .2 through .2's own channel, as `zimam-agent upgrade`;
#   7. automatic patches on, with a window starting now and a panel IP
#      allowlist that leaves out 127.0.0.1: maintenance moves .2 to .3 as
#      cli:root, and the health check still passes (GET /up from loopback
#      is exempt); the list is cleared afterwards;
#   8. the audit log has every upgrade and the rollback, and both sites
#      still answer.
# shellcheck source=../probes/lib.sh
source "$(dirname "$0")/../probes/lib.sh"
load_state
[[ $E2E_TARGET == lxd ]] || die "v07-upgrade.sh serves tampered releases from this host: LXD only"

agent=/usr/local/sbin/zimam-agent
releases=$E2E_WORK/releases
v1=0.7.0-e2e.1
v2=0.7.0-e2e.2
v3=0.7.0-e2e.3
for v in "$v1" "$v2" "$v3"; do
	[[ -f $releases/$v/manifest.json ]] || die "no release $v in $releases: run e2e/scripts/build-upgrades.sh first"
done

# publish <version> serves every release, with that one as the latest.
publish() {
	E2E_DIST=$releases/$1 E2E_RELEASES=$releases bash "$E2E_ROOT/e2e/scripts/serve-release.sh"
}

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

# release_state prints release.json's installed, previous and floor.
release_state() {
	in_c python3 -I -c '
import json
s = json.load(open("/var/lib/zimam/release.json"))
print(s["installed"]["version"], (s.get("previous") or {}).get("version", "-"), s["floor"])'
}

# expect_installed <when> <version> <previous> <floor> checks the agent,
# the panel's current release and release.json.
expect_installed() {
	local got current state
	got=$(in_c "$agent" version)
	current=$(in_c readlink /home/zimam/panel/current) || current=none
	state=$(release_state) || state=unreadable
	if [[ $got == "$2" && $current == "releases/$2" && $state == "$2 $3 $4" ]]; then
		pass "$1: the agent and the panel run $2; release.json says installed $2, previous $3, floor $4"
	else
		fail "$1: the agent runs $got, the panel's current is $current, release.json says '$state'; want $2, releases/$2, '$2 $3 $4'"
	fi
}

# 1. Release .1, set up, with two sites.
publish "$v1"
bash "$E2E_ROOT/e2e/scripts/install.sh" || die "FAIL install: the installer for $v1 exited $(cat "$E2E_WORK/install.status")"
last=$(tail -n 1 "$E2E_WORK/install.out")
[[ $last =~ $E2E_SETUP_LINK ]] || die "FAIL install: the installer's last line isn't a setup link: $(hide_setup_links "$last")"
printf '%s\n' "$last" >"$E2E_WORK/setup-link"
bash "$E2E_ROOT/e2e/scripts/browser.sh" --project setup || die "FAIL setup: the setup project failed on $v1"
lxc file push -q --mode 0755 "$E2E_WORK/bin/probeclient" "$E2E_CONTAINER$PROBECLIENT"
php=$(request system.status '{}' | python3 -I -c 'import json, sys; print(json.load(sys.stdin)["data"]["php"]["default"])')
[[ $php =~ ^[0-9]+\.[0-9]+$ ]] || die "FAIL sites: system.status names the default PHP '$php'"
run_job site.provision "{\"name\":\"up-static\",\"domain\":\"up-static.$E2E_DOMAIN\",\"type\":\"static\"}"
run_job site.provision "{\"name\":\"up-php\",\"domain\":\"up-php.$E2E_DOMAIN\",\"type\":\"php\",\"php_version\":\"$php\"}"
check_sites "on $v1"
expect_installed "installed" "$v1" - "$v1"
((failed == 0)) || die "FAIL: $v1 isn't ready for the upgrades"
first=$(audit_lines)

# 2. The release channel and the refusals, with .2 the latest.
publish "$v2"
# offered prints the versions zimam.updates offers.
offered() {
	request zimam.updates '{}' | python3 -I -c 'import json, sys; print(*(r["version"] for r in json.load(sys.stdin)["data"]["available"]))'
}
run_job zimam.refresh_updates '{}'
got=$(offered) || got=unreadable
if [[ -z $got ]]; then
	pass "channel: a server on the stable channel isn't offered the pre-release $v2"
else
	fail "channel: a server on the stable channel is offered '$got'"
fi
run_job zimam.channel '{"channel":"pre-release"}'
got=$(offered) || got=unreadable
if [[ $got == "$v2" ]]; then
	pass "channel: on the pre-release channel it is offered $v2"
else
	fail "channel: on the pre-release channel it is offered '$got', not $v2"
fi
bash "$E2E_ROOT/e2e/probes/upgrade.sh" signed || failed=1
expect_installed "after the refusals" "$v1" - "$v1"

# 3. The panel's upgrade to .2. up-php goes back below the security
# template version, with an edited vhost, so the new agent's repair must
# re-render it (R07-D12).
vhost=/etc/nginx/sites-available/zimam-up-php.conf
in_c python3 -I -c '
import json, sys
p = "/var/lib/zimam/sites/up-php.json"
s = json.load(open(p))
s["template_version"] = 3
json.dump(s, open(p, "w"), indent=2)'
in_c bash -c "echo '# e2e: edited before the upgrade' >>$vhost"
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
E2E_UPGRADE_FROM=$v1 E2E_UPGRADE_TO=$v2 bash "$E2E_ROOT/e2e/scripts/browser.sh" --project v07-upgrade || fail "upgrade: the v07-upgrade project failed"
kill "$looper"
wait "$looper" 2>/dev/null || true
bad=$(awk '$2 != 200' "$loop" | sort | uniq -c)
if [[ -s $loop && -z $bad ]]; then
	pass "upgrade: all $(wc -l <"$loop") requests to the sites during the upgrade answered 200"
else
	fail "upgrade: requests during the upgrade failed: ${bad:-none made}"
fi
expect_installed "upgrade" "$v2" "$v1" "$v2"
tv=$(in_c python3 -I -c 'import json; print(json.load(open("/var/lib/zimam/sites/up-php.json"))["template_version"])')
if [[ $tv -ge 4 ]] && ! in_c grep -q '^# e2e:' "$vhost"; then
	pass "upgrade: up-php was re-rendered from the security templates (template_version $tv)"
else
	fail "upgrade: up-php wasn't re-rendered: template_version $tv, vhost $(in_c tail -n 1 "$vhost")"
fi
check_sites "on $v2"

# 4. A failed health check swaps back by itself.
publish "$v3"
state_before=$(in_c sha256sum /var/lib/zimam/release.json)
in_c nft -f - <<'EOF'
table inet zimam_e2e {
	chain out {
		type filter hook output priority 0;
		oifname "lo" tcp dport 443 reject
	}
}
EOF
code=0
in_c "$agent" upgrade "$v3" >"$E2E_WORK/upgrade-health.out" 2>"$E2E_WORK/upgrade-health.err" || code=$?
in_c nft delete table inet zimam_e2e
if [[ $code != 0 ]] && grep -q 'upgrade step health' "$E2E_WORK/upgrade-health.err" &&
	[[ $(in_c sha256sum /var/lib/zimam/release.json) == "$state_before" ]]; then
	pass "failed health: zimam-agent upgrade $v3 exited $code at the health step and release.json is as it was"
else
	fail "failed health: exited $code; $(tail -n 5 "$E2E_WORK/upgrade-health.err")"
fi
expect_installed "failed health" "$v2" "$v1" "$v2"
code=$(curl -sS -m 10 -o /dev/null -w '%{http_code}' --cacert "$E2E_CA" --resolve "$E2E_PANEL:443:$CIP" "https://$E2E_PANEL/up") || code=none
if [[ $code == 200 ]]; then
	pass "failed health: the panel answers /up with 200 on $v2"
else
	fail "failed health: the panel's /up answered $code"
fi
check_sites "after the failed health check"

# 5. The panel's rollback to .1; the floor stays .2.
E2E_UPGRADE_FROM=$v1 E2E_UPGRADE_TO=$v2 bash "$E2E_ROOT/e2e/scripts/browser.sh" --project v07-rollback || fail "rollback: the v07-rollback project failed"
state=$(release_state) || state=unreadable
current=$(in_c readlink /home/zimam/panel/current) || current=none
if [[ $(in_c "$agent" version) == "$v1" && $current == "releases/$v1" && $state == "$v1 "*" $v2" ]]; then
	pass "rollback: the agent and the panel run $v1 again; release.json says '$state'"
else
	fail "rollback: the agent runs $(in_c "$agent" version), the panel's current is $current, release.json says '$state'"
fi
check_sites "after the rollback"
bash "$E2E_ROOT/e2e/probes/upgrade.sh" floor || failed=1

# 6. Key rotation: .1 knows only e2e-a, the latest channel and .3 are e2e-b's.
state_before=$(in_c sha256sum /var/lib/zimam/release.json)
code=0
in_c "$agent" upgrade "$v3" >"$E2E_WORK/upgrade-rotation.out" 2>"$E2E_WORK/upgrade-rotation.err" || code=$?
if [[ $code != 0 && $(in_c "$agent" version) == "$v1" && $(in_c sha256sum /var/lib/zimam/release.json) == "$state_before" ]]; then
	pass "rotation: $v1 refuses $v3, signed by a key it doesn't carry: $(tail -n 1 "$E2E_WORK/upgrade-rotation.err")"
else
	fail "rotation: zimam-agent upgrade $v3 on $v1 exited $code: $(tail -n 5 "$E2E_WORK/upgrade-rotation.err")"
fi
code=0
in_c "$agent" upgrade "$v2" >"$E2E_WORK/upgrade-bridge.out" 2>"$E2E_WORK/upgrade-bridge.err" || code=$?
if [[ $code == 0 ]] && grep -q "using release $v2's own channel" "$E2E_WORK/upgrade-bridge.err"; then
	pass "rotation: $v1 reaches the bridge $v2 through its own channel"
else
	fail "rotation: zimam-agent upgrade $v2 on $v1 exited $code: $(tail -n 5 "$E2E_WORK/upgrade-bridge.err")"
fi
expect_installed "the bridge" "$v2" "$v1" "$v2"

# 7. The automatic patch to .3, in a window that starts now.
# The panel's IP allowlist leaves out 127.0.0.1: the health check still passes
# (GET /up from loopback is exempt), so the upgrade must not be undone.
artisan tinker --execute 'app(App\Settings\PanelSettings::class)->setPanelIpAllowlist(["203.0.113.0/24"]);' >/dev/null || fail "auto patch: the allowlist wasn't set"
now=$(in_c date +%H:%M)
run_job zimam.auto_patch "{\"enabled\":true,\"window_start\":\"$now\",\"window_hours\":1}"
in_c systemctl start zimam-maintenance.service || fail "auto patch: maintenance failed"
job=$(in_c python3 -I -c 'import json; print(((json.load(open("/var/lib/zimam/auto-patch.json")).get("last") or {}).get("job") or ""))') || job=
if [[ -n $job ]]; then
	status=$(job_end "$job" 1500)
else
	status="no job started"
fi
if [[ $status == succeeded* ]]; then
	pass "auto patch: maintenance upgraded $v2 to $v3 in job $job"
else
	fail "auto patch: the automatic patch ended '$status'"
fi
expect_installed "auto patch" "$v3" "$v2" "$v3"
artisan tinker --execute 'app(App\Settings\PanelSettings::class)->setPanelIpAllowlist([]);' >/dev/null || fail "auto patch: the allowlist wasn't cleared"
check_sites "on $v3"

# 8. The audit log.
entries=$(audit_since "$first" | python3 -I -c '
import json, sys
seen = []
for line in sys.stdin:
    try:
        e = json.loads(line)
    except ValueError:
        continue
    if e.get("command", "").startswith("zimam.") and e.get("outcome") == "ok":
        seen.append("%s:%s" % (e["command"], e.get("actor")))
print(" ".join(sorted(set(seen))))')
# Every audited zimam.* command (R10-D6), and the automatic patch as cli:root.
mapfile -t want < <(python3 -I -c '
import json, sys
for command, d in json.load(open(sys.argv[1])).items():
    if command.startswith("zimam.") and d["audited"]:
        print(command + ":")' "$E2E_ROOT/e2e/probes/inventory.json")
want+=("zimam.upgrade:cli:root")
missing=()
for w in "${want[@]}"; do
	[[ " $entries" == *" $w"* ]] || missing+=("$w")
done
if ((${#missing[@]} == 0)); then
	pass "audit: every audited zimam command was audited: $entries"
else
	fail "audit: missing ${missing[*]} in: $entries"
fi
exit "$failed"
