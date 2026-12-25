# shellcheck shell=bash disable=SC2034 # the probes that source this use its settings
# Sourced by the probes (design §14.4): sending raw lines to the agent with
# probeclient in the container, and reading the audit log's new entries.
# shellcheck source=../scripts/common.sh
source "$(dirname "${BASH_SOURCE[0]}")/../scripts/common.sh"

PROBECLIENT=/usr/local/bin/probeclient
SOCKET=/run/zimam/agent.sock
# A ULID, as request and job ids must be.
ULID=01JBX7Q3A1B2C3D4E5F6G7H8J9
failed=0

pass() { echo "PASS  $*"; }
fail() {
	echo "FAIL  $*"
	failed=1
}

# sent <command> [code] notes that this probe sends the command, and the error
# code it expects, for run-all.sh's check against inventory.json.
sent() {
	if [[ -n ${E2E_PROBES_SENT:-} ]]; then echo "${0##*/} $*" >>"$E2E_PROBES_SENT"; fi
}

# skip <why> ends a probe that can't run on a VPS. In LXD every probe runs.
skip() {
	[[ $E2E_TARGET == vps ]] || die "${0##*/} didn't run: $*"
	echo "SKIP  $*"
	sent skipped
	exit 0
}

audit_lines() {
	in_c bash -c 'wc -l </var/log/zimam/audit.log'
}

# audit_since prints the entries after the first $1 lines.
audit_since() {
	in_c tail -n "+$(($1 + 1))" /var/log/zimam/audit.log
}

# field reads one top-level field of the JSON object on stdin.
field() {
	python3 -I -c 'import json, sys; v = json.load(sys.stdin).get(sys.argv[1]); print("" if v is None else v)' "$1"
}

# The envelope fields every probe request shares.
env_ok="\"v\":1,\"id\":\"$ULID\",\"actor\":\"probe\""

# request <command> <params> sends one request as zimam and prints the reply.
request() {
	sent "$1"
	printf '%s\n' "{$env_ok,\"command\":\"$1\",\"params\":$2}" | bash "$E2E_ROOT/e2e/scripts/as.sh" zimam "$PROBECLIENT" "$SOCKET"
}

# submit <command> <params> sends a job and prints its id, or fails with
# the reply when it isn't accepted.
submit() {
	local reply
	reply=$(request "$1" "$2")
	python3 -I -c 'import json, sys; r = json.load(sys.stdin); assert r["type"] == "accepted"; print(r["job"])' <<<"$reply" 2>/dev/null || {
		echo "e2e: $1 wasn't accepted: $reply" >&2
		return 1
	}
}

# job_end <job> [seconds] waits for the job to end (job.status reconciles a
# dead unit) and prints "<status> <message>", or "unfinished" after the
# wait (240 s by default).
job_end() {
	local job=$1 end=$((SECONDS + ${2:-240})) status
	while ((SECONDS < end)); do
		status=$(request job.status "{\"job\":\"$job\"}" | python3 -I -c 'import json, sys; d = json.load(sys.stdin)["data"]; print(d["status"], d.get("message") or "")')
		case $status in
		succeeded* | failed* | cancelled*)
			echo "$status"
			return 0
			;;
		esac
		sleep 2
	done
	echo unfinished
}

# job_log <job> prints the end of a failed job's log on stderr, before the
# caller dies: the status alone rarely says why.
job_log() {
	echo "e2e: the end of job $1's log:" >&2
	in_c tail -n 60 "/var/log/zimam/jobs/$1.log" >&2 || true
}

# job_ok <status> <job> <message> returns when the status says succeeded.
# Otherwise it prints the job's log and dies with the message.
job_ok() {
	[[ $1 == succeeded* ]] || {
		job_log "$2"
		die "$3"
	}
}

# run_job <command> <params> submits a job and waits for it to succeed.
run_job() {
	local job status
	job=$(submit "$1" "$2") || die "$1 wasn't accepted"
	status=$(job_end "$job")
	job_ok "$status" "$job" "$1 ended $status"
}

# has_field <prefix> reads an error reply on stdin and succeeds when one of
# its fields starts with the prefix.
has_field() {
	python3 -I -c 'import json, sys; f = json.load(sys.stdin).get("fields") or {}; sys.exit(0 if any(k.startswith(sys.argv[1]) for k in f) else 1)' "$1"
}

# probe <name> <code> <request> [field] sends the request as one line. With
# a field, the reply must name it (or a field under it) as the bad one.
probe() {
	local name=$1 code=$2 req=$3 want=${4:-} before reply entries
	if [[ $req =~ \"command\":\"([a-z0-9._]+)\" ]]; then sent "${BASH_REMATCH[1]}" "$code"; fi
	before=$(audit_lines)
	reply=$(printf '%s\n' "$req" | bash "$E2E_ROOT/e2e/scripts/as.sh" zimam "$PROBECLIENT" "$SOCKET") || {
		fail "$name: probeclient failed"
		return
	}
	if [[ $(wc -l <<<"$reply") == 1 && $(field type <<<"$reply") == error && $(field code <<<"$reply") == "$code" ]] &&
		{ [[ -z $want ]] || has_field "$want" <<<"$reply"; }; then
		pass "$name answers $code${want:+ for $want}"
	else
		fail "$name answers ${reply:0:300}"
	fi
	# zimam-maintenance.timer may fire meanwhile; its entry isn't the probe's.
	entries=$(audit_since "$before" | { grep -v '"actor":"cli:root","command":"maintenance"' || true; })
	if [[ $(wc -l <<<"$entries") == 1 && $(field outcome <<<"$entries") == "error:$code" ]]; then
		pass "$name leaves one error:$code entry"
	else
		fail "$name leaves: ${entries:0:500}"
	fi
}

# e2e_jq <expression> [args...] evaluates the expression on the JSON on
# stdin, as d; the arguments are sys.argv[2:].
e2e_jq() {
	python3 -I -c 'import json, sys; d = json.load(sys.stdin); print(eval(sys.argv[1]))' "$@"
}

# e2e_data <command> <params> sends a read and prints its data, or dies.
e2e_data() {
	local reply
	reply=$(request "$1" "$2")
	python3 -I -c 'import json, sys; r = json.load(sys.stdin); assert r["type"] == "result", r; print(json.dumps(r["data"]))' <<<"$reply" ||
		die "FAIL $1 answered: ${reply:0:300}"
}

# e2e_job <command> <params> [seconds] runs a job, dies unless it succeeds, and
# prints its result as JSON.
e2e_job() {
	local id status
	id=$(submit "$1" "$2") || die "FAIL $1 wasn't accepted"
	status=$(job_end "$id" "${3:-900}")
	job_ok "$status" "$id" "FAIL $1 ended $status"
	request job.status "{\"job\":\"$id\"}" | e2e_jq 'json.dumps(d["data"]["result"])'
}

# rcl runs the agent's pinned rclone in the container, with its config and
# its environment.
rcl() {
	# shellcheck disable=SC2016 # expanded by the container's bash
	in_c env -i PATH=/usr/sbin:/usr/bin:/sbin:/bin LANG=C.UTF-8 bash -c \
		'r=(/usr/local/lib/zimam/rclone/rclone-*); exec "${r[0]}" --config /etc/zimam/backup/rclone.conf --low-level-retries 3 "$@"' rcl "$@"
}

# forge_part <folder> <manifest part> <object> <file> puts the file on the
# destination as the backup's object and rewrites the manifest's entry for
# the part to the file's size and SHA-256. The folder is
# "<destination>:<plan>/<backup>"; the object is the part's name there, such
# as panel.tar.gz.
forge_part() {
	local dir=$1 part=$2 object=$3 file=$4 manifest
	rcl rcat "$dir/$object" <"$file" || die "$object wasn't uploaded to $dir"
	manifest=$(rcl cat "$dir/manifest.json") || die "the manifest of $dir wasn't read"
	manifest=$(with_part "$manifest" "$part" "$file") || die "the manifest of $dir wasn't rewritten"
	rcl rcat "$dir/manifest.json" <<<"$manifest" || die "the manifest of $dir wasn't uploaded"
}

# forge_record <plan>/<backup> <part> <file> rewrites the part's entry in the
# server's own run record to the file's size and SHA-256. A panel restore
# checks the part against that record, so a probe of a later check needs it.
forge_record() {
	local path=/var/lib/zimam/backups/${1%/*}/runs/${1#*/}.json record
	record=$(in_c cat "$path") || die "$path wasn't read"
	record=$(with_part "$record" "$2" "$3") || die "$path wasn't rewritten"
	in_c tee "$path" <<<"$record" >/dev/null || die "$path wasn't written"
}

# with_part <json> <part> <file> prints a manifest or run record with the
# part's entry set to the file's size and SHA-256.
with_part() {
	python3 -I -c '
import hashlib, json, sys
m = json.loads(sys.argv[1])
data = open(sys.argv[3], "rb").read()
parts = [p for p in m["parts"] if p["part"] == sys.argv[2]]
if len(parts) != 1:
    sys.exit("no part " + sys.argv[2])
parts[0]["bytes"], parts[0]["sha256"] = len(data), hashlib.sha256(data).hexdigest()
print(json.dumps(m))' "$1" "$2" "$3"
}
