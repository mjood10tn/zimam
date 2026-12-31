#!/usr/bin/env bash
# Done-when 11 (design §2, §5.8): the audit re-check. audit.py takes the
# commands and which of them are audited from e2e/probes/inventory.json, which
# a Go test holds to the registry (R10-D6). The scenarios and
# probes before this sent every command but php.uninstall, which runs here on
# PHP 8.3 (installed for it and removed again), and
# backup.destination.delete, which takes v05-backups.sh's SFTP destination
# (on a VPS, where the backup scenario doesn't run, the ten backup commands
# aren't asked for). The ten routine reads run here once each, as zimam, and
# must add no entry, while site.env.read, which returns a secret, adds exactly
# one with its result redacted (R02-D10). Then certbot renews every
# certificate against Pebble, so `hook cert-deployed` runs once per lineage.
# Then audit.py reads the whole audit log: every audited command has its
# submissions and outcomes, every accepted job has exactly one outcome,
# password hashes show as "[redacted]", no successful read is in it, and every
# state-changing command-line run is there as cli:root: each bootstrap step,
# each `panel setup-link`, the hook, and maintenance only when it changed
# something. Also the probes' rejections and the counts the milestone
# scenarios leave, and never a setup link.
# With E2E_PART set (scripts/common.sh), the steps that need another part's
# server are left to it: PHP 8.3, the reads, the .env and the passwords are
# the part "deploys"', the SFTP destination is "backups"' and the renewal is
# "sites"'. Every part checks its own log and leaves $E2E_WORK/audit-counts.json.
# shellcheck source=../probes/lib.sh
source "$(dirname "$0")/../probes/lib.sh"

mark=$(audit_lines)

# job <command> <params> runs a job and prints its id; apt may take minutes.
job() {
	local id status
	id=$(submit "$1" "$2") || die "$1 wasn't accepted"
	status=$(job_end "$id" 900)
	job_ok "$status" "$id" "$1 $2 ended $status"
	echo "$id"
}
if in_part deploys; then
	job php.install '{"version":"8.3"}' >/dev/null
fi
# v0.5.0: the SFTP destination v05-backups.sh left goes here, after the
# probes' snapshots, so backup.destination.delete has run too (LXD only).
if [[ $E2E_TARGET == lxd ]] && in_part backups; then
	job backup.destination.delete '{"id":"sftp"}' >/dev/null
fi
if in_part deploys; then
	uninstall=$(job php.uninstall '{"version":"8.3"}')
	installed=$(request system.status '{}' | python3 -I -c 'import json, sys; print(" ".join(p["version"] for p in json.load(sys.stdin)["data"]["php"]["installed"]))')
	if [[ " $installed " != *" 8.3 "* ]]; then
		pass "php.install and php.uninstall of 8.3 ran; installed now: $installed"
	else
		fail "PHP 8.3 is still installed after php.uninstall: $installed"
	fi

	# The ten routine reads, each answered, none audited.
	before=$(audit_lines)
	reads=(
		'agent.version' '{}'
		'system.status' '{}'
		'system.metrics' '{}'
		'job.status' "{\"job\":\"$uninstall\"}"
		'job.follow' "{\"job\":\"$uninstall\",\"from_offset\":0}"
		'logs.list' '{"source":"site.nginx-access","name":"laravel"}'
		'logs.read' '{"source":"journal.nginx","direction":"back","limit":3}'
		'site.releases' '{"name":"laravel"}'
		'db.list' '{}'
		'site.workers.status' '{"name":"laravel"}'
	)
	for ((i = 0; i < ${#reads[@]}; i += 2)); do
		reply=$(request "${reads[i]}" "${reads[i + 1]}")
		# job.follow sends the job's log lines first; the result comes last.
		if python3 -I -c 'import json, sys; r = json.loads(sys.stdin.read().splitlines()[-1]); sys.exit(0 if r["type"] == "result" and r["ok"] else 1)' <<<"$reply" 2>/dev/null; then
			pass "${reads[i]} answered"
		else
			fail "${reads[i]} answered ${reply:0:300}"
		fi
	done
	if [[ $(audit_lines) == "$before" ]]; then
		pass "the ten reads added no audit entry"
	else
		fail "the reads added: $(audit_since "$before")"
	fi

	# site.env.read returns the .env, a secret: it is audited, once, with the
	# params and the result, whose content shows as "[redacted]" (R02-D10).
	before=$(audit_lines)
	reply=$(request site.env.read '{"name":"laravel"}')
	app_key=$(python3 -I -c 'import json, re, sys; r = json.load(sys.stdin); print(re.search(r"^APP_KEY=(.+)$", r["data"]["content"], re.M).group(1))' <<<"$reply" 2>/dev/null || true)
	entries=$(audit_since "$before")
	if [[ -z $app_key ]]; then
		fail "site.env.read answered ${reply:0:100}…"
	elif [[ $(wc -l <<<"$entries") == 1 && $entries != *"$app_key"* ]] &&
		python3 -I -c 'import json, sys; e = json.loads(sys.argv[1]); sys.exit(0 if e["command"] == "site.env.read" and e["outcome"] == "ok" and e["params"] == {"name": "laravel"} and e["result"]["content"] == "[redacted]" else 1)' "$entries"; then
		pass "site.env.read answered the .env and left one ok entry, its content \"[redacted]\""
	else
		fail "site.env.read left: ${entries//$app_key/<APP_KEY>}"
	fi
	# The panel keeps no .env either: the marker the browser saved in it is in
	# no agent_actions or agent_jobs row.
	marker=$(cat "$E2E_WORK/v02-env-marker" 2>/dev/null || true)
	if [[ -z $marker ]]; then
		fail "no .env marker from the v02-deploy browser run"
	elif panel_sql 'select * from agent_actions' | grep -qF "$marker" || panel_sql 'select * from agent_jobs' | grep -qF "$marker"; then
		fail "the panel's agent_actions or agent_jobs hold the .env's E2E_GREETING"
	else
		pass "the panel's agent_actions and agent_jobs hold nothing of the saved .env"
	fi

	# The passwords the panel made for the sites' MySQL and Valkey users (saved
	# by the databases browser run) are in no agent_actions or agent_jobs row.
	passwords=("$E2E_WORK"/v03/*.pw*)
	if [[ ! -f ${passwords[0]} ]]; then
		fail "no passwords from the databases browser run"
	else
		actions=$(panel_sql 'select * from agent_actions')
		jobs=$(panel_sql 'select * from agent_jobs')
		leaked=0
		for f in "${passwords[@]}"; do
			pw=$(cat "$f")
			if grep -qF "$pw" <<<"$actions" || grep -qF "$pw" <<<"$jobs"; then
				leaked=1
			fi
		done
		if ((leaked)); then
			fail "a MySQL or Valkey password is in the panel's agent_actions or agent_jobs"
		else
			pass "none of the ${#passwords[@]} MySQL and Valkey passwords is in the panel's agent_actions or agent_jobs"
		fi
	fi
fi

if in_part sites; then
	# certbot's renewal confs name Pebble and the hook, but not Pebble's CA,
	# which the agent passes to cert.issue's certbot the same way.
	bundle=$(in_c cat /etc/zimam/agent.json | python3 -I -c 'import json, sys; print(json.load(sys.stdin).get("acme_ca_bundle") or "")')
	lineages=$(in_c bash -c 'cd /etc/letsencrypt/renewal && ls zimam-*.conf' | sed 's/\.conf$//' | LC_ALL=C sort | tr '\n' ' ')
	# On a VPS, Let's Encrypt's staging server may answer "Service busy; retry
	# later." for a while. Any other failure ends the run at once.
	for ((try = 1; ; try++)); do
		in_c env "REQUESTS_CA_BUNDLE=$bundle" certbot renew --force-renewal --no-random-sleep-on-renew >"$E2E_WORK/certbot-renew.txt" 2>&1 && break
		if ((try == 5)) || ! grep -qF 'Service busy; retry later' "$E2E_WORK/certbot-renew.txt"; then
			die "certbot renew failed (try $try): $(tail -n 40 "$E2E_WORK/certbot-renew.txt")"
		fi
		echo "NOTE  the ACME server is busy (try $try of 5); trying again in a minute"
		sleep 60
	done
	hooked=$(audit_since "$mark" | python3 -I -c '
import json, sys
names = set()
for line in sys.stdin:
    e = json.loads(line)
    if e["actor"] == "cli:root" and e["command"] == "hook cert-deployed" and e["outcome"] == "ok":
        names.add(e["params"]["lineage"].rstrip("/").rsplit("/", 1)[-1])
print(" ".join(sorted(names)))')
	if [[ "$hooked " == "$lineages" ]]; then
		pass "certbot renew ran hook cert-deployed for every lineage, audited as cli:root: $hooked"
	else
		fail "hook cert-deployed audited for '$hooked', want '$lineages'"
	fi
fi

audit_log >"$E2E_WORK/audit.log"
# Each part of a split run checks its own log and leaves its counts for
# e2e.yml's last job, which adds the five up; a server with every part checks
# its own counts here.
counts=$E2E_WORK/audit-counts.json
args=("$E2E_WORK/audit.log" "$counts")
if in_part deploys; then
	args+=(--marker "$marker" --saved "$E2E_WORK/v03")
fi
python3 -I "$E2E_ROOT/e2e/scenarios/audit.py" log "${args[@]}" || failed=1
if [[ -z $E2E_PART ]]; then
	python3 -I "$E2E_ROOT/e2e/scenarios/audit.py" totals "$E2E_TARGET" "$counts" || failed=1
fi
exit "$failed"
