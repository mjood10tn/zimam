#!/usr/bin/env bash
# Picks up, in the job that builds and tests (vps.yml), the server create.sh
# made in another job for this job's own key (OQ16): $E2E_WORK/server.zip is
# the artifact vps-server-<E2E_VPS_TAG> as handoff.sh saved it, and the key
# pair is $E2E_WORK/ssh/id_ed25519, made in this job's first step. Unpacks
# the artifact into $E2E_WORK/access, puts known_hosts, staging-roots.pem
# and state.env where the e2e scripts look, and logs in: waits for
# cloud-init, stops apt's own timers and moves them out of the run, so nothing
# upgrades packages under the tests, and adds CLIENT to state.env, this
# host's address as the server sees it, since this job runs on another
# runner than create.sh.
# Prints vps.env, with the key, for GITHUB_ENV. Needs no token.
set -Eeuo pipefail

: "${E2E_WORK:?}"
here=$(cd "$(dirname "$0")" && pwd)
access=$E2E_WORK/access
log() { printf '== %s\n' "$*" >&2; }
die() {
	printf 'e2e: %s\n' "$*" >&2
	exit 1
}

python3 -I -m zipfile -e "$E2E_WORK/server.zip" "$access"
cp "$access/known_hosts" "$access/staging-roots.pem" "$E2E_WORK/"
printf 'E2E_SSH_KEY=%s\n' "$E2E_WORK/ssh/id_ed25519" >>"$access/vps.env"
set -a
# shellcheck source=/dev/null
source "$access/vps.env"
set +a
lxc() { E2E_WORK=$E2E_WORK "$here/lxc-ssh" "$@"; }

end=$((SECONDS + 300))
until lxc exec c -- true 2>/dev/null; do
	((SECONDS < end)) || die "no SSH login to $E2E_SSH after 5 minutes"
	sleep 5
done
log "SSH login works"
lxc exec c -- cloud-init status --wait >/dev/null || log "cloud-init ended with an error; carrying on"
# stdout goes to GITHUB_ENV, so only vps.env may reach it.
lxc exec c -- systemctl stop apt-daily.timer apt-daily-upgrade.timer apt-daily.service apt-daily-upgrade.service unattended-upgrades.service >&2
lxc exec c -- bash -s <"$here/../scripts/park-apt-timers.sh" >&2
lxc exec c -- bash -c 'while pgrep -x "apt|apt-get|dpkg|unattended-upgr" >/dev/null; do sleep 2; done'
log "uname on the server: $(lxc exec c -- uname -m)"
# shellcheck disable=SC2016 # expanded on the server
client=$(lxc exec c -- bash -c 'echo ${SSH_CLIENT%% *}')
[[ -n $client ]] || die "the server didn't report this host's address"
{
	cat "$access/state.env"
	printf 'CLIENT=%s\n' "$client"
} >"$E2E_WORK/state.env"
log "this host is $client to the server"
cat "$access/vps.env"
