#!/usr/bin/env bash
# The panel restore's archive probe (v0.9.0, D8, D9 step 2), as zimam
# through the agent, against the S3 destination scenarios/v05-backups.sh
# leaves. The panel part of a backup must hold folders and one regular
# .sqlite file and nothing else, and be the one the server recorded when it
# made the backup. The probe backs the panel up once, puts other archives on
# the destination in its place (the manifest rewritten to their size and
# SHA-256), and restores each: a well-formed one the server's run record
# doesn't know, then, with the record rewritten too, an archive with a
# symlink, one with two database files and one with a FIFO. Each restore
# fails before the panel stops, naming what is wrong and saying nothing was
# restored, and audited once as error:conflict. The live
# database stays the same file (its inode, its owner, its mode) with the
# same accounts, the restore folder is as it was, and the panel answers. A
# checksum of database.sqlite itself can't be compared: the panel's queue
# and scheduler write to it all the time, and SQLite folds the write-ahead
# log in whenever it likes; the swap would have moved the file, which the
# inode shows. The plan goes at the end.
# shellcheck source=lib.sh
source "$(dirname "$0")/lib.sh"
load_state

if [[ $E2E_TARGET != lxd || ! -f $E2E_WORK/v05/secrets ]]; then
	echo "SKIP  panel-restore-archive.sh needs v05-backups.sh's destination (LXD only)"
	exit 0
fi

plan=probe-pr
db=/home/zimam/panel/shared/database.sqlite
dir=$E2E_WORK/panel-restore-archive
rm -rf "$dir"
mkdir -p "$dir"

e2e_job backup.plan "{\"id\":\"$plan\",\"destination\":\"s3\",\"panel\":true,\"schedule\":\"weekly sun 05:30\",\"retention\":{\"keep_last\":1}}" >/dev/null ||
	die "the probe plan wasn't saved"
backup=$(e2e_job backup.run "{\"plan\":\"$plan\"}" 1800 | e2e_jq 'd["backup"]') || die "the probe plan's run failed"

# archive <kind> <file> writes a gzip tarball with a database file and,
# unless the kind is replaced, the member that breaks the rule.
archive() {
	python3 -I -c '
import io, sys, tarfile

kind, out = sys.argv[1:3]
header = b"SQLite format 3\0" + b"\0" * 84
with tarfile.open(out, "w:gz") as t:
    d = tarfile.TarInfo("panel/shared")
    d.type = tarfile.DIRTYPE
    d.mode = 0o755
    t.addfile(d)
    f = tarfile.TarInfo("panel/shared/zimam-backup.sqlite")
    f.size = len(header)
    t.addfile(f, io.BytesIO(header))
    if kind == "replaced":
        sys.exit()
    extra = tarfile.TarInfo({"symlink": "panel/shared/link.sqlite", "twofiles": "panel/shared/second.sqlite", "fifo": "panel/shared/pipe"}[kind])
    if kind == "symlink":
        extra.type, extra.linkname = tarfile.SYMTYPE, "/etc/passwd"
    elif kind == "fifo":
        extra.type = tarfile.FIFOTYPE
    else:
        extra.size = len(header)
    t.addfile(extra, io.BytesIO(header) if kind == "twofiles" else None)' "$1" "$2"
}

state() {
	in_c stat -c '%i %U:%G %a' "$db"
	panel_sql 'select id, email, password, app_authentication_secret from users'
	in_c ls -la "/home/zimam/panel/shared/restore" 2>&1 || true
	in_c cat /var/lib/zimam/panel-restore.json 2>&1 || true
}
before=$(state)
sum_before=$(in_c sha256sum "$db" | cut -d' ' -f1)

for kind in replaced symlink twofiles fifo; do
	archive "$kind" "$dir/$kind.tar.gz"
	forge_part "s3:$plan/$backup" panel panel.tar.gz "$dir/$kind.tar.gz"
	reason="this server recorded"
	if [[ $kind != replaced ]]; then
		reason="nothing else"
		forge_record "$plan/$backup" panel "$dir/$kind.tar.gz"
	fi
	mark=$(audit_lines)
	id=$(submit panel.restore "{\"plan\":\"$plan\",\"backup\":\"$backup\"}") || {
		fail "$kind: the restore wasn't accepted"
		continue
	}
	status=$(job_end "$id" 300)
	entries=$(audit_since "$mark" | grep -F "\"job\":\"$id\"" | { grep -v '"outcome":"accepted"' || true; })
	if [[ $status == failed* && $status == *"$reason"* && $status == *"nothing was restored"* &&
		$(wc -l <<<"$entries") == 1 && $(field outcome <<<"$entries") == error:conflict ]]; then
		pass "the $kind archive is refused, audited once as error:conflict: ${status:0:160}"
	else
		fail "the $kind archive: the restore ended '$status'; audit: ${entries:0:300}"
	fi
	if [[ $(state) == "$before" ]]; then
		pass "after the $kind archive: database.sqlite is the same file, the accounts, the restore folder and the record are as before"
	else
		fail "after the $kind archive the panel changed: $(diff <(echo "$before") <(state) | head -n 10)"
	fi
done

up=$(curl -sS -m 10 -o /dev/null -w '%{http_code}' --cacert "$E2E_CA" --resolve "$E2E_PANEL:443:$CIP" "https://$E2E_PANEL/up") || up=none
if [[ $up == 200 ]]; then
	pass "the panel answers /up with 200 (database.sqlite's checksum: ${sum_before:0:12} before, $(in_c sha256sum "$db" | cut -c1-12) after, as the panel writes to it)"
else
	fail "the panel's /up answers $up"
fi

e2e_job backup.plan.delete "{\"plan\":\"$plan\"}" >/dev/null || fail "the probe plan wasn't deleted"
rm -rf "$dir"
exit "$failed"
