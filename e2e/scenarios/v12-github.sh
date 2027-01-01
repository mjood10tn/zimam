#!/usr/bin/env bash
# v1.2.0's deploys through the GitHub connection, through the socket as zimam
# (probeclient), on the Laravel site "hub". The Git host plays github.com and
# api.github.com over HTTPS (githost.sh github-up), so the agent runs the URLs
# and the settings of a release build. LXD only: on a VPS the Git host is
# behind a tunnel without port 443. The access tokens are made here, with the
# length of GitHub's. In order:
#   1. site.repo with the repository's ids makes no deploy key;
#   2. site.deploy without a token, and with one for another repository, is
#      refused before a job starts;
#   3. a deploy with a token goes live; the token is revoked after the fetch,
#      once, and is refused afterwards;
#   4. a fetch that GitHub refuses fails with GitHub's refusal, revokes its
#      token too, and changes neither the live release nor the site's
#      repository;
#   5. site.repo without the ids puts the site back on a deploy key, and it
#      deploys over SSH; a token is then refused;
#   6. site.repo with the ids moves the live site to GitHub again and keeps the
#      key, which also stays after a deploy that fails; the first deploy that
#      succeeds deletes it and says so; site.repo without the ids then makes a
#      new key;
#   7. no token, nor its form in the HTTP header, is in the agent's folders,
#      the site's home or the journal.
# The site goes at the end, and the server reaches the real GitHub again.
# shellcheck source=../probes/lib.sh
source "$(dirname "$0")/../probes/lib.sh"
load_state

[[ $E2E_TARGET == lxd ]] || {
	echo "SKIP  v12-github needs the Git host's port 443; on a VPS it doesn't run (e2e/README.md)"
	exit 0
}

site=hub
home=/home/s_$site
githost=$E2E_ROOT/e2e/githost/githost.sh
tokens=()

lxc file push -q --mode 0755 "$E2E_WORK/bin/probeclient" "$E2E_CONTAINER$PROBECLIENT"
trap 'bash "$githost" github-down || true' EXIT
bash "$githost" github-up

# new_token makes an access token of 520 characters in $token, and lets it
# fetch.
new_token() {
	token=$(python3 -I -c 'import secrets, string; print("ghs_" + "".join(secrets.choice(string.ascii_letters + string.digits) for _ in range(516)))')
	tokens+=("$token")
	bash "$githost" token <<<"$token"
}

# params <rest> prints site.deploy's params for the site, without Composer:
# Packagist's archives come from the real GitHub.
params() {
	echo "{\"name\":\"$site\",\"composer\":false,\"trigger\":\"manual\"$1}"
}

# access <repository id> <repository> prints the params' access with $token.
access() {
	echo ",\"access\":{\"repository_id\":$1,\"repository\":\"$2\",\"token\":\"$token\"}"
}

# with_token prints the status that github.com gives $token now. curl reads it
# from stdin, so it is in no argument.
with_token() {
	in_c curl -sS -K - -o /dev/null -w '%{http_code}' --max-time 10 \
		'https://github.com/zimam-e2e/laravel-app.git/info/refs?service=git-upload-pack' <<<"user = \"x-access-token:$token\""
}

# revoked_after <requests> checks that, after the log's first <requests>
# lines, the token was revoked once and after the last Git request, and that
# it is refused now.
revoked_after() {
	local requests code
	requests=$(bash "$githost" github-log | tail -n "+$(($1 + 1))")
	if [[ $(grep -c ' DELETE ' <<<"$requests") == 1 && $(tail -n 1 <<<"$requests") == "204 DELETE api.github.com/installation/token" ]]; then
		pass "the token was revoked once, after the fetch"
	else
		fail "GitHub got: $requests"
	fi
	code=$(with_token)
	if [[ $code == 401 ]]; then pass "the token is refused now"; else fail "github.com answers $code to the revoked token"; fi
}

requests() {
	bash "$githost" github-log | wc -l
}

live() {
	in_c cat "$home/site/current/release.txt"
}

# key_files prints how many files of deploy keys the site has: 2 for one key.
key_files() {
	in_c find "$home/.ssh" -name 'zimam_deploy*' | wc -l
}

# 1. Connected by its ids, without a key.
e2e_job site.provision "{\"name\":\"$site\",\"domain\":\"$site.$E2E_DOMAIN\",\"type\":\"laravel\",\"php_version\":\"8.4\"}" >/dev/null
connect="{\"name\":\"$site\",\"repository\":\"zimam-e2e/laravel-app\",\"branch\":\"main\""
result=$(e2e_job site.repo "$connect,\"github\":{\"account_id\":11,\"repository_id\":22}}")
listed=$(e2e_data site.list '{}' | e2e_jq '[s.get("github") for s in d["sites"] if s["name"] == sys.argv[2]][0] == {"account_id": 11, "repository_id": 22}' "$site")
if [[ $(e2e_jq 'd["public_key"] == "" and d["fingerprint"] == "" and d["github"]["repository_id"] == 22' <<<"$result") == True && $listed == True ]] &&
	! in_c test -e "$home/.ssh/zimam_deploy"; then
	pass "site.repo with the repository's ids made no deploy key, and site.list has the ids"
else
	fail "site.repo with the ids answered $result; site.list has them: $listed"
fi

# 2. Refused before a job.
probe "site.deploy of a GitHub-connected site without a token" conflict "{$env_ok,\"command\":\"site.deploy\",\"params\":$(params '')}"
new_token
probe "site.deploy with a token for another repository" conflict \
	"{$env_ok,\"command\":\"site.deploy\",\"params\":$(params "$(access 23 zimam-e2e/laravel-app)")}"

# 3. A deploy with a token that works.
code=$(with_token)
[[ $code == 200 ]] || die "FAIL github.com answers $code to a token that should work"
marker=hub-one
commit=$(bash "$githost" commit "$marker")
before=$(requests)
result=$(e2e_job site.deploy "$(params "$(access 22 zimam-e2e/laravel-app)")")
if [[ $(e2e_jq 'd["commit"]' <<<"$result") == "$commit" && $(live) == "$marker" ]]; then
	pass "$site deployed $commit over HTTPS"
else
	fail "the deploy answered $result, and the site has $(live)"
fi
revoked_after "$before"

# 4. A repository the token can't see.
new_token
before=$(requests)
job=$(submit site.deploy "$(params "$(access 22 zimam-e2e/gone)")") || die "FAIL site.deploy wasn't accepted"
status=$(job_end "$job")
if [[ $status == "failed GitHub refused access to the repository. Deploy again." && $(live) == "$marker" ]]; then
	pass "a refused fetch fails: ${status#failed }"
else
	fail "a refused fetch ended $status, and the site has $(live)"
fi
revoked_after "$before"
repository=$(e2e_data site.list '{}' | e2e_jq '[s["repository"] for s in d["sites"] if s["name"] == sys.argv[2]][0]' "$site")
if [[ $repository == zimam-e2e/laravel-app ]]; then pass "the site's repository is still $repository"; else fail "the site's repository is $repository"; fi

# 5. Back on a deploy key, over SSH.
key=$(e2e_job site.repo "$connect}" | e2e_jq 'd["public_key"]')
bash "$githost" authorize "$key"
marker=hub-two
bash "$githost" commit "$marker" >/dev/null
before=$(requests)
e2e_job site.deploy "$(params '')" >/dev/null
if [[ $(live) == "$marker" && $(requests) == "$before" ]]; then
	pass "the site deploys over SSH with its new deploy key, and asks nothing over HTTPS"
else
	fail "after the deploy over SSH the site has $(live); HTTPS requests: $(($(requests) - before))"
fi
bash "$githost" revoke "$key"
probe "site.deploy of a site with a deploy key, with a token" conflict \
	"{$env_ok,\"command\":\"site.deploy\",\"params\":$(params "$(access 22 zimam-e2e/laravel-app)")}"

# 6. A live site moves from its key to GitHub.
e2e_job site.repo "$connect,\"github\":{\"account_id\":11,\"repository_id\":22}}" >/dev/null
if [[ $(key_files) == 2 ]]; then pass "the deploy key is still there after the move to GitHub"; else fail "after the move to GitHub the site has $(key_files) key files, want 2"; fi
new_token
job=$(submit site.deploy "$(params "$(access 22 zimam-e2e/gone)")") || die "FAIL site.deploy wasn't accepted"
status=$(job_end "$job")
if [[ $status == failed* && $(key_files) == 2 ]]; then
	pass "a deploy that fails keeps the deploy key"
else
	fail "the deploy that should fail ended $status, and the site has $(key_files) key files, want 2"
fi
new_token
marker=hub-three
bash "$githost" commit "$marker" >/dev/null
result=$(e2e_job site.deploy "$(params "$(access 22 zimam-e2e/laravel-app)")")
if [[ $(e2e_jq 'd.get("deploy_key_removed")' <<<"$result") == True && $(live) == "$marker" && $(key_files) == 0 ]] && in_c test -s "$home/.ssh/known_hosts"; then
	pass "the first deploy that succeeds deletes the deploy key, says so, and leaves the rest of .ssh"
else
	fail "the deploy after the move answered $result; the site has $(live) and $(key_files) key files"
fi
new_key=$(e2e_job site.repo "$connect}" | e2e_jq 'd["public_key"]')
if [[ $new_key == ssh-ed25519* && $new_key != "$key" && $(key_files) == 2 ]]; then
	pass "going back to a deploy key makes a new one"
else
	fail "going back gave the key '$new_key', before it was '$key'; the site has $(key_files) key files"
fi

# 7. The start of each token and of its header form ("x-access-token:" is 15
# bytes, so the token's own Base64 follows it). grep reads them from stdin. A
# file that holds one shows that the search finds what is there.
patterns=$(for t in "${tokens[@]}"; do
	echo "${t:0:30}"
	printf '%s' "${t:0:30}" | base64 -w 0
	echo
done)
canary=$home/e2e-canary
in_c tee "$canary" <<<"${tokens[0]}" >/dev/null
found=$(in_c grep -rlaF -f - /var/lib/zimam /var/log/zimam /run/zimam "$home" <<<"$patterns" || true)
in_c rm -f "$canary"
if [[ $found == "$canary" ]]; then
	pass "none of the ${#tokens[@]} tokens is in the agent's folders or the site's home"
else
	fail "a token is in: ${found:-nothing, not even the canary}"
fi
journal=$(in_c journalctl --no-pager -a -o cat)
if [[ -n $journal ]] && ! grep -qF -f - <(echo "$journal") <<<"$patterns"; then
	pass "none is in the journal"
else
	fail "a token is in the journal, or the journal is empty"
fi

e2e_job site.destroy "{\"name\":\"$site\"}" >/dev/null
exit "$failed"
