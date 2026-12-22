#!/usr/bin/env bash
# v0.9.0's extra domains (design D1 to D4), through the socket as zimam
# (probeclient) against Pebble. LXD only: the extra names need DNS answers
# from challtestsrv and a line in the server's /etc/hosts, which the
# scenario adds and removes. On the static site "dom" with HTTPS. In order:
#   1. the site is provisioned and gets its certificate (one name);
#   2. site.domains adds www.dom and dom-b, redirecting: the certificate is
#      reissued for all three names (subjectAltName lists them), and over
#      HTTPS and HTTP each extra name answers 301 to https://<main>/path?q
#      with the path and query kept, while the main name answers 200;
#   3. the same list serving: no new certificate (the names haven't
#      drifted), and every name answers 200 with the site's placeholder;
#   4. one name removed: the certificate is reissued for two names, the
#      removed one drops out of the SANs, `nginx -t` passes, and the site
#      has one extra name left, redirecting again;
#   5. site.list reports the list and the redirect choice the agent holds;
#   6. every extra name removed: one name on the certificate again.
# The site and its names go at the end.
# shellcheck source=../probes/lib.sh
source "$(dirname "$0")/../probes/lib.sh"
load_state

[[ $E2E_TARGET == lxd ]] || {
	echo "SKIP  v09-domains needs challtestsrv's DNS for extra names; on a VPS it doesn't run (e2e/README.md)"
	exit 0
}

site=dom
main=$site.$E2E_DOMAIN
www=www.$main
second=$site-b.$E2E_DOMAIN
cert=/etc/letsencrypt/live/zimam-$site/cert.pem
tag='# zimam-e2e-v09'
[[ -s $E2E_CA ]] || die "no $E2E_CA: browser.sh fetches it"

# sans prints the names on the site's certificate, sorted, on one line.
sans() {
	in_c openssl x509 -in "$cert" -noout -ext subjectAltName | grep -o 'DNS:[^,[:space:]]*' | cut -d: -f2 | LC_ALL=C sort | tr '\n' ' '
}

# serial prints the certificate's serial number: a reissue changes it.
serial() {
	in_c openssl x509 -in "$cert" -noout -serial
}

# head_of <scheme> <name> [path] prints "<status> <redirect url>" of a HEAD request
# for the path (/path?q=1) to the container, which resolves the name.
head_of() {
	local port=80
	[[ $1 == https ]] && port=443
	curl -sS -I -m 15 -o /dev/null -w '%{http_code} %{redirect_url}' --cacert "$E2E_CA" --resolve "$2:$port:$CIP" "$1://$2${3:-/path?q=1}"
}

body_of() {
	local port=80
	[[ $1 == https ]] && port=443
	curl -sS -m 15 --cacert "$E2E_CA" --resolve "$2:$port:$CIP" "$1://$2/"
}

# shellcheck disable=SC2329 # run by the trap
cleanup() {
	in_c bash -c "grep -v '$tag\$' /etc/hosts >/tmp/hosts.v09; cat /tmp/hosts.v09 >/etc/hosts; rm -f /tmp/hosts.v09" 2>/dev/null || true
}
trap cleanup EXIT

lxc file push -q --mode 0755 "$E2E_WORK/bin/probeclient" "$E2E_CONTAINER$PROBECLIENT"

# The names: challtestsrv answers Pebble's validation, and the agent looks
# each name up from the server before it asks for a certificate.
for name in "$main" "$www" "$second"; do
	curl -fsS -X POST -d "{\"host\":\"$name.\",\"addresses\":[\"$CIP\"]}" "http://localhost:$E2E_CHALL_PORT/add-a" >/dev/null
done
in_c bash -c "echo '$CIP $main $www $second $tag' >>/etc/hosts"

# 1. The site and its certificate. A site an earlier, failed run left goes first.
if [[ $(e2e_data site.list '{}' | e2e_jq 'any(s["name"] == sys.argv[2] for s in d["sites"])' "$site") == True ]]; then
	e2e_job site.destroy "{\"name\":\"$site\"}" >/dev/null
fi
e2e_job site.provision "{\"name\":\"$site\",\"domain\":\"$main\",\"type\":\"static\"}" >/dev/null
e2e_job cert.issue "{\"name\":\"$site\"}" >/dev/null
serial0=$(serial)
[[ $(sans) == "$main " ]] || die "FAIL the first certificate's names: $(sans)"
pass "site $site provisioned with a certificate for $main alone"

# 2. www and a second name, redirecting.
want_all=$(printf '%s\n' "$main" "$www" "$second" | LC_ALL=C sort | tr '\n' ' ')
domains() { # <redirect> <names...>
	local redirect=$1 list=
	shift
	# The panel sends the whole list, sorted.
	((${#} == 0)) || list=$(printf '"%s"\n' "$@" | LC_ALL=C sort | paste -sd, -)
	e2e_job site.domains "{\"name\":\"$site\",\"aliases\":[$list],\"redirect\":$redirect}"
}
result=$(domains true "$www" "$second")
[[ $(e2e_jq 'sorted(d["aliases"]) == sorted(sys.argv[2:])' "$www" "$second" <<<"$result") == True ]] ||
	die "FAIL site.domains answered other names: $result"
[[ $(e2e_jq 'd["redirect"]' <<<"$result") == True && $(serial) != "$serial0" ]] ||
	die "FAIL site.domains (redirect) didn't report a redirect and reissue the certificate (serial $serial0, now $(serial)): $result"
serial1=$(serial)
[[ $(sans) == "$want_all" ]] || die "FAIL the certificate's names after adding: $(sans), want $want_all"
pass "site.domains added $www and $second (redirect): the certificate lists $(sans)"
for name in "$www" "$second"; do
	for scheme in https http; do
		got=$(head_of $scheme "$name") || die "FAIL $scheme://$name: curl failed"
		[[ $got == "301 https://$main/path?q=1" ]] || die "FAIL $scheme://$name answered '$got', want 301 to https://$main/path?q=1"
	done
	pass "$name answers 301 to https://$main/path?q=1 over HTTPS and HTTP (path and query kept)"
done
got=$(head_of https "$main" /) || die "FAIL https://$main: curl failed"
[[ ${got%% *} == 200 ]] || die "FAIL https://$main answered '$got'"
pass "$main still answers 200 over HTTPS"

# 3. The same names, serving: no new certificate.
result=$(domains false "$www" "$second")
[[ $(e2e_jq 'd["redirect"]' <<<"$result") == False && $(serial) == "$serial1" ]] ||
	die "FAIL site.domains (serve) kept the redirect or reissued the certificate (serial $serial1, now $(serial)): $result"
[[ $(sans) == "$want_all" ]] || die "FAIL the certificate's names after serving: $(sans)"
for name in "$main" "$www" "$second"; do
	got=$(head_of https "$name" /) || die "FAIL https://$name: curl failed"
	[[ ${got%% *} == 200 ]] || die "FAIL https://$name answered '$got' while serving"
	# The site forces HTTPS once it has a certificate: each name sends HTTP to itself.
	got=$(head_of http "$name" /) || die "FAIL http://$name: curl failed"
	[[ $got == "301 https://$name/" ]] || die "FAIL http://$name answered '$got' while serving, want 301 to https://$name/"
	[[ $(body_of https "$name") == *"Zimam site $site is ready."* ]] || die "FAIL https://$name doesn't show the site's placeholder"
done
pass "serving: all three names answer 200 over HTTPS with the placeholder and send HTTP to their own HTTPS, and the certificate was kept"

# 4. One name removed.
result=$(domains true "$www")
[[ $(serial) != "$serial1" ]] || die "FAIL removing a name didn't reissue the certificate: $result"
want_two=$(printf '%s\n' "$main" "$www" | LC_ALL=C sort | tr '\n' ' ')
[[ $(sans) == "$want_two" ]] || die "FAIL the certificate's names after removing $second: $(sans), want $want_two"
in_c nginx -t >/dev/null 2>&1 || die "FAIL nginx -t fails after removing $second: $(in_c nginx -t 2>&1 | tail -n 5)"
got=$(head_of https "$www") || die "FAIL https://$www: curl failed"
[[ $got == "301 https://$main/path?q=1" ]] || die "FAIL https://$www answered '$got' after the removal"
removed=$(curl -sS -m 15 -o /dev/null -w '%{http_code}' --cacert "$E2E_CA" --resolve "$second:80:$CIP" "http://$second/" 2>/dev/null || true)
[[ $removed == 000 ]] || die "FAIL $second is still served after it was removed: HTTP $removed"
pass "$second removed: the certificate lists $(sans), nginx -t passes, $www still redirects, $second answers $removed (the default server closes the connection)"

# 5. What the agent holds.
list=$(request site.list '{}' | e2e_jq 'json.dumps([s for s in d["data"]["sites"] if s["name"] == sys.argv[2]])' "$site")
[[ $(e2e_jq 'd[0]["aliases"] == [sys.argv[2]] and d[0]["redirect_aliases"]' "$www" <<<"$list") == True ]] ||
	die "FAIL site.list for $site: $list"
pass "site.list reports $site with $www as its extra name, redirecting"

# 6. No extra names: one name on the certificate again.
result=$(domains true)
[[ $(e2e_jq 'd["aliases"] == []' <<<"$result") == True ]] || die "FAIL site.domains with no names answered: $result"
[[ $(sans) == "$main " ]] || die "FAIL the certificate's names after removing every extra name: $(sans)"
in_c nginx -t >/dev/null 2>&1 || die "FAIL nginx -t fails with no extra names"
pass "every extra name removed: the certificate lists $main alone"

e2e_job site.destroy "{\"name\":\"$site\"}" >/dev/null
! in_c test -e "/etc/letsencrypt/live/zimam-$site" || die "FAIL the site's certificate lineage is still there"
pass "site $site destroyed with its lineage"
exit "$failed"
