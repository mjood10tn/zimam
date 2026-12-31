#!/usr/bin/env bash
# v0.5.0's encrypted backups and notifications, through the socket as zimam
# (probeclient) and the panel's own scheduler and queue, against the sinks
# (e2e/sinks: S3 through `rclone serve s3`, SFTP, SMTP). LXD only. On the
# Laravel site "bk" with a database of 200,000 rows and a marker file. In order:
#   1. an S3 destination and an SFTP destination, each tested; the SFTP test
#      pins the sink's host key; the keys read back are the ones sent;
#   2. a plan with bk's files and database and the panel's database runs:
#      three parts, a manifest, one backup listed;
#   3. nothing on the S3 sink is readable: no file or folder name of the
#      site, no SQL keyword, no row text, no SQLite header;
#   4. the database restores into a new database with the same row count,
#      and the files into ~/restores/<backup>/ with the marker's hash. The
#      database also holds a table, a view, a trigger, a procedure and an
#      event made by root: all four objects come back defined by the
#      database's own zimam_d_ account, which is locked, the view counts
#      the rows, the trigger fires and the procedure answers;
#   5. a run whose database has an event with ;; in its code, then one whose
#      mysqldump is killed: each fails, names the database in its run record
#      and leaves a backup of the other parts, which restore, and deletes no
#      older backup;
#   6. with keep_last 2, a whole run keeps the first backup, the only other
#      copy of the database, and a second one leaves two backups;
#   7. the plan's timer runs it (a daily time two minutes ahead), audited
#      as cli:root;
#   8. the SFTP plan runs and lists one backup;
#   9. the panel mails a monitoring warning through the SMTP sink when a
#      test disk passes 85%, and again when it clears.
# Plans, the site and its databases go at the end, and no zimam_d_ account
# stays; the destinations stay for probes/backups.sh.
# shellcheck source=../probes/lib.sh
source "$(dirname "$0")/../probes/lib.sh"
load_state

[[ $E2E_TARGET == lxd ]] || {
	echo "SKIP  v05-backups needs the LXD sinks (e2e/sinks); on a VPS it doesn't run (e2e/README.md)"
	exit 0
}
# shellcheck source=/dev/null
source "$E2E_WORK/sinks/sinks.env"
sinks=$E2E_ROOT/e2e/sinks/sinks.sh

site=bk
user=s_$site
home=/home/$user
db=s_bk_main
restored=s_bk_restored
plan=bk-s3
dir=$E2E_WORK/v05
mkdir -p "$dir"
chmod 0700 "$dir"

jq_py() {
	python3 -I -c 'import json, sys; d = json.load(sys.stdin); print(eval(sys.argv[1]))' "$@"
}

data() {
	local reply
	reply=$(request "$1" "$2")
	python3 -I -c 'import json, sys; r = json.load(sys.stdin); assert r["type"] == "result", r; print(json.dumps(r["data"]))' <<<"$reply" ||
		die "FAIL $1 answered: ${reply:0:300}"
}

# job <command> <params> [seconds] runs a job, dies unless it succeeds, and prints its result.
job() {
	local id status
	id=$(submit "$1" "$2") || die "FAIL $1 wasn't accepted"
	status=$(job_end "$id" "${3:-900}")
	job_ok "$status" "$id" "FAIL $1 ended $status"
	request job.status "{\"job\":\"$id\"}" | jq_py 'json.dumps(d["data"]["result"])'
}

until_true() {
	local end=$((SECONDS + $1))
	shift
	until "$@"; do
		((SECONDS < end)) || return 1
		sleep 3
	done
}

mysql_q() {
	in_c mysql --protocol=socket -N -B -e "$1"
}

backups() {
	data backup.list "{\"plan\":\"$1\"}" | jq_py '" ".join(b["backup"] for b in d["backups"])'
}

secret() {
	python3 -I -c 'import secrets; print(secrets.token_urlsafe(32))'
}

lxc file push -q --mode 0755 "$E2E_WORK/bin/probeclient" "$E2E_CONTAINER$PROBECLIENT"

# The site, its database and a marker file. MySQL comes from v03 in CI.
if [[ $(data system.status '{}' | jq_py '(d.get("services") or {}).get("mysql", {}).get("installed")') != True ]]; then
	job mysql.install '{}' >/dev/null
fi
php=$(data system.status '{}' | jq_py 'd["php"]["default"]')
job site.provision "{\"name\":\"$site\",\"domain\":\"$site.$E2E_DOMAIN\",\"type\":\"laravel\",\"php_version\":\"$php\"}" >/dev/null
job db.create "{\"site\":\"$site\",\"database\":\"$db\"}" >/dev/null
mysql_q "CREATE TABLE $db.items (id INT PRIMARY KEY, note VARCHAR(200));
SET SESSION cte_max_recursion_depth = 300000;
INSERT INTO $db.items WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < 200000)
SELECT i, CONCAT('ZQROWMARK-', i, '-', REPEAT('x', 120)) FROM n;"
# Objects a restore must keep working: made by root, so their definer is
# root@localhost, which a restore never loads. Their code names no database:
# a restore into another database must find its own tables.
mysql_q "USE $db;
CREATE TABLE tw (id INT PRIMARY KEY, n INT);
CREATE TABLE tl (x INT);
INSERT INTO tw VALUES (1, 10);
CREATE VIEW v_tw AS SELECT id, n FROM tw;
CREATE TRIGGER tw_ai AFTER INSERT ON tw FOR EACH ROW INSERT INTO tl VALUES (NEW.id);
CREATE PROCEDURE p_count() SELECT COUNT(*) FROM tw;
CREATE EVENT e_hourly ON SCHEDULE EVERY 1 HOUR DO DELETE FROM tl WHERE x < 0;"
rows=$(mysql_q "SELECT COUNT(*) FROM $db.items")
[[ $rows == 200000 ]] || die "FAIL the table has $rows rows"
marker=ZQFILEMARK$RANDOM$RANDOM
in_c runuser -u "$user" -- bash -c "mkdir -p $home/site/shared/storage/app && printf '%s\n' $marker >$home/site/shared/storage/app/e2e-marker.txt"
marker_sum=$(in_c sha256sum "$home/site/shared/storage/app/e2e-marker.txt" | cut -d' ' -f1)
pass "site $site with $db ($rows rows) and a marker file in shared/storage/app"

# 1. The destinations.
password=$(secret | cut -c1-43)
salt=$(secret | cut -c1-43)
s3="{\"endpoint\":\"$S3_ENDPOINT\",\"region\":\"us-east-1\",\"bucket\":\"$S3_BUCKET\",\"prefix\":\"servers/e2e\",\"access_key_id\":\"$S3_ACCESS\",\"secret_access_key\":\"$S3_SECRET\"}"
job backup.destination "{\"id\":\"s3\",\"type\":\"s3\",\"s3\":$s3,\"encryption_password\":\"$password\",\"encryption_salt\":\"$salt\"}" >/dev/null
job backup.destination.test '{"id":"s3"}' >/dev/null
keys=$(data backup.destination.keys '{"id":"s3"}' | jq_py 'd["encryption_password"] + " " + d["encryption_salt"]')
[[ $keys == "$password $salt" ]] || die "FAIL backup.destination.keys read back other keys"
printf '%s\n%s\n%s\n%s\n' "$password" "$salt" "$S3_ACCESS" "$S3_SECRET" >"$dir/secrets"
pass "the S3 destination saved and tested; its keys read back as sent"

spassword=$(secret | cut -c1-43)
ssalt=$(secret | cut -c1-43)
printf '%s\n%s\n' "$spassword" "$ssalt" >>"$dir/secrets"
pub=$(job backup.destination "{\"id\":\"sftp\",\"type\":\"sftp\",\"sftp\":{\"host\":\"$SINK_ADDRESS\",\"port\":22,\"user\":\"sftpbackup\",\"path\":\"zimam\"},\"encryption_password\":\"$spassword\",\"encryption_salt\":\"$ssalt\"}" | jq_py 'd["public_key"]')
[[ $pub == ssh-ed25519\ * ]] || die "FAIL the SFTP destination's public key: $pub"
bash "$sinks" authorize "$pub"
fingerprint=$(job backup.destination.test '{"id":"sftp"}' | jq_py 'd["host_key_fingerprint"]')
want=$(lxc exec "$E2E_CONTAINER-sinks" -- ssh-keygen -l -f /etc/ssh/ssh_host_ed25519_key.pub | cut -d' ' -f2)
[[ $fingerprint == "$want" ]] || die "FAIL the SFTP test pinned $fingerprint, the sink's ed25519 key is $want"
pass "the SFTP destination: key pair made, test passed, host key $fingerprint pinned"

# 2. A plan with the site's files, its database and the panel's database.
plan_json() {
	echo "{\"id\":\"$plan\",\"destination\":\"s3\",\"sites\":[\"$site\"],\"databases\":[\"$db\"],\"panel\":true,\"schedule\":\"$1\",\"retention\":{\"keep_last\":2}}"
}
job backup.plan "$(plan_json 'weekly sun 03:00')" >/dev/null
first=$(job backup.run "{\"plan\":\"$plan\"}" 21600 | jq_py 'd["backup"] + " " + ",".join(sorted(p["part"] for p in d["parts"]))')
[[ $first == *" db-$db,files-$site,panel" ]] || die "FAIL the run's parts: $first"
first=${first%% *}
[[ $(backups "$plan") == "$first" ]] || die "FAIL backup.list: $(backups "$plan")"
record=$(data backup.runs "{\"plan\":\"$plan\"}" | jq_py '" ".join(r["status"] + ":" + r["trigger"] for r in d["runs"] if r["backup"] == sys.argv[2])' "$first")
[[ $record == "succeeded:panel" ]] || die "FAIL the run record says $record"
pass "plan $plan ran: backup $first with db-$db, files-$site and panel; listed; recorded succeeded"

# 3. Nothing readable on the sink.
files=$(bash "$sinks" s3-files)
[[ $(wc -l <<<"$files") -ge 4 ]] || die "FAIL the S3 sink holds: $files"
for text in "$marker" ZQROWMARK "INSERT INTO" "CREATE TABLE" "Dump completed" "SQLite format 3" e2e-marker storage "$plan" "$first" manifest; do
	found=$(bash "$sinks" s3-grep "$text")
	[[ -z $found ]] || die "FAIL the S3 sink has '$text' in: $found"
	! grep -qF -- "$text" <<<"$files" || die "FAIL an S3 object's name holds '$text': $files"
done
pass "the S3 sink's $(wc -l <<<"$files") objects show no name, row, SQL or SQLite text"

# 4. Restores.
job backup.restore "{\"plan\":\"$plan\",\"backup\":\"$first\",\"part\":\"db-$db\",\"site\":\"$site\",\"database\":\"$restored\"}" >/dev/null
got=$(mysql_q "SELECT COUNT(*) FROM $restored.items")
[[ $got == "$rows" ]] || die "FAIL the restored database has $got rows, want $rows"
pass "db-$db restored into $restored: $got rows"
definer=$(mysql_q "SELECT CONCAT('zimam_d_', LEFT(SHA2('$restored', 256), 24), '@localhost')")
objects=$(mysql_q "SELECT CONCAT('view:', DEFINER) FROM information_schema.VIEWS WHERE TABLE_SCHEMA = '$restored'
UNION ALL SELECT CONCAT('trigger:', DEFINER) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = '$restored'
UNION ALL SELECT CONCAT('routine:', DEFINER) FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = '$restored'
UNION ALL SELECT CONCAT('event:', DEFINER) FROM information_schema.EVENTS WHERE EVENT_SCHEMA = '$restored'" | sort | tr '\n' ' ')
[[ $objects == "event:$definer routine:$definer trigger:$definer view:$definer " ]] ||
	die "FAIL the restored objects (want one of each, defined by $definer): $objects"
[[ $(mysql_q "SELECT account_locked FROM mysql.user WHERE CONCAT(User, '@', Host) = '$definer'") == Y ]] ||
	die "FAIL the account $definer isn't locked"
[[ $(mysql_q "SELECT COUNT(*) FROM $restored.v_tw") == 1 ]] || die "FAIL the restored view doesn't count the table's row"
[[ $(mysql_q "CALL $restored.p_count()") == 1 ]] || die "FAIL the restored procedure doesn't answer 1"
mysql_q "INSERT INTO $restored.tw VALUES (2, 20)"
[[ $(mysql_q "SELECT COUNT(*) FROM $restored.tl") == 1 ]] || die "FAIL the restored trigger didn't fire"
pass "the view, trigger, procedure and event came back defined by $definer (locked); the view counts, the trigger fires, the procedure answers"
folder=$(job backup.restore "{\"plan\":\"$plan\",\"backup\":\"$first\",\"part\":\"files-$site\",\"site\":\"$site\"}" | jq_py 'd["folder"]')
[[ $folder == "$home/restores/$first"* ]] || die "FAIL the files went to $folder"
copy=$(in_c find "$folder" -name e2e-marker.txt)
[[ -n $copy && $(in_c sha256sum "$copy" | cut -d' ' -f1) == "$marker_sum" ]] || die "FAIL the restored marker: '$copy'"
[[ $(in_c stat -c %U "$copy") == "$user" ]] || die "FAIL the restored marker belongs to $(in_c stat -c %U "$copy")"
pass "files-$site restored into $folder, the marker's hash the same, owned by $user"

# 5. A database that can't be dumped leaves its part out of the backup.
# without_db <backups before> dies unless the plan's last run failed, names
# the database, and left a new backup that lists the other parts only.
without_db() {
	local last kept
	last=$(data backup.runs "{\"plan\":\"$plan\"}" | jq_py '(lambda r: r["status"] + " " + ",".join(sorted(p["part"] for p in r["parts"])) + " " + r["backup"] + ": " + r.get("error", ""))(d["runs"][-1])')
	[[ $last == "failed files-$site,panel "*"db-$db"* ]] || die "FAIL the run record without db-$db: $last"
	partial=$(cut -d' ' -f3 <<<"$last")
	partial=${partial%:}
	[[ $(backups "$plan") == "$1 $partial" ]] || die "FAIL want $1 and $partial, backup.list says $(backups "$plan")"
	kept=$(data backup.list "{\"plan\":\"$plan\"}" | jq_py '",".join(sorted(p["part"] for p in d["backups"][-1]["parts"]))')
	[[ $kept == "files-$site,panel" ]] || die "FAIL backup $partial lists $kept"
	pass "$2: the run failed and backup $partial holds the other parts; record: ${last:0:200}"
}
mysql_q "CREATE EVENT $db.e_semi ON SCHEDULE EVERY 1 HOUR DO SELECT 'a;;b'"
id=$(submit backup.run "{\"plan\":\"$plan\"}") || die "FAIL backup.run wasn't accepted"
status=$(job_end "$id" 300)
[[ $status == failed* ]] || die "FAIL the run with a ;; event ended $status"
without_db "$first" "a ;; event"
mysql_q "DROP EVENT $db.e_semi"
folder=$(job backup.restore "{\"plan\":\"$plan\",\"backup\":\"$partial\",\"part\":\"files-$site\",\"site\":\"$site\"}" | jq_py 'd["folder"]')
[[ -n $(in_c find "$folder" -name e2e-marker.txt) ]] || die "FAIL files-$site of $partial has no marker in $folder"
id=$(submit backup.restore "{\"plan\":\"$plan\",\"backup\":\"$partial\",\"part\":\"db-$db\",\"site\":\"$site\",\"database\":\"s_bk_missing\"}") || die "FAIL backup.restore wasn't accepted"
status=$(job_end "$id" 300)
[[ $status == failed*"no part db-$db"* ]] || die "FAIL restoring the part $partial doesn't hold ended $status"
pass "files-$site restored from $partial; db-$db is refused, since it isn't in it"

# A killed mysqldump fails its part too.
semi=$partial
# shellcheck disable=SC2016 # expanded by the container's bash
in_c bash -c 'for _ in $(seq 1200); do pkill -KILL -x mysqldump && exit 0; sleep 0.05; done; exit 1' &
killer=$!
id=$(submit backup.run "{\"plan\":\"$plan\"}") || die "FAIL backup.run wasn't accepted"
status=$(job_end "$id" 900)
wait "$killer" || die "FAIL the test never saw mysqldump to kill it"
[[ $status == failed* ]] || die "FAIL the run with a killed mysqldump ended $status"
without_db "$first $semi" "a killed mysqldump"

# 6. Retention keeps the last 2 backups, and the last 2 copies of each part.
sleep 1
job backup.run "{\"plan\":\"$plan\"}" 21600 >/dev/null
kept=$(backups "$plan")
[[ $(wc -w <<<"$kept") == 3 && $kept == "$first $partial "* ]] || die "FAIL keep_last 2 with one older copy of db-$db ($first): $kept"
sleep 1
job backup.run "{\"plan\":\"$plan\"}" 21600 >/dev/null
kept=$(backups "$plan")
[[ $(wc -w <<<"$kept") == 2 && $kept != *"$first"* && $kept != *"$partial"* ]] || die "FAIL keep_last 2 after two whole backups: $kept"
pass "keep_last 2: $kept"

# 7. The timer: a daily time two minutes ahead, in the server's zone.
at=$(in_c date -d '+2 minutes' +%H:%M)
job backup.plan "$(plan_json "daily $at")" >/dev/null
in_c systemctl is-active --quiet "zimam-backup-$plan.timer" || die "FAIL zimam-backup-$plan.timer isn't active"
# shellcheck disable=SC2329 # called through until_true
timer_ran() {
	[[ $(data backup.runs "{\"plan\":\"$plan\"}" | jq_py '" ".join(r["status"] for r in d["runs"] if r["trigger"] == "timer")') == *succeeded* ]]
}
until_true 600 timer_ran || die "FAIL no timer run of $plan within 10 minutes: $(in_c journalctl -u "zimam-backup-$plan" -n 20 --no-pager)"
# The run's record says succeeded before `zimam-agent backup run` writes its
# audit entry. grep -c reads to the end: -q would stop audit_log halfway,
# which pipefail takes for a failure.
# shellcheck disable=SC2329 # called through until_true
timer_audited() {
	audit_log | grep -c '"actor":"cli:root","command":"backup run"' >/dev/null
}
until_true 60 timer_audited || die "FAIL the timer run isn't audited as cli:root"
pass "the timer ran $plan at $at (plus its random delay), audited as cli:root; kept: $(backups "$plan")"

# 8. The SFTP plan.
job backup.plan "{\"id\":\"bk-sftp\",\"destination\":\"sftp\",\"sites\":[\"$site\"],\"schedule\":\"weekly sun 04:00\",\"retention\":{\"keep_last\":1}}" >/dev/null
job backup.run '{"plan":"bk-sftp"}' 21600 >/dev/null
[[ $(wc -w <<<"$(backups bk-sftp)") == 1 ]] || die "FAIL bk-sftp lists: $(backups bk-sftp)"
pass "plan bk-sftp ran over SFTP and lists one backup"

# 9. A monitoring warning reaches the SMTP sink, and its clear.
fillmount=/mnt/e2e-fill
mkdir -p "$E2E_WORK/fill"
as_root truncate -s 64M "$E2E_WORK/fill.img"
as_root mkfs.ext4 -q -F "$E2E_WORK/fill.img"
as_root mount -o loop "$E2E_WORK/fill.img" "$E2E_WORK/fill"
lxc config device add "$E2E_CONTAINER" e2e-fill disk source="$E2E_WORK/fill" path="$fillmount" >/dev/null
# shellcheck disable=SC2016 # PHP's variables
setup='require "vendor/autoload.php"; $app = require "bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
app(App\Settings\PanelSettings::class)->setSmtp(["host" => $argv[1], "port" => 2525, "security" => "none", "username" => "", "password" => "", "from" => "zimam@zimam.test"]);
App\Models\NotificationChannel::create(["type" => "email", "name" => "e2e", "settings" => ["to" => "owner@zimam.test"], "events" => ["monitoring"], "enabled" => true]);'
lxc exec "$E2E_CONTAINER" --cwd /home/zimam/panel/current --env HOME=/home/zimam -- runuser -u zimam -- "$(panel_php)" -r "$setup" -- "$SINK_ADDRESS"
as_root dd if=/dev/zero of="$E2E_WORK/fill/full" bs=1M count=52 status=none
# shellcheck disable=SC2329 # called through until_true
mailed() {
	# The messages are quoted-printable: a soft line break ("=" at the end of
	# a line) can fall inside the path, so they are decoded before the search.
	bash "$sinks" mail | python3 -I -c 'import quopri, sys; sys.stdout.buffer.write(quopri.decodestring(sys.stdin.buffer.read()))' | grep -q -- "$1"
}
until_true 300 mailed "$fillmount" || die "FAIL no warning mail for $fillmount within 5 minutes: $(bash "$sinks" mail | tail -n 20)"
pass "the warning for $fillmount reached the SMTP sink"
as_root rm "$E2E_WORK/fill/full"
until_true 300 mailed "Cleared: disk:$fillmount" || die "FAIL no clear mail within 5 minutes: $(bash "$sinks" mail | tail -n 20)"
pass "its clear reached the SMTP sink too"
lxc config device remove "$E2E_CONTAINER" e2e-fill >/dev/null
as_root umount "$E2E_WORK/fill"
as_root rm -f "$E2E_WORK/fill.img"

# The plans and the site go; the destinations stay for probes/backups.sh.
job backup.plan.delete "{\"plan\":\"$plan\"}" >/dev/null
job backup.plan.delete '{"plan":"bk-sftp"}' >/dev/null
! in_c test -e "/etc/systemd/system/zimam-backup-$plan.timer" || die "FAIL the timer unit is still there"
job site.destroy "{\"name\":\"$site\",\"drop_databases\":true}" >/dev/null
left=$(mysql_q "SELECT User FROM mysql.user WHERE User LIKE 'zimam\\_d\\_%'" | tr '\n' ' ')
[[ -z $left ]] || die "FAIL a zimam_d_ account is left: $left"
pass "the plans (units gone) and the site with its databases deleted, and no zimam_d_ account left"

exit "$failed"
