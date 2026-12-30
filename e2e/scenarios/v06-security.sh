#!/usr/bin/env bash
# v0.6.0's server security, through the socket as zimam (probeclient). In
# order:
#   1. automatic security updates off: the automatic_security_updates check
#      warns; on again: it passes; the drop-ins apt-config reads say so;
#   2. Install updates now (security), while apt's lists lock is held for
#      15 s: the job waits, the result names what was upgraded, and
#      security_pending_after is a count;
#   3. a reboot scheduled 30 minutes ahead shows in system.status, and
#      system.reboot.cancel removes it;
#   4. fail2ban: every jail on; five failed panel sign-ins from a TEST-NET
#      address (journal lines as the panel's user writes them) ban it in the
#      zimam-panel jail, and the same lines from another user ban nobody;
#      fail2ban.unban lifts the ban; an SSH ban covers every port but 80 and
#      443; a site made now, with password protection, bans an address after
#      12 wrong passwords in zimam-site-auth, not after 12 visits without
#      one, after two other new sites were destroyed (their logs leave the
#      jail), and an earlier ban in that jail stays; jails as an earlier
#      release wrote them are renewed by a repair, with their settings;
#   5. Cloudflare mode: zimam-realip.conf passes nginx -t; a request with a
#      forged CF-Connecting-IP from an address outside Cloudflare's ranges
#      is logged with its real peer; the jails ignore Cloudflare's ranges; off
#      removes the file and the ranges; then ssh.status answers sshd's own
#      values, as sshd -T prints them, and names a drop-in with a Match
#      block and an ssh.socket drop-in with a port;
#   6. only where UFW is active (the VM and the VPS run): a firewall rule
#      for 8181 is kept and a listener there answers; one not kept is gone
#      after 120 s; SSH moves to 2223 alongside 22 and is kept after a login
#      on 2223; with a ListenAddress line that sets the ports, a move to
#      another port is refused and changes nothing, and the pinned ports are
#      saved, kept and open; change.confirm of a made-up id is not_found.
# Containers run with --skip-firewall, so part 6 says SKIP there.
# shellcheck source=../probes/lib.sh
source "$(dirname "$0")/../probes/lib.sh"
load_state

# grep reads all its input here (no -q): under pipefail, an early exit would
# kill the command before it with SIGPIPE and fail the check.
py() { python3 -I -c "$1" "${@:2}"; }

data() {
	local reply
	reply=$(request "$1" "$2")
	py 'import json, sys; r = json.load(sys.stdin); assert r["type"] == "result", r; print(json.dumps(r["data"]))' <<<"$reply" ||
		die "FAIL $1 answered: ${reply:0:300}"
}

# job <command> <params> [seconds] runs a job, dies unless it succeeds, and prints its result.
job() {
	local id status
	id=$(submit "$1" "$2") || die "FAIL $1 wasn't accepted"
	status=$(job_end "$id" "${3:-600}")
	job_ok "$status" "$id" "FAIL $1 ended $status"
	request job.status "{\"job\":\"$id\"}" | py 'import json, sys; print(json.dumps(json.load(sys.stdin)["data"]["result"]))'
}

# check_status <check> prints the server check's status.
check_status() {
	job security.check '{"scope":"server"}' |
		py 'import json, sys; print(next(f["status"] for f in json.load(sys.stdin)["findings"] if f["check"] == sys.argv[1]))' "$1"
}

lxc file push -q --mode 0755 "$E2E_WORK/bin/probeclient" "$E2E_CONTAINER$PROBECLIENT"

# 1. Automatic security updates.
job updates.auto '{"enabled":false,"auto_reboot":false}' >/dev/null
[[ $(check_status automatic_security_updates) == warn ]] || die "FAIL automatic_security_updates doesn't warn with updates off"
pass "automatic_security_updates warns with updates off"
job updates.auto '{"enabled":true,"auto_reboot":true,"reboot_time":"04:30"}' >/dev/null
in_c apt-config dump | grep -xe 'Unattended-Upgrade::Automatic-Reboot-Time "04:30";' >/dev/null || die "FAIL apt-config doesn't read the reboot time"
job updates.auto '{"enabled":true,"auto_reboot":false}' >/dev/null
[[ $(check_status automatic_security_updates) == pass ]] || die "FAIL automatic_security_updates doesn't pass with updates on"
in_c apt-config dump | grep -xe 'APT::Periodic::Unattended-Upgrade "1";' >/dev/null || die "FAIL apt-config doesn't read updates as on"
pass "updates.auto turns automatic updates off and on, as apt-config reads them"

# 2. Install updates now, while another program holds apt's lists lock for 15 s
# (as apt-daily does): apt-get update doesn't wait for it, so the agent must.
held=$(mktemp)
in_c python3 -I -c '
import fcntl, time
f = open("/var/lib/apt/lists/lock", "a")
fcntl.lockf(f, fcntl.LOCK_EX)
print("held", flush=True)
time.sleep(15)
' </dev/null >"$held" &
holder=$!
end=$((SECONDS + 60))
until grep -x held "$held" >/dev/null; do
	if ((SECONDS >= end)) || ! kill -0 "$holder" 2>/dev/null; then die "FAIL apt's lists lock couldn't be held"; fi
	sleep 0.2
done
result=$(job updates.install '{"scope":"security"}' 3600)
wait "$holder" || die "FAIL the holder of apt's lists lock failed"
rm -f "$held"
in_c grep -r 'using the package lists' /var/log/zimam/jobs >/dev/null || die "FAIL updates.install didn't wait for apt's lists lock"
py 'import json, sys; r = json.loads(sys.argv[1]); assert r["scope"] == "security" and isinstance(r["upgraded"], list) and isinstance(r["security_pending_after"], int), r' "$result" ||
	die "FAIL updates.install answered $result"
pass "updates.install (security) waited for the lists lock and upgraded $(py 'import json, sys; print(len(json.loads(sys.argv[1])["upgraded"]))' "$result") packages; security updates left: $(py 'import json, sys; print(json.loads(sys.argv[1])["security_pending_after"])' "$result")"

# 3. A scheduled reboot, seen and cancelled.
at=$(in_c date -d '+30 minutes' +%H:%M)
job system.reboot "{\"at\":\"$at\"}" >/dev/null
data system.status '{}' | py 'import json, sys; assert json.load(sys.stdin).get("reboot_scheduled")' || die "FAIL system.status shows no scheduled reboot"
job system.reboot.cancel '{}' | py 'import json, sys; assert json.load(sys.stdin)["cancelled"]' || die "FAIL system.reboot.cancel cancelled nothing"
data system.status '{}' | py 'import json, sys; assert "reboot_scheduled" not in json.load(sys.stdin)' || die "FAIL the reboot is still scheduled"
pass "a reboot at $at shows in system.status and is cancelled"

# 4. fail2ban.
jails='[{"name":"sshd","enabled":true,"max_retry":5,"find_time":600,"ban_time":3600},{"name":"zimam-panel","enabled":true,"max_retry":5,"find_time":600,"ban_time":3600},{"name":"zimam-site-auth","enabled":true,"max_retry":10,"find_time":600,"ban_time":600}]'
job fail2ban.config "{\"jails\":$jails,\"ignore\":[]}" 900 >/dev/null
banned=192.0.2.77
forged=192.0.2.76
for _ in 1 2 3 4 5 6; do
	# Any user can log under the panel's name. Only its own user's lines count.
	in_c logger -t zimam-panel-auth "auth failure from $forged kind=password"
	in_c runuser -u nobody -- logger -t zimam-panel-auth "auth failure from $forged kind=password"
	in_c runuser -u zimam -- logger -t zimam-panel-auth "auth failure from $banned kind=password"
done
bans() { data fail2ban.status '{}' | py 'import json, sys; print(" ".join(b["address"] for j in json.load(sys.stdin)["jails"] if j["name"] == "zimam-panel" for b in j["banned"]))'; }
end=$((SECONDS + 60))
until [[ " $(bans) " == *" $banned "* ]]; do
	((SECONDS < end)) || die "FAIL $banned isn't banned after six failed sign-ins: $(bans)"
	sleep 3
done
[[ " $(bans) " != *" $forged "* ]] || die "FAIL lines that root and nobody logged under the panel's name ban $forged"
pass "six failed panel sign-ins ban $banned in zimam-panel, and other users' lines ban nobody"
job fail2ban.unban "{\"jail\":\"zimam-panel\",\"address\":\"$banned\"}" | py 'import json, sys; assert json.load(sys.stdin)["unbanned"]' || die "FAIL fail2ban.unban unbanned nothing"
[[ " $(bans) " != *" $banned "* ]] || die "FAIL $banned is still banned"
pass "fail2ban.unban lifts the ban"

in_c fail2ban-client set sshd banip "$banned" >/dev/null
in_c nft list ruleset | grep -e 'dport { 1-79, 81-442, 444-65535 }' >/dev/null || die "FAIL an SSH ban doesn't cover every port but 80 and 443: $(in_c nft list ruleset)"
job fail2ban.unban "{\"jail\":\"sshd\",\"address\":\"$banned\"}" >/dev/null
pass "an SSH ban covers every port but 80 and 443"

# Sites made after the jail loaded are watched at once, a destroyed site's
# log leaves the jail, and bans from before stay. The jail's logpath glob is
# read only when it loads, so without the agent's sync a new site's
# failures would never count; and fail2ban's polling backend counts every
# check of a deleted watched log as an error, so two destroyed sites with no
# log traffic put the jail idle (it reads no log until a reload).
earlier=192.0.2.78
site=f2bauth
gone1=f2bgone1
gone2=f2bgone2
in_c fail2ban-client set zimam-site-auth banip "$earlier" >/dev/null
site_bans() { data fail2ban.status '{}' | py 'import json, sys; print(" ".join(b["address"] for j in json.load(sys.stdin)["jails"] if j["name"] == "zimam-site-auth" for b in j["banned"]))'; }
[[ " $(site_bans) " == *" $earlier "* ]] || die "FAIL $earlier isn't banned in zimam-site-auth: $(site_bans)"
for name in "$site" "$gone1" "$gone2"; do
	job site.provision "{\"name\":\"$name\",\"domain\":\"$name.$E2E_DOMAIN\",\"type\":\"static\"}" >/dev/null
done
watched=$(in_c fail2ban-client get zimam-site-auth logpath)
for name in "$site" "$gone1" "$gone2"; do
	[[ $watched == *"/sites/$name/auth-failures.log"* ]] || die "FAIL the jail doesn't watch $name's log: $watched"
done
hash=$(php -r 'echo password_hash("not-guessed", PASSWORD_BCRYPT, ["cost" => 10]);')
job site.security "{\"name\":\"$site\",\"force_https\":false,\"hsts\":{\"max_age\":null,\"include_subdomains\":false},\"headers_preset\":false,\"block_risky_functions\":false,\"restrict_to_site_folder\":false,\"ip_allow\":[],\"ip_deny\":[],\"password_protection\":{\"enabled\":true,\"users\":[{\"username\":\"e2e\",\"password_hash\":\"$hash\"}]}}" >/dev/null
# Two watched sites destroyed one after the other; the jail must stop watching their logs.
job site.destroy "{\"name\":\"$gone1\"}" >/dev/null
job site.destroy "{\"name\":\"$gone2\"}" >/dev/null
watched=$(in_c fail2ban-client get zimam-site-auth logpath)
[[ $watched != *error.log* ]] || die "FAIL the jail reads an error.log: $watched"
[[ $watched != *"/sites/$gone1/"* && $watched != *"/sites/$gone2/"* ]] || die "FAIL a destroyed site's log is still in the jail: $watched"
# Not banned yet, so a rerun can't pass on an old ban.
job fail2ban.unban "{\"jail\":\"zimam-site-auth\",\"address\":\"$CLIENT\"}" >/dev/null
failures=/var/log/zimam/sites/$site/auth-failures.log
for _ in $(seq 12); do
	curl -s -o /dev/null --max-time 5 -H "Host: $site.$E2E_DOMAIN" "http://$CIP/" || true
done
[[ $(in_c cat "$failures") == "" ]] || die "FAIL visits without a password count as wrong ones: $(in_c cat "$failures")"
for _ in $(seq 12); do
	curl -s -o /dev/null --max-time 5 -u e2e:wrong -H "Host: $site.$E2E_DOMAIN" "http://$CIP/" || true
done
end=$((SECONDS + 60))
until [[ " $(site_bans) " == *" $CLIENT "* ]]; do
	((SECONDS < end)) || die "FAIL $CLIENT isn't banned after 12 wrong passwords on $site: $(site_bans) $(in_c cat "$failures")"
	sleep 3
done
[[ " $(site_bans) " == *" $earlier "* ]] || die "FAIL the earlier ban of $earlier is gone: $(site_bans)"
pass "12 wrong passwords on the new site $site, not 12 visits without one, ban $CLIENT in zimam-site-auth after two sites were destroyed, and the earlier ban stays"
for addr in "$CLIENT" "$earlier"; do
	job fail2ban.unban "{\"jail\":\"zimam-site-auth\",\"address\":\"$addr\"}" >/dev/null
done

# The jails as a release before v0.9.2 wrote them, with a value of the
# owner's: an upgrade's repair renews them and keeps the value.
in_c sed -i -e '/^port = 1:/d' -e '/^journalmatch = /d' -e 's/^filter = zimam-site-auth$/filter = nginx-http-auth/' \
	-e 's|^logpath = .*|logpath = /var/log/nginx/error.log|' -e 's|/auth-failures.log|/error.log|' -e 's/^maxretry = 10$/maxretry = 50/' \
	/etc/fail2ban/jail.d/zimam.local
in_c fail2ban-client reload >/dev/null
[[ $(in_c fail2ban-client get zimam-site-auth logpath) == */var/log/nginx/error.log* ]] || die "FAIL the earlier jails aren't loaded, so the next check tests nothing"
in_c zimam-agent bootstrap --repair >/dev/null || die "FAIL the repair failed"
watched=$(in_c fail2ban-client get zimam-site-auth logpath)
[[ $watched != *error.log* && $watched == *"/sites/$site/auth-failures.log"* ]] || die "FAIL the repair left the earlier jail: $watched"
[[ $(in_c fail2ban-client get zimam-site-auth maxretry) == 50 ]] || die "FAIL the repair lost the owner's setting"
pass "a repair renews jails an earlier release wrote, and keeps their settings"
job site.destroy "{\"name\":\"$site\"}" >/dev/null

# 5. Cloudflare mode.
job cloudflare.mode '{"enabled":true,"restrict_origin":false}' >/dev/null
in_c test -f /etc/nginx/conf.d/zimam-realip.conf || die "FAIL no zimam-realip.conf"
in_c nginx -t 2>/dev/null || die "FAIL nginx -t fails in Cloudflare mode"
log=/var/log/zimam/sites/php84/access.log
mark=v06-$RANDOM$RANDOM
in_c curl -s -o /dev/null -H "Host: php84.$E2E_DOMAIN" -H 'CF-Connecting-IP: 9.9.9.9' "http://127.0.0.1/$mark" || true
sleep 1
line=$(in_c grep "$mark" "$log" | tail -1)
[[ $line == 127.0.0.1* ]] || die "FAIL a forged CF-Connecting-IP from outside Cloudflare was logged as: $line"
pass "a forged CF-Connecting-IP from outside Cloudflare's ranges keeps the real peer"
for jail in sshd zimam-panel zimam-site-auth; do
	[[ $(in_c fail2ban-client get "$jail" ignoreip) == *173.245.48.0/20* ]] || die "FAIL $jail may ban Cloudflare's own addresses in Cloudflare mode"
done
pass "no jail bans Cloudflare's own addresses in Cloudflare mode"
job cloudflare.mode '{"enabled":false,"restrict_origin":false}' >/dev/null
! in_c test -e /etc/nginx/conf.d/zimam-realip.conf || die "FAIL zimam-realip.conf is still there"
[[ $(in_c fail2ban-client get sshd ignoreip) != *173.245.48.0/20* ]] || die "FAIL the jails still ignore Cloudflare's ranges with the mode off"
pass "Cloudflare mode off removes zimam-realip.conf, and its ranges from the jails"

# What the SSH form starts from. sshd -T refuses to run without /run/sshd,
# which goes when ssh.service stops.
match=/etc/ssh/sshd_config.d/99-e2e-match.conf socket=/etc/systemd/system/ssh.socket.d
in_c sh -c "printf 'match user nobody\\n' >$match; mkdir -p $socket; printf '[Socket]\\nListenStream=2226\\n' >$socket/e2e.conf"
live=$(in_c sh -c 'mkdir -p /run/sshd && sshd -T')
data ssh.status '{}' | py '
import json, sys
got, lines = json.load(sys.stdin), [l.split() for l in sys.argv[1].splitlines()]
live = {l[0]: l[1] for l in lines if len(l) > 1}
want = {
    "password_auth": live["passwordauthentication"] == "yes",
    "root_login": live["permitrootlogin"].replace("without-password", "prohibit-password"),
    "ports": sorted({int(l[1].rsplit(":", 1)[1]) for l in lines if l[0] == "listenaddress"}),
    "max_auth_tries": int(live["maxauthtries"]),
    "login_grace_seconds": int(live["logingracetime"]),
    "match_files": [sys.argv[2]],
    "socket_files": [sys.argv[3]],
}
got["ports"].sort()
assert got == want, (got, want)' "$live" "$match" "$socket/e2e.conf" || die "FAIL ssh.status doesn't match sshd -T"
pass "ssh.status answers what sshd -T says, and names the files with settings it can't show"
in_c sh -c "rm $match $socket/e2e.conf; rmdir --ignore-fail-on-non-empty $socket"

# 6. Guarded firewall and SSH changes, where UFW is active.
if ! in_c ufw status | grep -e '^Status: active' >/dev/null; then
	echo "SKIP  guarded firewall and SSH changes: UFW isn't active here (--skip-firewall)"
	exit 0
fi
reply=$(request change.confirm '{"change":"01JD5Z3W4X6Y7Z8A9B0C1D2E3F"}')
[[ $(field type <<<"$reply") == error && $reply == *not_found* ]] || die "FAIL change.confirm of a made-up id answered $reply"
pass "change.confirm of a made-up id is not_found"

rules() { echo "{\"rules\":[$1]}"; }
# Not 8080: on a VPS the release is served on 127.0.0.1:8080.
web='{"id":"web8181","action":"allow","proto":"tcp","port_from":8181,"port_to":8181,"from":[]}'
change=$(job firewall.rules "$(rules "$web")" | py 'import json, sys; print(json.load(sys.stdin)["change"])')
data change.confirm "{\"change\":\"$change\"}" >/dev/null
in_c sh -c 'setsid -f python3 -m http.server 8181 --bind 0.0.0.0 >/dev/null 2>&1'
sleep 2
curl -s -o /dev/null --max-time 5 "http://$CIP:8181/" || die "FAIL 8181 doesn't answer after the rule was kept"
pass "a kept rule for 8181 lets a listener there answer"
in_c pkill -f 'http.server 8181' || true

temp='{"id":"temp9090","action":"allow","proto":"tcp","port_from":9090,"port_to":9090,"from":[]}'
job firewall.rules "$(rules "$web,$temp")" >/dev/null
in_c ufw status | grep -e 9090 >/dev/null || die "FAIL the unconfirmed rule isn't in force"
sleep 130
! in_c ufw status | grep -e 9090 >/dev/null || die "FAIL the unconfirmed rule is still there after 130 s"
in_c ufw status | grep -e 8181 >/dev/null || die "FAIL the revert lost the kept rule"
pass "a rule nobody kept is gone after 120 s; the kept one stays"

# Not 2222: on a VPS the Git host's tunnel holds 127.0.0.1:2222.
ssh='{"password_auth":false,"root_login":"prohibit-password","ports":[22,2223],"max_auth_tries":6,"login_grace_seconds":120}'
change=$(job ssh.settings "$ssh" | py 'import json, sys; print(json.load(sys.stdin)["change"])')
reply=$(request ssh.status '{}')
[[ $(field type <<<"$reply") == error && $reply == *busy* ]] || die "FAIL ssh.status answered ${reply:0:300} while an SSH change waits"
# On a VPS the server takes only the harness's key (lxc-ssh's E2E_SSH_KEY).
key=()
[[ -z ${E2E_SSH_KEY:-} ]] || key=(-i "$E2E_SSH_KEY" -o IdentitiesOnly=yes)
ssh -p 2223 "${key[@]}" -o BatchMode=yes -o StrictHostKeyChecking=accept-new -o ConnectTimeout=10 "root@$CIP" true || die "FAIL no SSH login on 2223"
data change.confirm "{\"change\":\"$change\"}" >/dev/null
# sshd -T refuses to run without /run/sshd, which goes when ssh.service stops.
in_c sh -c 'mkdir -p /run/sshd && sshd -T' | grep -xe 'port 2223' >/dev/null || die "FAIL sshd doesn't listen on 2223 after keeping the change"
in_c sh -c 'mkdir -p /run/sshd && sshd -T' | grep -xe 'passwordauthentication no' >/dev/null || die "FAIL password login is still on"
[[ $(data ssh.status '{}' | py 'import json, sys; r = json.load(sys.stdin); print(sorted(r["ports"]), r["password_auth"])') == "[22, 2223] False" ]] || die "FAIL ssh.status doesn't show the kept SSH settings"
pass "SSH moved to 22 and 2223, password login off, kept after a login on 2223"

# A ListenAddress line of the owner's own sets the ports, whatever Port says.
# It keeps 22 and 2223, so this run's own connection stays, and adds 2224.
pin=/etc/ssh/sshd_config.d/99-e2e-listen.conf
in_c sh -c "for p in 22 2223 2224; do echo \"ListenAddress 0.0.0.0:\$p\"; echo \"ListenAddress [::]:\$p\"; done >$pin"
before=$(in_c cat /etc/ssh/sshd_config.d/10-zimam.conf)
rules_before=$(in_c ufw status)
id=$(submit ssh.settings "${ssh/22,2223/2225}") || die "FAIL ssh.settings wasn't accepted"
status=$(job_end "$id" 600)
[[ $status == failed*"not 2225"*ListenAddress* ]] || die "FAIL a move away from the pinned ports ended $status"
[[ $(in_c cat /etc/ssh/sshd_config.d/10-zimam.conf) == "$before" ]] || die "FAIL the refused move changed 10-zimam.conf"
[[ $(in_c ufw status) == "$rules_before" ]] || die "FAIL the refused move changed UFW's rules: $(in_c ufw status)"
ssh -p 2223 "${key[@]}" -o BatchMode=yes -o StrictHostKeyChecking=accept-new -o ConnectTimeout=10 "root@$CIP" true || die "FAIL no SSH login on 2223 after the refused move"
pass "a move away from the ports a ListenAddress line sets is refused, and changes nothing"
change=$(job ssh.settings "${ssh/22,2223/22,2223,2224}" | py 'import json, sys; print(json.load(sys.stdin)["change"])')
data change.confirm "{\"change\":\"$change\"}" >/dev/null
ssh -p 2224 "${key[@]}" -o BatchMode=yes -o StrictHostKeyChecking=accept-new -o ConnectTimeout=10 "root@$CIP" true || die "FAIL no SSH login on the pinned port 2224"
pass "SSH settings with the pinned ports are saved, and a login on 2224 works after Keep"
# Back to 22 and 2223 for later scenarios. Keep closes 2224, which sshd left.
in_c rm "$pin"
change=$(job ssh.settings "$ssh" | py 'import json, sys; print(json.load(sys.stdin)["change"])')
data change.confirm "{\"change\":\"$change\"}" >/dev/null
[[ $(in_c ufw status) == "$rules_before" ]] || die "FAIL UFW's rules aren't as before the pinned ports: $(in_c ufw status)"
# The owner's rules go again, kept: later scenarios expect only the locked ones.
change=$(job firewall.rules "$(rules '')" | py 'import json, sys; print(json.load(sys.stdin)["change"])')
data change.confirm "{\"change\":\"$change\"}" >/dev/null
