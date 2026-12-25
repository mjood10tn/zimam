#!/usr/bin/env bash
# Links in a home that commands write to (design §14.4), as zimam through the
# agent, on the throwaway PHP site probe-ln, which is destroyed at the end;
# run-all.sh runs this between its two file snapshots. The site user plants
# links to files and a folder it owns outside its home, so its permissions
# would allow every write: only the helper, which never leaves the home, is
# in the way.
#   - security.check writes a test file into the public folder and removes
#     it: with public/ a link to the outside folder, it writes nothing there
#     and says that it couldn't;
#   - site.php writes ~/.zimam/site.env.sh, and site.cron a script per job:
#     both replace a planted link with the site's own file.
# Nothing outside the home may change, not even a folder's time.
# deploy.sh plants the links of the deploy commands, workers.sh a worker's.
# shellcheck source=lib.sh
source "$(dirname "$0")/lib.sh"

site=probe-ln
user=s_$site
home=/home/$user
out=/var/tmp/zimam-e2e-links
public=$home/site/releases/initial/public

as_site() { in_c runuser -u "$user" -- sh -ec "$1"; }
outside() {
	in_c find "$out" -printf '%p %y %m %u %T@ %s\n' | LC_ALL=C sort
	in_c sh -c "sha256sum $out/env $out/job $out/public/index.html"
}
cron() { echo "{\"name\":\"$site\",\"scheduler\":false,\"jobs\":[{\"id\":\"j\",\"schedule\":\"0 3 1 1 *\",\"command\":\"$1\",\"enabled\":true}]}"; }
# replaced <command> <file> <text> passes when the file is the site's own again.
replaced() {
	local is
	is=$(in_c stat -c '%F %U' "$home/$2")
	if [[ $is == "regular file $user" ]] && in_c grep -qF "$3" "$home/$2"; then
		pass "$1 replaced the link at ~/$2 with the site's own file"
	else
		fail "after $1, ~/$2 is $is"
	fi
}

run_job site.provision "{\"name\":\"$site\",\"domain\":\"$site.$E2E_DOMAIN\",\"type\":\"php\",\"php_version\":\"8.4\"}"
run_job site.cron "$(cron true)"
in_c install -d -o "$user" -g "$user" -m 0755 "$out" "$out/public"
as_site "for f in env job public/index.html; do echo outside >$out/\$f; chmod 0644 $out/\$f; done"
as_site "mv $public $home/public.saved; ln -s $out/public $public"
as_site "ln -sf $out/env $home/.zimam/site.env.sh; ln -sf $out/job $home/.zimam/cron/j.sh"
before=$(outside)

result=$(e2e_job security.check "{\"scope\":\"site\",\"name\":\"$site\"}")
found=$(e2e_jq 'next(f["status"] + ": " + f["detail"] for f in d["findings"] if f["check"] == "dotfiles_blocked")' <<<"$result")
if [[ $found == "inconclusive: The canary couldn't be written"* ]]; then
	pass "security.check wrote nothing through the linked public folder: $found"
else
	fail "security.check on the linked public folder: $found"
fi
run_job site.php "{\"name\":\"$site\",\"php_version\":\"8.5\"}"
replaced site.php .zimam/site.env.sh 8.5
run_job site.cron "$(cron 'echo probe-ln')"
replaced site.cron .zimam/cron/j.sh 'echo probe-ln'
if changed=$(diff <(echo "$before") <(outside)); then
	pass "nothing in $out changed"
else
	fail "the commands followed a planted link: $changed"
fi

run_job site.destroy "{\"name\":\"$site\"}"
in_c rm -rf "$out"
exit "$failed"
