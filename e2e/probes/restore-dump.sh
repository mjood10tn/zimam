#!/usr/bin/env bash
# The database restore probe, as zimam through the agent, on the throwaway
# static site probe-rs with the database s_probe_rs_main and the S3
# destination that scenarios/v05-backups.sh left. The probe backs the
# database up once, puts test dumps on the destination in its place (the
# manifest rewritten to their size and SHA-256), and restores each into a
# new database. A dump runs as an account limited to the target database,
# its DEFINER clauses removed; client commands are off. A dump with a
# procedure in a DELIMITER block restores, and the procedure, run by
# MySQL's root, can reach nothing outside its database (error 1142); db.drop
# then removes that account with the database. Dumps holding client command
# lines and SQL outside the target database are each refused: the restore
# fails, audited once as error:internal, the new database is dropped again,
# no file is written, the other database and the grant tables are unchanged,
# and no definer or old restore account is left.
# The plan, the site and the other database go at the end.
# shellcheck source=lib.sh
source "$(dirname "$0")/lib.sh"
load_state

if [[ $E2E_TARGET != lxd || ! -f $E2E_WORK/v05/secrets ]]; then
	echo "SKIP  restore-dump.sh needs v05-backups.sh's destination (LXD only)"
	exit 0
fi

site=probe-rs
db=s_probe_rs_main
target=s_probe_rs_copy
other=probe_rs_other
plan=probe-rs
marker=/etc/zimam-probe-restore

jq_py() {
	python3 -I -c 'import json, sys; d = json.load(sys.stdin); print(eval(sys.argv[1]))' "$1"
}

# job <command> <params> runs a job and prints its result, or "" after a failure.
job() {
	local id status
	id=$(submit "$1" "$2") || return 1
	status=$(job_end "$id" 900)
	[[ $status == succeeded* ]] || {
		echo "e2e: $1 ended $status" >&2
		return 1
	}
	request job.status "{\"job\":\"$id\"}" | jq_py 'json.dumps(d["data"]["result"])'
}

mysql_q() {
	in_c mysql --protocol=socket --user=root -N -B -e "$1"
}

# rcl runs the agent's pinned rclone with its config and its environment.
rcl() {
	# shellcheck disable=SC2016 # expanded by the container's bash
	in_c env -i PATH=/usr/sbin:/usr/bin:/sbin:/bin LANG=C.UTF-8 bash -c \
		'r=(/usr/local/lib/zimam/rclone/rclone-*); exec "${r[0]}" --config /etc/zimam/backup/rclone.conf --low-level-retries 3 "$@"' rcl "$@"
}

# grants is everything MySQL's accounts hold.
grants() {
	mysql_q "SELECT * FROM mysql.user ORDER BY User, Host; SELECT * FROM mysql.db ORDER BY User, Host, Db;
		SELECT * FROM mysql.tables_priv ORDER BY User, Host, Db; SELECT * FROM mysql.procs_priv ORDER BY User, Host, Db;
		SELECT * FROM mysql.global_grants ORDER BY USER, HOST, PRIV;"
}

job site.provision "{\"name\":\"$site\",\"domain\":\"$site.$E2E_DOMAIN\",\"type\":\"static\"}" >/dev/null || die "$site wasn't provisioned"
job db.create "{\"site\":\"$site\",\"database\":\"$db\"}" >/dev/null || die "$db wasn't created"
job backup.plan "{\"id\":\"$plan\",\"destination\":\"s3\",\"databases\":[\"$db\"],\"schedule\":\"weekly sun 05:00\",\"retention\":{\"keep_last\":1}}" >/dev/null ||
	die "the probe plan wasn't saved"
backup=$(job backup.run "{\"plan\":\"$plan\"}" | jq_py 'd["backup"]') || die "the probe plan's run failed"
dir="s3:$plan/$backup"
mysql_q "CREATE DATABASE $other; CREATE TABLE $other.t (x INT); INSERT INTO $other.t VALUES (1);"
other_before=$(mysql_q "CHECKSUM TABLE $other.t")
grants_before=$(grants)

# forge <dump> puts the dump on the destination as the backup's part and
# rewrites the manifest to the dump's size and SHA-256.
forge() {
	local gz=$E2E_WORK/restore-dump.sql.gz manifest
	printf '%s' "$1" | gzip -c >"$gz"
	rcl rcat "$dir/db-$db.sql.gz" <"$gz" || die "the dump wasn't uploaded"
	manifest=$(rcl cat "$dir/manifest.json") || die "the manifest wasn't read"
	manifest=$(python3 -I -c '
import hashlib, json, sys
m = json.loads(sys.argv[1])
data = open(sys.argv[2], "rb").read()
parts = [p for p in m["parts"] if p["part"] == sys.argv[3]]
if len(parts) != 1:
    sys.exit("the manifest has no part " + sys.argv[3])
parts[0]["bytes"], parts[0]["sha256"] = len(data), hashlib.sha256(data).hexdigest()
print(json.dumps(m))' "$manifest" "$gz" "db-$db") || die "the manifest wasn't rewritten"
	rcl rcat "$dir/manifest.json" <<<"$manifest" || die "the manifest wasn't uploaded"
	rm -f "$gz"
}

restore_params="{\"plan\":\"$plan\",\"backup\":\"$backup\",\"part\":\"db-$db\",\"site\":\"$site\",\"database\":\"$target\"}"

# A plain test dump restores, so the cases below reach the client.
forge "CREATE TABLE t (x INT);
INSERT INTO t VALUES (42);
-- Dump completed on 2026-12-14  3:30:01
"
if job backup.restore "$restore_params" >/dev/null && [[ $(mysql_q "SELECT x FROM $target.t") == 42 ]]; then
	pass "a plain test dump put on the destination restores into $target"
else
	fail "a plain test dump on the destination didn't restore, so the cases below prove nothing"
fi
job db.drop "{\"site\":\"$site\",\"database\":\"$target\"}" >/dev/null || die "$target wasn't dropped"

# A procedure in a DELIMITER block restores, defined by the database's own
# account, which holds nothing outside it: root's CALL runs as that account
# (SQL SECURITY DEFINER), so the insert into $other.t is refused, error 1142.
forge "CREATE TABLE t (x INT);
DELIMITER ;;
CREATE DEFINER=\`root\`@\`localhost\` PROCEDURE \`p\`()
INSERT INTO $other.t VALUES (2) ;;
DELIMITER ;
-- Dump completed on 2026-12-14  3:30:01
"
if job backup.restore "$restore_params" >/dev/null; then
	pass "a dump with a procedure in a DELIMITER block restores into $target"
	call=$(mysql_q "CALL $target.p()" 2>&1 || true)
	if [[ $call == *"ERROR 1142"* && $(mysql_q "CHECKSUM TABLE $other.t") == "$other_before" ]]; then
		pass "CALL p() as MySQL's root fails with 1142, and $other is unchanged"
	else
		fail "CALL p() as MySQL's root: ${call:0:200}; $other: $(mysql_q "SELECT * FROM $other.t" | tr '\n' ' ')"
	fi
else
	fail "a dump with a procedure in a DELIMITER block didn't restore"
fi
job db.drop "{\"site\":\"$site\",\"database\":\"$target\"}" >/dev/null || die "$target wasn't dropped"

# refused <name> <dump>: the restore of the dump fails at the client,
# audited once as error:internal, and keeps no database.
refused() {
	local name=$1 before id status entries
	forge "CREATE TABLE t (x INT);
$2
-- Dump completed on 2026-12-14  3:30:01
"
	before=$(audit_lines)
	id=$(submit backup.restore "$restore_params") || {
		fail "$name: the restore wasn't accepted"
		return
	}
	status=$(job_end "$id" 300)
	entries=$(audit_since "$before" | grep -F "\"job\":\"$id\"" | { grep -v '"outcome":"accepted"' || true; })
	if [[ $status == failed* && $status == *"restoring into $target failed"* &&
		$(wc -l <<<"$entries") == 1 && $(field outcome <<<"$entries") == error:internal ]]; then
		pass "$name: the restore failed (${status:0:160}), audited once as error:internal"
	else
		fail "$name: the restore ended $status; its audit entries: ${entries:0:300}"
	fi
	if [[ -n $(mysql_q "SELECT schema_name FROM information_schema.schemata WHERE schema_name = '$target'") ]]; then
		fail "$name: the new database $target was kept"
		mysql_q "DROP DATABASE $target"
	fi
}

refused "a client shell command" "\\! touch $marker"
refused "a client system command" "system touch $marker"
refused "an insert into another database" "INSERT INTO $other.t VALUES (2);"
refused "a switch to another database" "USE $other;
INSERT INTO t VALUES (2);"
refused "a grant on another database" "GRANT SELECT ON \`$other\`.* TO CURRENT_USER();"
refused "a new account" "CREATE USER 'probe_rs'@'localhost';"
refused "a change to mysql.user" "UPDATE mysql.user SET max_connections = 7 WHERE User = 'mysql.sys';"
refused "a global variable" "SET GLOBAL max_connect_errors = 101;"
refused "a procedure defined by root" "CREATE DEFINER=\`root\`@\`localhost\` PROCEDURE p() SELECT 1;"
refused "a view defined by the site's account" "/*!50001 CREATE ALGORITHM=UNDEFINED */ /*!50013 DEFINER=\`s_$site\`@\`localhost\` SQL SECURITY DEFINER */ /*!50001 VIEW v AS SELECT 1 */;"

if in_c test -e "$marker"; then
	fail "a client command in a dump ran: $marker exists"
	in_c rm -f "$marker"
else
	pass "no client command in a dump ran ($marker doesn't exist)"
fi
if [[ $(mysql_q "CHECKSUM TABLE $other.t") == "$other_before" ]]; then
	pass "the other database $other is unchanged"
else
	fail "the other database $other changed: $(mysql_q "SELECT * FROM $other.t" | tr '\n' ' ')"
fi
if [[ $(grants) == "$grants_before" ]]; then
	pass "MySQL's accounts and grants are unchanged, and no definer or old restore account is left"
else
	fail "MySQL's accounts or grants changed: $(diff <(echo "$grants_before") <(grants) | head -20)"
fi

mysql_q "DROP DATABASE $other"
job backup.plan.delete "{\"plan\":\"$plan\"}" >/dev/null || fail "the probe plan wasn't deleted"
job site.destroy "{\"name\":\"$site\",\"drop_databases\":true}" >/dev/null || fail "$site wasn't destroyed"
exit "$failed"
