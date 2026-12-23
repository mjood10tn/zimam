#!/usr/bin/env bash
# Gives one part of the main run (E2E_PART, README.md "The parts") what the
# scenarios of another part would have left on its server, straight through
# the agent, as zimam. Nothing here is a test: the part that owns a step
# tests it. Every job is sent as the actor "seed", which audit.py leaves out
# of its counts, so a seed never stands in for a scenario that didn't run.
#   deploys   PHP 8.4 as the default, and Node.js 26, which v04-workers.sh
#             leaves for the browser's v04-workers spec
#   backups   PHP 8.4 as the default, and MySQL
#   workers   PHP 8.4 as the default, Valkey, and the S3 destination that
#             v05-backups.sh leaves (the sinks must be up)
#   probes    PHP 8.4 as the default, MySQL and Valkey, that destination,
#             milestone 2's three sites and v0.2.0's "laravel", and php84's
#             rotated access log, made by milestone 3's own m3-logs.sh
#   sites     nothing: it starts from the bare install
# shellcheck source=../probes/lib.sh
source "$(dirname "$0")/../probes/lib.sh"

[[ -n $E2E_PART ]] || die "seed.sh is for one part of the run: set E2E_PART"
[[ $E2E_TARGET == lxd ]] || die "seed.sh is for the LXD run: a VPS run has every part"
# request (lib.sh) sends these fields.
env_ok="\"v\":1,\"id\":\"$ULID\",\"actor\":\"seed\""

lxc file push -q --mode 0755 "$E2E_WORK/bin/probeclient" "$E2E_CONTAINER$PROBECLIENT"

# seed <command> <params> runs a job, or dies; apt may take minutes.
seed() {
	log "seed: $1"
	e2e_job "$1" "$2" 900 >/dev/null
}

php() {
	seed php.install '{"version":"8.4"}'
	seed php.default '{"version":"8.4"}'
}

site() {
	seed site.provision "{\"name\":\"$1\",\"domain\":\"$1.$E2E_DOMAIN\",\"type\":\"$2\"${3:+,\"php_version\":\"$3\"}}"
}

# destination makes the S3 destination "s3" and keeps its secrets where the
# scenarios and probes that use it look for them.
destination() {
	local dir=$E2E_WORK/v05 password salt
	[[ -f $E2E_WORK/sinks/sinks.env ]] || die "no sinks: run sinks/sinks.sh up first"
	# shellcheck source=/dev/null
	source "$E2E_WORK/sinks/sinks.env"
	password=$(python3 -I -c 'import secrets; print(secrets.token_urlsafe(32))')
	salt=$(python3 -I -c 'import secrets; print(secrets.token_urlsafe(32))')
	seed backup.destination "{\"id\":\"s3\",\"type\":\"s3\",\"s3\":{\"endpoint\":\"$S3_ENDPOINT\",\"region\":\"us-east-1\",\"bucket\":\"$S3_BUCKET\",\"prefix\":\"servers/e2e\",\"access_key_id\":\"$S3_ACCESS\",\"secret_access_key\":\"$S3_SECRET\"},\"encryption_password\":\"$password\",\"encryption_salt\":\"$salt\"}"
	seed backup.destination.test '{"id":"s3"}'
	mkdir -p "$dir"
	chmod 0700 "$dir"
	printf '%s\n%s\n%s\n%s\n' "$password" "$salt" "$S3_ACCESS" "$S3_SECRET" >"$dir/secrets"
}

case $E2E_PART in
sites) log "seed: the part sites needs nothing" ;;
deploys)
	php
	seed node.install '{"major":"26"}'
	;;
backups)
	php
	seed mysql.install '{}'
	;;
workers)
	php
	seed valkey.install '{}'
	destination
	;;
probes)
	php
	seed mysql.install '{}'
	seed valkey.install '{}'
	destination
	site static static
	site php84 php 8.4
	site php85 php 8.5
	site laravel laravel 8.4
	bash "$E2E_ROOT/e2e/scenarios/m3-logs.sh" rotate
	;;
esac
echo "seeded the part $E2E_PART"
