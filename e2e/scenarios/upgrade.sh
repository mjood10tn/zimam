#!/usr/bin/env bash
# The upgrade (design §4, D25): a server installed from the previous
# release, set up and with sites, takes this tree's release when the
# installer runs again. On a fresh container or server, after up.sh,
# build-previous.sh, and build.sh with E2E_RELEASE_KEY and a higher
# E2E_VERSION (README.md):
#   1. serve the previous release and install it with curl | bash;
#   2. complete setup through the setup link, in Chromium (the setup
#      project);
#   3. provision up-static and up-php (on the default PHP) through the
#      socket, and check both answer;
#   3a. in LXD, with the Git host up (e2e/githost), the old panel creates
#      up-repo, connects its repository with a deploy key and deploys it;
#   3b. in LXD, the sinks play a backup destination, and the old agent
#      backs up the panel and up-static (the manifest names the previous release);
#   4. serve this tree's release and run the installer again. Then the agent
#      reports the new version, bootstrap installed the new panel release,
#      both sites still answer 200 with their placeholder, a new static
#      site up-new provisions and answers 200, the panel's /admin/login
#      answers 200, maintenance exits 0, cron runs and /etc/cron.allow and
#      /etc/at.allow name only root, and the audit log has
#      the installer's cli:root entries from both runs. The two sites gain
#      no deploy fields in their state files (R02-D9). Below the release's
#      security template version they are re-rendered and record the current
#      one (R07-D12: both vhosts and up-php's pool change, the log rules
#      don't); otherwise they keep their version and every file byte for
#      byte. up-php's PHP-FPM socket, given to s_up-php before the upgrade,
#      belongs to root again. up-repo's state file has no github, site.list
#      gives it none, its deploy key is the same file with the same content,
#      and it deploys again;
#      With an IP allowlist that leaves out 127.0.0.1, the server's own
#      GET /up answers 200, /admin/login answers 403, and panel setup-link
#      --clear-ip-allowlist exits 0 and empties the list;
#   4b. in LXD, panel.restore of that backup succeeds on the new release: the
#      panel database is migrated, up-new is taken from the server, the
#      login page answers and the sites answer, and the panel's row for
#      up-repo says deploy_key, with that key's fingerprint;
#   5. serve the previous release again and run its installer: D25 refuses
#      the downgrade and changes nothing.
# shellcheck source=../probes/lib.sh
source "$(dirname "$0")/../probes/lib.sh"
load_state

prev=$E2E_WORK/release-previous
agent=/usr/local/sbin/zimam-agent
manifest_version() {
	python3 -I -c 'import json, sys; print(json.load(open(sys.argv[1]))["version"])' "$1"
}
old=$(manifest_version "$prev/dist/manifest.json") || die "no previous release in $prev: run e2e/scripts/build-previous.sh first"
new=$(manifest_version "$E2E_WORK/dist/manifest.json") || die "no release in $E2E_WORK/dist: run e2e/scripts/build.sh first"
log "from $old to $new"
# The new release's template versions (R07-D12): its repair re-renders a
# site below the security one and records the current one.
read -r tv_current tv_security < <(python3 -I -c 'import json, sys; t = json.load(open(sys.argv[1])).get("template_versions") or {}; print(t.get("current", 0), t.get("security", 0))' "$E2E_WORK/dist/manifest.json") ||
	die "the release in $E2E_WORK/dist has no readable manifest"

# installer <name> runs the installer the release server serves, as §4
# tells an admin to, keeping its output as install.<name>.out and .err
# (collect-logs.sh takes install.*), and prints its exit code.
installer() {
	local cmd code=0
	cmd="curl -fsSL http://$BRIDGE:$E2E_PORT/latest/download/install.sh | bash -s -- --panel-domain $E2E_PANEL"
	cmd+=" $E2E_INSTALL_FLAGS --yes"
	log "$cmd"
	in_c bash -c "$cmd" >"$E2E_WORK/install.$1.out" 2>"$E2E_WORK/install.$1.err" || code=$?
	cat "$E2E_WORK/install.$1.err" >&2
	echo "$code"
}

# site_status <name> prints the status code of the site's / over HTTP and
# keeps the body in site.body. A provision job ends right after nginx
# reloads, and a request then can reach a worker that is shutting down
# (curl: Empty reply from server), so a failed request is tried again for
# up to 20 seconds; any HTTP answer is final.
site_status() {
	local try code
	rm -f "$E2E_WORK/site.body"
	for try in $(seq 10); do
		if code=$(curl -sS -m 10 -o "$E2E_WORK/site.body" -w '%{http_code}' --resolve "$1.$E2E_DOMAIN:80:$CIP" "http://$1.$E2E_DOMAIN/"); then
			echo "$code"
			return 0
		fi
		rm -f "$E2E_WORK/site.body"
		((try < 10)) && sleep 2
	done
	return 1
}

# check_sites <when> checks that both sites answer 200 with their placeholder.
check_sites() {
	local code body
	code=$(site_status up-static) || code=none
	body=$(cat "$E2E_WORK/site.body" 2>/dev/null || true)
	if [[ $code == 200 && $body == *"Zimam site up-static is ready."* ]]; then
		pass "$1: up-static answers 200 with its placeholder"
	else
		fail "$1: up-static answered $code: ${body:0:300}"
	fi
	code=$(site_status up-php) || code=none
	body=$(cat "$E2E_WORK/site.body" 2>/dev/null || true)
	if [[ $code == 200 && $body == "Zimam site up-php is ready. PHP $php."* ]]; then
		pass "$1: up-php answers 200 with its placeholder, PHP ${body##* PHP }"
	else
		fail "$1: up-php answered $code: ${body:0:300}"
	fi
}

# bootstrap_steps <from> <to> prints the bootstrap steps audited as cli:root
# with outcome ok in the audit log's lines from+1 to to, sorted.
bootstrap_steps() {
	audit_log | sed -n "$(($1 + 1)),$2p" | python3 -I -c '
import json, sys
steps = set()
for line in sys.stdin:
    try:
        e = json.loads(line)
    except ValueError:
        continue
    if e.get("actor") == "cli:root" and e.get("command") == "bootstrap" and e.get("outcome") == "ok":
        steps.add((e.get("params") or {}).get("step"))
print(" ".join(sorted(s for s in steps if s)))'
}

# has_steps <steps> <want...> succeeds when every wanted step is in steps.
has_steps() {
	local steps=" $1 " step
	shift
	for step in "$@"; do
		[[ $steps == *" $step "* ]] || return 1
	done
}

# 1. The previous release.
E2E_DIST=$prev/dist bash "$E2E_ROOT/e2e/scripts/serve-release.sh"
bash "$E2E_ROOT/e2e/scripts/install.sh" || die "FAIL previous: the installer for $old exited $(cat "$E2E_WORK/install.status")"
last=$(tail -n 1 "$E2E_WORK/install.out")
[[ $last =~ $E2E_SETUP_LINK ]] || die "FAIL previous: the installer's last line isn't a setup link: $(hide_setup_links "$last")"
printf '%s\n' "$last" >"$E2E_WORK/setup-link"
installed=$(in_c "$agent" version)
[[ $installed == "$old" ]] || die "FAIL previous: the installed agent reports $installed, not $old"
first=$(audit_lines)
echo "PASS  previous: release $old installed and printed a setup link"

# 2. Setup, through the link.
bash "$E2E_ROOT/e2e/scripts/browser.sh" --project setup || die "FAIL setup: the setup project failed on $old"
echo "PASS  setup: the admin set up through the link, with 2FA, on $old"

# 3. Two sites, through the socket.
lxc file push -q --mode 0755 "$E2E_WORK/bin/probeclient" "$E2E_CONTAINER$PROBECLIENT"
php=$(request system.status '{}' | python3 -I -c 'import json, sys; print(json.load(sys.stdin)["data"]["php"]["default"])')
[[ $php =~ ^[0-9]+\.[0-9]+$ ]] || die "FAIL sites: system.status names the default PHP '$php'"
run_job site.provision "{\"name\":\"up-static\",\"domain\":\"up-static.$E2E_DOMAIN\",\"type\":\"static\"}"
run_job site.provision "{\"name\":\"up-php\",\"domain\":\"up-php.$E2E_DOMAIN\",\"type\":\"php\",\"php_version\":\"$php\"}"
check_sites "on $old"
((failed == 0)) || die "FAIL sites: the sites don't answer on $old, before any upgrade"
# v0.4.0 brought cron and the allow files (OQ1); a server from before has
# neither file, so the upgrade's repair run is what writes them.
allow_before=$(in_c sh -c 'ls /etc/cron.allow /etc/at.allow 2>/dev/null' || true)
# What the agent rendered for the two sites (R02-D9: a release that keeps
# their template_version re-renders nothing; R07-D12: one with a newer
# security version re-renders them), hashed before and after.
rendered=(
	/etc/nginx/sites-available/zimam-up-static.conf
	/etc/nginx/sites-available/zimam-up-php.conf
	"/etc/php/$php/fpm/pool.d/zimam-up-php.conf"
	/etc/zimam/logrotate.d/site-up-static.conf
	/etc/zimam/logrotate.d/site-up-php.conf
)
rendered_before=$(in_c sha256sum "${rendered[@]}") || die "FAIL sites: the sites' rendered files can't be hashed on $old: $rendered_before"
# hash_of <sha256sum output> <file> prints the file's hash in the output.
hash_of() {
	awk -v f="$2" '$2 == f { print $1 }' <<<"$1"
}
# Each site's template_version on $old (1 from v0.1.x, 2 from v0.2.0 on):
# the upgrade must leave it as it was.
declare -A tv_before
for site in up-static up-php; do
	tv_before[$site]=$(in_c python3 -I -c 'import json, sys; print(json.load(open(sys.argv[1]))["template_version"])' "/var/lib/zimam/sites/$site.json") || die "FAIL sites: $site's state file can't be read on $old"
	[[ ${tv_before[$site]} =~ ^[0-9]+$ ]] || die "FAIL sites: $site's template_version on $old is '${tv_before[$site]}'"
done

# 3a. A site that deploys with a deploy key, set up through $old's panel as the
# owner's clicks would be: the upgrade must leave it deploying. The Git host is
# LXD's; down.sh removes it.
repo_site=up-repo
repo_model="App\Models\Site::where('name', '$repo_site')->firstOrFail()"
repo_key=/home/s_$repo_site/.ssh/zimam_deploy
v02() {
	V02_SITE=$repo_site bash "$E2E_ROOT/e2e/scenarios/v02-deploy.sh" "$@" || die "FAIL $repo_site: v02-deploy.sh $* failed"
}
# in_panel <php> marks the jobs, then runs it in the installed panel; v02 wait follows its job.
in_panel() {
	v02 mark
	artisan tinker --execute "$1" >&2 || die "FAIL $repo_site: the panel couldn't run: $1"
}
repo_row() {
	panel_sql 'select r.* from site_repositories r join sites s on s.id = r.site_id where s.name = ?' "$repo_site" |
		e2e_jq "d[0].get('$1') or ''"
}
# deploys <marker> commits it, deploys through the panel and asks the site.
deploys() {
	v02 commit "$1"
	in_panel "app(App\Actions\StartDeployment::class)->run($repo_model, 'manual');"
	v02 wait site.deploy succeeded manual
	v02 serves "$1"
}
if [[ $E2E_TARGET == lxd ]]; then
	bash "$E2E_ROOT/e2e/githost/githost.sh" up
	in_panel "app(App\Actions\CreateSite::class)->run(['name' => '$repo_site', 'domain' => '$repo_site.$E2E_DOMAIN', 'type' => 'laravel', 'php_version' => '$php']);"
	v02 wait site.provision succeeded
	in_panel "app(App\Actions\ConnectRepository::class)->run($repo_model, 'zimam-e2e/laravel-app', 'main');"
	v02 wait site.repo succeeded
	v02 authorize
	deploys up-1
	repo_key_before=$(in_c sha256sum "$repo_key" "$repo_key.pub") || die "FAIL $repo_site: its deploy key can't be read on $old"
	repo_fingerprint=$(repo_row deploy_key_fingerprint)
	[[ -n $repo_fingerprint ]] || die "FAIL $repo_site: the panel on $old has no fingerprint of its key"
	echo "PASS  repository: $repo_site deploys with its deploy key on $old"
fi

# 3b. A backup of the panel and a site, made by $old's agent, for the restore
# after the upgrade (v0.9.0 D9). The sinks play the destination; a VPS has none.
bk_old=
bk_plan=up-pr
if [[ $E2E_TARGET == lxd ]]; then
	bash "$E2E_ROOT/e2e/sinks/sinks.sh" up
	# shellcheck source=/dev/null
	source "$E2E_WORK/sinks/sinks.env"
	secret() { python3 -I -c 'import secrets; print(secrets.token_urlsafe(32)[:43])'; }
	run_job backup.destination "{\"id\":\"s3\",\"type\":\"s3\",\"s3\":{\"endpoint\":\"$S3_ENDPOINT\",\"region\":\"us-east-1\",\"bucket\":\"$S3_BUCKET\",\"prefix\":\"servers/up\",\"access_key_id\":\"$S3_ACCESS\",\"secret_access_key\":\"$S3_SECRET\"},\"encryption_password\":\"$(secret)\",\"encryption_salt\":\"$(secret)\"}"
	run_job backup.plan "{\"id\":\"$bk_plan\",\"destination\":\"s3\",\"sites\":[\"up-static\"],\"panel\":true,\"schedule\":\"weekly sun 03:00\",\"retention\":{\"keep_last\":3}}"
	bk_old=$(e2e_job backup.run "{\"plan\":\"$bk_plan\"}" 1800 | e2e_jq 'd["backup"]') || die "FAIL backup: the run on $old failed"
	made_by=$(rcl cat "s3:$bk_plan/$bk_old/manifest.json" | e2e_jq 'd["agent_version"]') || die "FAIL backup: the manifest of $bk_old can't be read"
	[[ $made_by == "$old" ]] || die "FAIL backup: $bk_old was made by agent $made_by, not $old"
	echo "PASS  backup: $bk_old holds the panel and up-static, made by agent $made_by"
fi

# A socket its site's user still owns, as PHP-FPM keeps one that was made
# before the pool said root: the upgrade must make it root's.
php_sock=/run/php/zimam-up-php-$php.sock
in_c chown s_up-php "$php_sock" || die "FAIL sites: $php_sock can't be given to s_up-php"

# 4. The upgrade: this tree's release, through the installer again.
mark=$(audit_lines)
bash "$E2E_ROOT/e2e/scripts/serve-release.sh"
code=$(installer upgrade)
[[ $code == 0 ]] || die "FAIL upgrade: the installer for $new exited $code on $old"
last=$(tail -n 1 "$E2E_WORK/install.upgrade.out")
[[ $last =~ $E2E_SETUP_LINK ]] || die "FAIL upgrade: the installer's last line isn't a setup link: $(hide_setup_links "$last")"
pass "upgrade: the installer for $new ran on $old and printed a setup link"
installed=$(in_c "$agent" version)
if [[ $installed == "$new" ]]; then
	pass "upgrade: zimam-agent version reports $new"
else
	fail "upgrade: zimam-agent version reports $installed, not $new"
fi
current=$(in_c readlink /home/zimam/panel/current) || current=none
if [[ $current == "releases/$new" ]]; then
	pass "upgrade: the panel's current release is $new"
else
	fail "upgrade: the panel's current points at $current, not releases/$new"
fi
check_sites "on $new"
# The upgrade installs neither MySQL nor Valkey: they come only when an
# admin asks for them in the panel.
absent=()
for pkg in mysql-server valkey-server; do
	if in_c dpkg -s "$pkg" 2>/dev/null | grep -q '^Status: install ok installed'; then
		absent+=("package $pkg is installed")
	fi
done
for unit in mysql valkey-server; do
	if in_c systemctl is-active --quiet "$unit"; then
		absent+=("unit $unit is active")
	fi
done
if in_c test -e /etc/zimam/valkey; then
	absent+=("/etc/zimam/valkey exists")
fi
if in_c test -e /var/lib/zimam/services.json; then
	state=$(in_c python3 -I -c '
import json, sys
st = json.load(open(sys.argv[1]))
print(" ".join(k for k in ("mysql", "valkey") if (st.get(k) or {}).get("installed")))' /var/lib/zimam/services.json) || state="unreadable"
	[[ -z $state ]] || absent+=("services.json says installed: $state")
fi
listening=$(in_c ss -H -ltn | awk '$4 ~ /:(3306|6379)$/ { print $4 }') || listening="unreadable"
[[ -z $listening ]] || absent+=("listening on $listening")
if ((${#absent[@]} == 0)); then
	pass "upgrade: neither MySQL nor Valkey is installed, running, recorded or listening on $new"
else
	fail "upgrade: MySQL or Valkey appeared on $new: ${absent[*]}"
fi
# The repair run installs cron and writes /etc/cron.allow and /etc/at.allow,
# root only (OQ1).
allow=()
for f in /etc/cron.allow /etc/at.allow; do
	[[ $(in_c stat -c '%U %a' "$f" 2>&1) == "root 644" && $(in_c cat "$f" 2>&1) == root ]] || allow+=("$f is $(in_c stat -c '%U %a' "$f" 2>&1): $(in_c cat "$f" 2>&1 | head -n 3)")
done
in_c dpkg -s cron 2>/dev/null | grep -q '^Status: install ok installed' || allow+=("the cron package isn't installed")
in_c systemctl is-active --quiet cron || allow+=("cron isn't running")
if ((${#allow[@]} == 0)); then
	pass "upgrade: cron runs, and /etc/cron.allow and /etc/at.allow are root's, 0644, naming only root (before: ${allow_before:-neither})"
else
	fail "upgrade: ${allow[*]}"
fi
# A new site on the upgraded server. A release before v0.1.1 leaves no
# uid-highwater.json, so the new site user's uid then comes from
# /etc/passwd alone, above the sites provisioned on $old.
mark_file=without
in_c test -e /var/lib/zimam/uid-highwater.json && mark_file=with
if job=$(submit site.provision "{\"name\":\"up-new\",\"domain\":\"up-new.$E2E_DOMAIN\",\"type\":\"static\"}"); then
	status=$(job_end "$job")
else
	status="not accepted"
fi
code=$(site_status up-new) || code=none
body=$(cat "$E2E_WORK/site.body" 2>/dev/null || true)
if [[ $status == succeeded* && $code == 200 && $body == *"Zimam site up-new is ready."* ]]; then
	pass "upgrade: up-new, provisioned on $new $mark_file uid-highwater.json, answers 200 with its placeholder"
else
	fail "upgrade: provisioning up-new on $new ended $status, and it answered $code: ${body:0:300}"
fi
code=$(curl -sS -m 10 -o /dev/null -w '%{http_code}' --cacert "$E2E_CA" --resolve "$E2E_PANEL:443:$CIP" "https://$E2E_PANEL/admin/login") || code=none
if [[ $code == 200 ]]; then
	pass "upgrade: the panel's /admin/login answers 200"
else
	fail "upgrade: the panel's /admin/login answered $code"
fi
# An allowlist without loopback: the local health check still passes, the
# panel stays closed to everything else, and the owner can still clear the list.
artisan tinker --execute 'app(App\Settings\PanelSettings::class)->setPanelIpAllowlist(["203.0.113.0/24"]);' >/dev/null || fail "allowlist: the list wasn't set"
code=$(in_c curl -sS -k -m 10 -o /dev/null -w '%{http_code}' --resolve "$E2E_PANEL:443:127.0.0.1" "https://$E2E_PANEL/up") || code=none
if [[ $code == 200 ]]; then
	pass "allowlist: GET /up from the server itself answers 200"
else
	fail "allowlist: GET /up from the server itself answered $code"
fi
code=$(in_c curl -sS -k -m 10 -o /dev/null -w '%{http_code}' --resolve "$E2E_PANEL:443:127.0.0.1" "https://$E2E_PANEL/admin/login") || code=none
if [[ $code == 403 ]]; then
	pass "allowlist: /admin/login from the server itself answers 403"
else
	fail "allowlist: /admin/login from the server itself answered $code"
fi
# The output holds the setup link: never print it.
if in_c "$agent" panel setup-link --clear-ip-allowlist >"$E2E_WORK/setup-clear.txt" 2>&1; then
	left=$(artisan tinker --execute 'echo count(app(App\Settings\PanelSettings::class)->panelIpAllowlist());' | tr -dc '0-9')
	if [[ $left == 0 ]]; then
		pass "allowlist: panel setup-link --clear-ip-allowlist exits 0 and the list is empty"
	else
		fail "allowlist: the list still holds $left entries after --clear-ip-allowlist"
	fi
else
	fail "allowlist: panel setup-link --clear-ip-allowlist failed: $(hide_setup_links "$(tail -n 5 "$E2E_WORK/setup-clear.txt")")"
fi
if in_c "$agent" maintenance >"$E2E_WORK/maintenance.txt" 2>&1; then
	pass "upgrade: zimam-agent maintenance exits 0"
else
	fail "upgrade: zimam-agent maintenance failed: $(tail -n 20 "$E2E_WORK/maintenance.txt")"
fi
# R02-D9: the sites from $old gain no deploy fields. A site below the new
# release's security template version is re-rendered and records the
# current one (R07-D12); any other keeps its version, and nothing of it is
# rendered again.
declare -A tv_want
for site in up-static up-php; do
	tv_want[$site]=${tv_before[$site]}
	if ((tv_before[$site] < tv_security)); then
		tv_want[$site]=$tv_current
	fi
	problems=$(in_c python3 -I -c '
import json, sys
st = json.load(open(sys.argv[1]))
bad = []
if st.get("template_version") != int(sys.argv[2]):
    bad.append("template_version is %r, want %s" % (st.get("template_version"), sys.argv[2]))
bad += ["%s is %r" % (k, st[k]) for k in ("repository", "releases", "keep_releases") if k in st]
print("; ".join(bad))' "/var/lib/zimam/sites/$site.json" "${tv_want[$site]}" 2>&1) || problems="unreadable: $problems"
	if [[ -z $problems ]]; then
		pass "upgrade: $site's state has template_version ${tv_want[$site]} (was ${tv_before[$site]}), without repository, releases or keep_releases"
	else
		fail "upgrade: $site's state on $new: $problems"
	fi
done
# Template version 4 (R07-D14) changes a PHP site's vhost and pool, version 5
# its pool only, and version 6 every site's vhost; the log rules render as
# before.
rerendered() {
	local site=up-php
	[[ $1 == *up-static* ]] && site=up-static
	local want=${tv_want[$site]} was=${tv_before[$site]}
	case $1 in
	*/pool.d/*) ((was < 5 && want >= 5)) ;;
	*/sites-available/zimam-up-php.conf) ((was < 4 && want >= 4 || was < 6 && want >= 6)) ;;
	*/sites-available/*) ((was < 6 && want >= 6)) ;;
	*) false ;;
	esac
}
rendered_after=$(in_c sha256sum "${rendered[@]}" 2>&1) || true
for f in "${rendered[@]}"; do
	was=$(hash_of "$rendered_before" "$f")
	now=$(hash_of "$rendered_after" "$f")
	if rerendered "$f"; then
		if [[ -n $now && $now != "$was" ]]; then
			pass "upgrade: $f was re-rendered from the security templates"
		else
			fail "upgrade: $f wasn't re-rendered on $new: sha256 ${was:-none} before, ${now:-none} after"
		fi
	elif [[ -n $was && $now == "$was" ]]; then
		pass "upgrade: $f is byte for byte as on $old"
	else
		fail "upgrade: $f changed on $new: sha256 ${was:-none} before, ${now:-none} after"
	fi
done
if ((tv_security >= 4)); then
	if in_c grep -qx 'listen.owner = root' "/etc/php/$php/fpm/pool.d/zimam-up-php.conf" &&
		[[ $(in_c stat -c '%a %U:%G' /etc/nginx/zimam/up-static/security.conf) == "640 root:www-data" ]]; then
		pass "upgrade: up-php's socket belongs to root and security.conf is 0640 root:www-data"
	else
		fail "upgrade: the security templates didn't reach the sites from $old"
	fi
fi
sock_owner=$(in_c stat -c '%a %U:%G' "$php_sock" 2>&1) || true
if [[ $sock_owner == "660 root:www-data" ]]; then
	pass "upgrade: up-php's running socket went back to root"
else
	fail "upgrade: up-php's running socket is '$sock_owner', want 660 root:www-data"
fi
# A site from before the GitHub connection stays on its deploy key.
if [[ $E2E_TARGET == lxd ]]; then
	listed=$(request site.list '{}' | e2e_jq "[s.get('github') for s in d['data']['sites'] if s['name'] == '$repo_site']") || listed=unreadable
	has_github=$(in_c python3 -I -c 'import json, sys; print("github" in json.load(open(sys.argv[1])))' "/var/lib/zimam/sites/$repo_site.json") || has_github=unreadable
	if [[ $has_github == False && $listed == '[None]' ]]; then
		pass "upgrade: $repo_site's state has no github, and site.list gives none"
	else
		fail "upgrade: $repo_site's state has github: $has_github; site.list gives $listed"
	fi
	key=$(in_c sha256sum "$repo_key" "$repo_key.pub") || key=unreadable
	if [[ $key == "$repo_key_before" ]]; then
		pass "upgrade: $repo_site's deploy key is the same file with the same content"
	else
		fail "upgrade: $repo_site's deploy key changed: $repo_key_before before, $key after"
	fi
	deploys up-2
fi
end=$(audit_lines)
before=$(bootstrap_steps 0 "$first")
after=$(bootstrap_steps "$mark" "$end")
if has_steps "$before" panel-release setup-link; then
	pass "audit: the install of $old left cli:root bootstrap entries: $before"
else
	fail "audit: the install of $old left cli:root bootstrap entries for '$before', want panel-release and setup-link"
fi
if has_steps "$after" panel-release setup-link; then
	pass "audit: the upgrade to $new left cli:root bootstrap entries: $after"
else
	fail "audit: the upgrade to $new left cli:root bootstrap entries for '$after', want panel-release and setup-link"
fi
errors=$(audit_log | sed -n "$((mark + 1)),${end}p" | python3 -I -c '
import json, sys
n = 0
for line in sys.stdin:
    try:
        e = json.loads(line)
    except ValueError:
        n += 1
        continue
    n += e.get("actor") == "cli:root" and e.get("outcome") != "ok"
print(n)') || errors="unreadable"
if ((end <= mark)); then
	fail "audit: the upgrade added no audit entry (lines $mark to $end)"
elif [[ $errors == 0 ]]; then
	pass "audit: no cli:root entry of the upgrade failed"
else
	fail "audit: $errors cli:root entries of the upgrade failed: $(audit_since "$mark")"
fi

# 4b. The panel backup $old made restores on $new (v0.9.0 D9): the panel
# database lacks this release's tables, which the restore migrates, and the
# site up-new that came after the backup is taken from the server.
if [[ -n $bk_old ]]; then
	id=$(submit panel.restore "{\"plan\":\"$bk_plan\",\"backup\":\"$bk_old\"}") || die "FAIL restore: panel.restore wasn't accepted on $new"
	status=$(job_end "$id" 1800)
	if [[ $status == succeeded* ]]; then
		pass "restore: panel.restore of $bk_old, made by $old, succeeded on $new"
	else
		fail "restore: panel.restore of $bk_old, made by $old, ended $status on $new"
	fi
	names=$(panel_sql 'select name from sites order by name' | e2e_jq '" ".join(r["name"] for r in d)')
	column=$(panel_sql "select dflt_value from pragma_table_info('sites') where name = 'redirect_aliases'" | e2e_jq 'd[0]["dflt_value"].strip(chr(39)) if d else "none"')
	code=$(curl -sS -m 10 -o /dev/null -w '%{http_code}' --cacert "$E2E_CA" --resolve "$E2E_PANEL:443:$CIP" "https://$E2E_PANEL/admin/login") || code=none
	if [[ $names == *up-new* && $names == *up-static* && $names == *up-php* && $column == 1 && $code == 200 ]]; then
		pass "restore: the panel lists $names, sites.redirect_aliases (default $column) is there, and /admin/login answers 200"
	else
		fail "restore: the panel lists '$names', redirect_aliases default '$column', /admin/login answered $code"
	fi
	check_sites "after the restore on $new"
	row_source=$(repo_row source)
	row_fingerprint=$(repo_row deploy_key_fingerprint)
	if [[ $names == *$repo_site* && $row_source == deploy_key && $row_fingerprint == "$repo_fingerprint" ]]; then
		pass "restore: the panel's row for $repo_site says deploy_key, with its key's fingerprint"
	else
		fail "restore: the panel's row for $repo_site says source '$row_source', fingerprint '$row_fingerprint', want deploy_key and $repo_fingerprint"
	fi
fi

# 5. The previous release again: D25 refuses to move the server back.
mark=$(audit_lines)
E2E_DIST=$prev/dist bash "$E2E_ROOT/e2e/scripts/serve-release.sh"
code=$(installer downgrade)
installed=$(in_c "$agent" version)
# The previous release's installer words D25 its own way: up to v0.6.0 it
# names the newer agent, from v0.7.0 it passes on zimam-agent version
# --at-least's reason.
if [[ $code != 0 ]] && grep -qF -e "runs zimam-agent $new, which is newer than release $old" \
	-e "can't move to release $old: zimam-agent $old is older than $new" "$E2E_WORK/install.downgrade.err" &&
	[[ $installed == "$new" && $(audit_lines) == "$mark" ]]; then
	pass "refuses a downgrade: the installer for $old exited $code, and $new stays installed"
else
	fail "refuses a downgrade: the installer for $old exited $code; the agent reports $installed; the audit log grew by $(($(audit_lines) - mark)) lines"
fi
check_sites "after the refused downgrade"
exit "$failed"
