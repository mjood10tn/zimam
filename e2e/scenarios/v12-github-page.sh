#!/usr/bin/env bash
# v1.2.0's GitHub connection in Chromium (e2e/browser/github.spec.ts, --project
# v12-github): an account is connected, a site deploys its private repository
# without a deploy key, from the panel and on a signed push to the app's
# webhook, an AI tool connects and deploys it for a new site, and the account is
# disconnected, with the Git host as GitHub (githost.sh github-up). LXD only,
# as v12-github.sh.
# shellcheck source=../probes/lib.sh
source "$(dirname "$0")/../probes/lib.sh"
load_state

[[ $E2E_TARGET == lxd ]] || {
	echo "SKIP  v12-github-page needs the Git host's port 443; on a VPS it doesn't run (e2e/README.md)"
	exit 0
}

githost=$E2E_ROOT/e2e/githost/githost.sh

trap 'bash "$githost" github-down || true' EXIT

bash "$githost" github-up

bash "$E2E_ROOT/e2e/scripts/browser.sh" --project v12-github || fail "the v12-github project failed"

requests=$(bash "$githost" github-log)
for want in '201 POST api.github.com/app-manifests/<code>/conversions' '200 PATCH api.github.com/app/hook/config' '202 DELETE api.github.com/app/installations/'; do
	if grep -qF "$want" <<<"$requests"; then
		pass "GitHub answered: $want"
	else
		fail "GitHub never answered '$want', only: $requests"
	fi
done
made=$(grep -c '^201 POST api.github.com/app/installations/.*/access_tokens$' <<<"$requests" || true)
revoked=$(grep -c '^204 DELETE api.github.com/installation/token$' <<<"$requests" || true)
if ((made > 0 && revoked == made)) && ! grep -q '^4.* api.github.com' <<<"$requests"; then
	pass "GitHub refused none of the panel's requests, and got each of its $made tokens back"
else
	fail "GitHub refused a request, or got $revoked of its $made tokens back: $requests"
fi
failures=$(grep -c '^503 POST api.github.com/app/installations/.*/access_tokens$' <<<"$requests" || true)
if [[ $failures == 1 ]]; then pass "the deploy that waited met one 503"; else fail "GitHub answered 503 $failures times, want once"; fi

exit "$failed"
