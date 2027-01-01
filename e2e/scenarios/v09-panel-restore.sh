#!/usr/bin/env bash
# v0.9.0's panel restore (design D7 to D10), through the socket as zimam
# (probeclient), against the S3 destination v05-backups.sh leaves. LXD only.
# The browser half is e2e/browser/panel-restore.spec.ts (--project
# v09-restore), which calls the phases named below.
#   prepare   the panel gets the destination's and the plan's rows, a
#             site only it knows (pr-ghost, not on the server), and the
#             plan "pr" backs up the panel's database: backup B1. Then the
#             panel gains a notification channel and the server a site
#             (pr-new) and a backup plan (pr-late) that B1 knows nothing of,
#             and the server loses the plan pr-gone, which B1 still has.
#             The panel's GitHub account pr-github-gone, which B1 has, is
#             disconnected and pr-github-late connected: rows only, since
#             the restore never asks GitHub.
#   socket    1. a panel.restore is refused while another job runs;
#             2. B1 is restored through the socket. While it runs site.list
#                is still answered (the artisan process reads it), and a
#                job is refused as busy. Afterwards: the channel is gone,
#                pr-new is in the panel (imported from the server), pr-ghost
#                is gone, the plan pr-late is in the panel and pr-gone is
#                gone (backup.plans), the GitHub accounts are those from
#                just before the restore, the backup's run is listed again, the banner is
#                set, the record says done, the kept database is there, the
#                database file is zimam's 0600, and the panel and its units
#                are up. The wall time is printed;
#             3. the undo puts the channel back;
#             4. a backup whose panel database another install made (a
#                key that isn't this panel's) is refused, the panel unchanged;
#             5. with the panel's after-restore command made to fail, a
#                restore ends failed, the database from before is back and
#                the panel answers.
#   reset     drop what a run left (pr-new, the channel), then prepare
#   tamper, untamper                  make after-restore fail, and mend it
#   assert-restored, assert-original  the panel holds B1's database (no
#                                     channel), or the one from before it
#   all       prepare and socket
# shellcheck source=../probes/lib.sh
source "$(dirname "$0")/../probes/lib.sh"
load_state

[[ $E2E_TARGET == lxd && -f $E2E_WORK/v05/secrets ]] || {
	echo "SKIP  v09-panel-restore needs v05-backups.sh's destination (LXD only)"
	exit 0
}
# shellcheck source=/dev/null
source "$E2E_WORK/sinks/sinks.env"

plan="pr"
channel=e2e-restore
new=pr-new
ghost=pr-ghost
late=pr-late
gone=pr-gone
github_gone=pr-github-gone
github_late=pr-github-late
restore_dir=/home/zimam/panel/shared/restore
aftercmd=/home/zimam/panel/current/app/Console/Commands/AfterRestore.php
dir=$E2E_WORK/v09
mkdir -p "$dir"
chmod 0700 "$dir"

# panel_run <php code> [args...] runs code in the panel's application, as zimam.
panel_run() {
	# shellcheck disable=SC2016 # PHP's variables
	lxc exec "$E2E_CONTAINER" --cwd /home/zimam/panel/current --env HOME=/home/zimam -- runuser -u zimam -- "$(panel_php)" -r \
		'require "vendor/autoload.php"; $app = require "bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();'"$1" -- "${@:2}"
}

channels() { panel_sql 'select name from notification_channels order by name' | e2e_jq '" ".join(r["name"] for r in d)'; }
sites() { panel_sql 'select name from sites order by name' | e2e_jq '" ".join(r["name"] for r in d)'; }
banner() { panel_sql "select value from settings where key = 'panel_restore'" | e2e_jq 'd[0]["value"] if d else ""'; }
runs() { panel_sql 'select backup_id from backup_runs order by backup_id' | e2e_jq '" ".join(r["backup_id"] for r in d)'; }
plans() { panel_sql 'select key from backup_plans order by key' | e2e_jq '" ".join(r["key"] for r in d)'; }
accounts() { panel_sql 'select account_login from github_connections order by account_login' | e2e_jq '" ".join(r["account_login"] for r in d)'; }
# connect_account <login> <id>: a connected GitHub account, as far as the panel's database goes.
connect_account() {
	# shellcheck disable=SC2016 # PHP's variables
	panel_run 'App\Models\GithubConnection::updateOrCreate(["account_id" => (int) $argv[2]], ["app_id" => (int) $argv[2], "client_id" => "e2e", "slug" => $argv[1],
		"html_url" => "https://github.com/apps/".$argv[1], "account_login" => $argv[1], "account_type" => "Organization",
		"private_key" => "e2e", "webhook_secret" => "e2e", "installation_id" => (int) $argv[2], "repository_selection" => "all", "checked_at" => now()]);' "$1" "$2"
}
disconnect_account() {
	# shellcheck disable=SC2016 # PHP's variables
	panel_run 'App\Models\GithubConnection::where("account_login", $argv[1])->delete();' "$1"
}
# fingerprint is what a failed or refused restore must leave as it was.
fingerprint() {
	channels
	sites
	banner
	accounts
	panel_sql 'select id, email, password, app_authentication_secret from users'
	in_c ls "$restore_dir" 2>/dev/null || true
}

panel_up() {
	curl -sS -m 10 -o /dev/null -w '%{http_code}' --cacert "$E2E_CA" --resolve "$E2E_PANEL:443:$CIP" "https://$E2E_PANEL/up"
}

# panel_ok <what> checks the panel and its units are up, and the database file is zimam's, 0600.
panel_ok() {
	local up units
	up=$(panel_up) || up=none
	units=$(in_c systemctl is-active zimam-panel-queue.service zimam-panel-scheduler.timer zimam-maintenance.timer | tr '\n' ' ')
	[[ $up == 200 ]] || die "FAIL $1: /up answers $up"
	[[ $units == "active active active " ]] || die "FAIL $1: the panel's units are $units"
	[[ $(in_c stat -c '%a %U:%G' /home/zimam/panel/shared/database.sqlite) == "600 zimam:zimam" ]] ||
		die "FAIL $1: database.sqlite is $(in_c stat -c '%a %U:%G' /home/zimam/panel/shared/database.sqlite)"
	[[ $(panel_sql 'pragma integrity_check') == '[{"integrity_check":"ok"}]' ]] || die "FAIL $1: the database fails its integrity check"
	pass "$1: /up answers 200, the queue, scheduler and maintenance run, database.sqlite is zimam's 0600 and intact"
}

# refused <command> <params> <message part> expects a busy refusal naming the part.
refused() {
	local reply
	reply=$(request "$1" "$2")
	[[ $(field type <<<"$reply") == error && $(field code <<<"$reply") == busy && $(field message <<<"$reply") == *"$3"* ]] ||
		die "FAIL $1 answered ${reply:0:300}, want busy ($3)"
}

backup_id() { cat "$dir/backup"; }

prepare() {
	# The panel's rows for what the socket made: a destination and a plan,
	# so its Backups page lists the plan's runs. pr-ghost is a site the panel
	# has and the server doesn't.
	# shellcheck disable=SC2016 # PHP's variables
	panel_run '
		$dest = App\Models\BackupDestination::updateOrCreate(["key" => "s3"], ["type" => "s3", "status" => "active",
			"settings" => ["endpoint" => $argv[1], "region" => "us-east-1", "bucket" => $argv[2], "prefix" => "servers/e2e"]]);
		App\Models\BackupPlan::updateOrCreate(["key" => "pr"], ["backup_destination_id" => $dest->id, "schedule" => "weekly sun 06:00",
			"retention" => ["keep_last" => 6], "include_panel" => true, "status" => "active"]);
		App\Models\BackupPlan::updateOrCreate(["key" => "pr-gone"], ["backup_destination_id" => $dest->id, "schedule" => "weekly sun 07:00",
			"retention" => ["keep_last" => 1], "include_panel" => true, "status" => "active"]);
		App\Models\Site::updateOrCreate(["name" => "pr-ghost"], ["type" => "static", "status" => "active"]);' "$S3_ENDPOINT" "$S3_BUCKET"
	connect_account "$github_gone" 900001
	e2e_job backup.plan "{\"id\":\"$plan\",\"destination\":\"s3\",\"panel\":true,\"schedule\":\"weekly sun 06:00\",\"retention\":{\"keep_last\":6}}" >/dev/null
	e2e_job backup.plan "{\"id\":\"$gone\",\"destination\":\"s3\",\"panel\":true,\"schedule\":\"weekly sun 07:00\",\"retention\":{\"keep_last\":1}}" >/dev/null
	local result backup
	result=$(e2e_job backup.run "{\"plan\":\"$plan\"}" 1800)
	backup=$(e2e_jq 'd["backup"]' <<<"$result")
	[[ $(e2e_jq '",".join(p["part"] for p in d["parts"])' <<<"$result") == panel ]] || die "FAIL the plan's run holds: $result"
	printf '%s\n' "$backup" >"$dir/backup"
	pass "plan $plan ran: backup $backup holds the panel part"

	# What B1 knows nothing of.
	# shellcheck disable=SC2016 # PHP's variables
	panel_run 'App\Models\NotificationChannel::create(["type" => "email", "name" => $argv[1], "settings" => ["to" => "owner@zimam.test"], "events" => ["backup"], "enabled" => true]);' "$channel"
	disconnect_account "$github_gone"
	connect_account "$github_late" 900002
	e2e_job site.provision "{\"name\":\"$new\",\"domain\":\"$new.$E2E_DOMAIN\",\"type\":\"static\"}" >/dev/null
	e2e_job backup.plan "{\"id\":\"$late\",\"destination\":\"s3\",\"panel\":true,\"schedule\":\"weekly sun 06:15\",\"retention\":{\"keep_last\":1}}" >/dev/null
	e2e_job backup.plan.delete "{\"plan\":\"$gone\"}" >/dev/null
	[[ $(channels) == *"$channel"* && $(sites) != *"$new"* && $(sites) == *"$ghost"* ]] || die "FAIL the panel before the restore: channels '$(channels)', sites '$(sites)'"
	[[ $(plans) == *"$gone"* && $(plans) != *"$late"* ]] || die "FAIL the panel's plans before the restore: $(plans), want $gone and not $late"
	[[ $(accounts) == *"$github_late"* && $(accounts) != *"$github_gone"* ]] || die "FAIL the panel's GitHub accounts before the restore: $(accounts)"
	pass "after $backup: the panel has the channel $channel and the site $ghost, and doesn't know the site $new that the server has"
}

# during_loop <file> <job> reads site.list and offers a job for as long as
# the restore job runs: what the agent answers while the restore holds its
# lock. An answer counts only if the restore was still running after it.
# This relies on the restore lasting long enough for one pass of the loop
# (8 s on the test VM): a restore that ends first fails the check below
# that site.list was answered at least once.
during_loop() {
	local file=$1 job=$2 reply
	while [[ $(request job.status "{\"job\":\"$job\"}" | e2e_jq 'd["data"]["status"]') == running ]]; do
		reply=$(request site.list '{}' 2>&1) || reply=failed
		echo "list $(field type <<<"$reply" 2>/dev/null || echo unparsed)" >>"$file"
		reply=$(request e2e.sleep '{"seconds":1,"subject":"v09-during"}' 2>&1) || reply=failed
		if [[ $(request job.status "{\"job\":\"$job\"}" | e2e_jq 'd["data"]["status"]') == running ]]; then
			echo "job $(field type <<<"$reply" 2>/dev/null || echo unparsed) $(field code <<<"$reply" 2>/dev/null || true)" >>"$file"
		fi
		sleep 0.2
	done
}

socket() {
	local backup id status start took record kept log
	backup=$(backup_id)
	[[ -n $backup ]] || die "no backup: run the prepare phase first"
	[[ $(channels) == *"$channel"* ]] || die "FAIL the panel has no channel $channel: run prepare first"

	# 1. A restore beside a running job is refused.
	id=$(submit e2e.sleep '{"seconds":20,"subject":"v09-first"}') || die "FAIL e2e.sleep wasn't accepted"
	refused panel.restore "{\"plan\":\"$plan\",\"backup\":\"$backup\"}" "Wait for e2e.sleep"
	status=$(job_end "$id" 60)
	[[ $status == succeeded* ]] || die "FAIL e2e.sleep ended $status"
	pass "panel.restore is refused as busy while another job runs"

	# 2. The restore.
	local before
	before=$(fingerprint)
	rm -f "$dir/during.txt"
	start=$SECONDS
	id=$(submit panel.restore "{\"plan\":\"$plan\",\"backup\":\"$backup\"}") || die "FAIL panel.restore wasn't accepted"
	during_loop "$dir/during.txt" "$id" &
	local looper=$!
	status=$(job_end "$id" 1800)
	took=$((SECONDS - start))
	wait "$looper" || true
	log=$(in_c cat "/var/log/zimam/jobs/$id.log" 2>&1 || true)
	job_ok "$status" "$id" "FAIL panel.restore of $backup ended $status"
	printf '%s\n' "$took" >"$dir/wall"
	pass "panel.restore of $backup succeeded in $took s (the 1800 s limit is provisional)"
	[[ $(grep -c '^list result' "$dir/during.txt") -ge 1 ]] || die "FAIL no site.list was answered while the restore ran: $(sort "$dir/during.txt" | uniq -c)"
	pass "while it ran, site.list was answered $(grep -c '^list result' "$dir/during.txt") times ($(grep -c '^list' "$dir/during.txt") asked); other jobs: $(grep '^job' "$dir/during.txt" | sort | uniq -c | tr '\n' ';')"
	grep -q '^job error busy' "$dir/during.txt" || die "FAIL no job was refused as busy while the restore ran: $(grep '^job' "$dir/during.txt" | sort | uniq -c)"
	! grep -q '^job accepted' "$dir/during.txt" || die "FAIL a job was accepted while the restore ran"
	[[ $log == *"Taking the panel's sites, databases and services from the server"* && $log == *"Waiting for the panel to answer"* ]] || die "FAIL the job's log doesn't show the reconcile and the wait: ${log: -600}"
	pass "the restore's log shows the reconcile and the wait: $(tail -n 1 <<<"$log")"

	assert_restored "$backup"
	record=$(in_c cat /var/lib/zimam/panel-restore.json)
	kept=$(request job.status "{\"job\":\"$id\"}" | e2e_jq 'd["data"]["result"]["kept"]')
	[[ $(e2e_jq 'd["outcome"] + " " + d["backup"] + " " + d["kept"]' <<<"$record") == "done $backup $kept" ]] || die "FAIL the record: $record, want done $backup $kept"
	[[ $(in_c ls "$restore_dir" | tr '\n' ' ') == "$kept " ]] || die "FAIL the restore folder holds: $(in_c ls "$restore_dir" | tr '\n' ' '), want $kept alone"
	pass "the record says done with $kept, which alone is in the restore folder"
	panel_ok "after the restore"

	# 3. The undo.
	start=$SECONDS
	id=$(submit panel.restore '{"undo":true}') || die "FAIL the undo wasn't accepted"
	status=$(job_end "$id" 1800)
	job_ok "$status" "$id" "FAIL the undo ended $status"
	pass "the undo succeeded in $((SECONDS - start)) s"
	assert_original
	[[ $(e2e_jq 'd["outcome"]' <<<"$(in_c cat /var/lib/zimam/panel-restore.json)") == undone ]] || die "FAIL the record after the undo: $(in_c cat /var/lib/zimam/panel-restore.json)"
	panel_ok "after the undo"
	before=$(fingerprint)

	# 4. A backup of another install's panel.
	foreign "$before"

	# 5. A restore that fails after the swap.
	tamper
	id=$(submit panel.restore "{\"plan\":\"$plan\",\"backup\":\"$backup\"}") || {
		untamper
		die "FAIL panel.restore wasn't accepted"
	}
	status=$(job_end "$id" 1800)
	untamper
	[[ $status == failed* && $status == *"e2e: forced failure"* && $status == *"database from before is back"* ]] || die "FAIL the restore with a failing after-restore ended: $status"
	[[ $(fingerprint | grep -v '^before-') == "$(grep -v '^before-' <<<"$before")" ]] || die "FAIL the failed restore changed the panel"
	[[ $(e2e_jq 'd["outcome"]' <<<"$(in_c cat /var/lib/zimam/panel-restore.json)") == failed ]] || die "FAIL the record after the failed restore: $(in_c cat /var/lib/zimam/panel-restore.json)"
	panel_ok "after the failed restore"
	pass "a restore whose after-restore failed ended failed ($status), the database from before is back, and the record says failed"
}

# assert_restored [backup]: the panel holds the restored database, with the
# server's changes.
assert_restored() {
	local backup=${1:-$(backup_id)} b
	[[ $(channels) != *"$channel"* ]] || die "FAIL the channel $channel is still there after the restore: $(channels)"
	[[ $(sites) == *"$new"* && $(sites) != *"$ghost"* ]] || die "FAIL the sites after the restore: $(sites), want $new and not $ghost"
	b=$(banner)
	[[ $(e2e_jq 'd["backup"] + " " + str(d["undo"])' <<<"$b") == "$backup False" ]] || die "FAIL the banner: $b"
	[[ $b == *"$new"* && $b == *"$ghost"* ]] || die "FAIL the banner doesn't name $new and $ghost: $b"
	[[ $b != *"to compare them"* ]] || die "FAIL the reconcile couldn't read the kept database: $b"
	[[ $(plans) == *"$late"* && $(plans) != *"$gone"* ]] || die "FAIL the plans after the restore: $(plans), want $late and not $gone"
	[[ $(accounts) == *"$github_late"* && $(accounts) != *"$github_gone"* ]] || die "FAIL the GitHub accounts after the restore: $(accounts), want $github_late and not $github_gone"
	[[ $b == *"$github_late"* && $b == *"$github_gone"* ]] || die "FAIL the banner doesn't name the GitHub accounts $github_late and $github_gone: $b"
	[[ $(runs) == *"$backup"* ]] || die "FAIL the restored panel doesn't list the run $backup: $(runs)"
	pass "restored: no channel, $new imported, $ghost removed, the plan $late added, $gone removed, the GitHub account $github_late kept and $github_gone not brought back, the banner names $backup, both sites and both accounts, run $backup listed"
}

# assert_original: the panel holds the database from before the restore.
assert_original() {
	[[ $(channels) == *"$channel"* ]] || die "FAIL the channel $channel isn't back: $(channels)"
	[[ $(sites) == *"$new"* && $(sites) != *"$ghost"* ]] || die "FAIL the sites after the undo: $(sites), want $new and not $ghost"
	[[ $(plans) == *"$late"* && $(plans) != *"$gone"* ]] || die "FAIL the plans after the undo: $(plans), want $late and not $gone"
	[[ $(accounts) == *"$github_late"* && $(accounts) != *"$github_gone"* ]] || die "FAIL the GitHub accounts after the undo: $(accounts), want $github_late and not $github_gone"
	pass "the database from before: the channel $channel is back, $new is there, and so is the GitHub account $github_late"
}

# Before it fails, the panel is down for 10 s and then refuses every address
# but one for 8 s, as a backup with another allowlist would: each is longer
# than the restore page waits between two looks at whether it is back.
tamper() {
	in_c cp -p "$aftercmd" /root/AfterRestore.php.e2e
	# shellcheck disable=SC2016 # PHP's variables, in Python's
	in_c python3 -I -c '
import sys
p = sys.argv[1]
s = open(p).read()
old = "$changes = $sites->run("
assert old in s
open(p, "w").write(s.replace(old, "sleep(10); $settings->setPanelIpAllowlist([\"192.0.2.1\"]); sleep(8); throw new \\RuntimeException(\"e2e: forced failure\"); " + old))' "$aftercmd"
}

untamper() {
	in_c test -e /root/AfterRestore.php.e2e && in_c cp -p /root/AfterRestore.php.e2e "$aftercmd" && in_c rm -f /root/AfterRestore.php.e2e
	! in_c grep -q 'e2e: forced failure' "$aftercmd" || die "FAIL $aftercmd still fails on purpose"
}

# foreign <fingerprint>: a backup whose panel database was made under another
# key (a reinstalled panel) is refused before anything changes. The server's
# run record is rewritten with the part, so the refusal is the key's.
foreign() {
	local result backup id status other=pr-foreign
	e2e_job backup.plan "{\"id\":\"$other\",\"destination\":\"s3\",\"panel\":true,\"schedule\":\"weekly sun 06:30\",\"retention\":{\"keep_last\":1}}" >/dev/null
	result=$(e2e_job backup.run "{\"plan\":\"$other\"}" 1800)
	backup=$(e2e_jq 'd["backup"]' <<<"$result")
	in_c rm -rf /tmp/v09-foreign
	in_c install -d -o zimam -m 0700 /tmp/v09-foreign
	artisan zimam:snapshot-db /tmp/v09-foreign/database.sqlite >/dev/null
	# The admin's authenticator secret, sealed the way Laravel seals it, but
	# with a key this panel doesn't have.
	# shellcheck disable=SC2016 # PHP's variables
	lxc exec "$E2E_CONTAINER" --env HOME=/home/zimam -- runuser -u zimam -- "$(panel_php)" -r '
		$pdo = new PDO("sqlite:/tmp/v09-foreign/database.sqlite", null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
		$key = random_bytes(32);
		$iv = random_bytes(16);
		$value = openssl_encrypt(str_repeat("A", 32), "aes-256-cbc", $key, 0, $iv);
		$payload = base64_encode(json_encode(["iv" => base64_encode($iv), "value" => $value, "mac" => hash_hmac("sha256", base64_encode($iv).$value, $key), "tag" => ""]));
		$pdo->prepare("update users set app_authentication_secret = ?, app_authentication_recovery_codes = null")->execute([$payload]);'
	in_c tar -czf /tmp/v09-foreign/panel.tar.gz -C /tmp/v09-foreign database.sqlite
	in_c cat /tmp/v09-foreign/panel.tar.gz >"$dir/foreign.tar.gz"
	in_c rm -rf /tmp/v09-foreign
	forge_part "s3:$other/$backup" panel panel.tar.gz "$dir/foreign.tar.gz"
	forge_record "$other/$backup" panel "$dir/foreign.tar.gz"
	rm -f "$dir/foreign.tar.gz"
	id=$(submit panel.restore "{\"plan\":\"$other\",\"backup\":\"$backup\"}") || die "FAIL the restore of the foreign backup wasn't accepted"
	status=$(job_end "$id" 600)
	[[ $status == failed* && $status == *"another Zimam install"* ]] || die "FAIL the restore of a backup from another install ended: $status"
	[[ $(fingerprint) == "$1" ]] || die "FAIL the refused restore changed the panel"
	e2e_job backup.plan.delete "{\"plan\":\"$other\"}" >/dev/null
	panel_ok "after the refused foreign backup"
	pass "backup $backup, whose panel database another key sealed, is refused: ${status:0:200}"
}

case ${1:-all} in
reset)
	# For a rerun after the panel was left restored: drop what the last run
	# made, then prepare again.
	if [[ $(e2e_data site.list '{}' | e2e_jq 'any(s["name"] == sys.argv[2] for s in d["sites"])' "$new") == True ]]; then
		e2e_job site.destroy "{\"name\":\"$new\"}" >/dev/null
	fi
	if [[ $(e2e_data backup.plans '{}' | e2e_jq 'any(p["id"] == sys.argv[2] for p in d["plans"])' "$late") == True ]]; then
		e2e_job backup.plan.delete "{\"plan\":\"$late\"}" >/dev/null
	fi
	# shellcheck disable=SC2016 # PHP's variables
	panel_run 'App\Models\NotificationChannel::where("name", $argv[1])->delete(); App\Models\Site::where("name", $argv[2])->delete(); App\Models\BackupPlan::where("key", $argv[3])->delete();' "$channel" "$new" "$late"
	disconnect_account "$github_late"
	prepare
	;;
prepare) prepare ;;
socket) socket ;;
all)
	prepare
	socket
	;;
tamper) tamper ;;
untamper) untamper ;;
assert-restored) assert_restored ;;
assert-original) assert_original ;;
*) die "unknown phase $1" ;;
esac
exit "$failed"
