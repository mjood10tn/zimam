#!/usr/bin/env bash
# v1.2.0's GitHub page in Chromium (e2e/browser/github.spec.ts, --project
# v12-github): an account is connected and disconnected, with the Git host as
# GitHub (githost.sh github-up). LXD only, as v12-github.sh. The panel shows
# the page only with ZIMAM_GITHUB_AVAILABLE=true in its .env, so that line is
# there during the spec alone, and this checks that it works both ways.
# shellcheck source=../probes/lib.sh
source "$(dirname "$0")/../probes/lib.sh"
load_state

[[ $E2E_TARGET == lxd ]] || {
	echo "SKIP  v12-github-page needs the Git host's port 443; on a VPS it doesn't run (e2e/README.md)"
	exit 0
}

githost=$E2E_ROOT/e2e/githost/githost.sh
env_file=/home/zimam/panel/shared/.env

switch_off() { in_c sed -i '/^ZIMAM_GITHUB_AVAILABLE=/d' "$env_file"; }

# answers is the status of the address GitHub sends the owner to: 404 while
# the page is off, else a redirect to the sign-in.
answers() {
	curl -sS -m 10 -o /dev/null -w '%{http_code}' --cacert "$E2E_CA" --resolve "$E2E_PANEL:443:$CIP" "https://$E2E_PANEL/github/installed"
}

undo() {
	switch_off || true
	bash "$githost" github-down || true
}
trap undo EXIT

bash "$githost" github-up
off=$(answers)
switch_off
in_c tee -a "$env_file" <<<'ZIMAM_GITHUB_AVAILABLE=true' >/dev/null
on=$(answers)
if [[ $off == 404 && $on == 302 ]]; then
	pass "the switch in the panel's .env adds the GitHub addresses"
else
	fail "$E2E_PANEL/github/installed answers $off with the switch off and $on with it on"
fi

bash "$E2E_ROOT/e2e/scripts/browser.sh" --project v12-github || fail "the v12-github project failed"

requests=$(bash "$githost" github-log)
for want in '201 POST api.github.com/app-manifests/<code>/conversions' '200 PATCH api.github.com/app/hook/config' '202 DELETE api.github.com/app/installations/'; do
	if grep -qF "$want" <<<"$requests"; then
		pass "GitHub answered: $want"
	else
		fail "GitHub never answered '$want', only: $requests"
	fi
done
if grep -q '^204 DELETE api.github.com/installation/token$' <<<"$requests" && ! grep -q '^4.* api.github.com' <<<"$requests"; then
	pass "GitHub refused none of the panel's requests, and got its token back"
else
	fail "GitHub refused a request, or got no token back: $requests"
fi

trap - EXIT
undo
off=$(answers)
if [[ $off == 404 ]]; then pass "the GitHub addresses are gone again"; else fail "with the switch off again, /github/installed answers $off"; fi
exit "$failed"
