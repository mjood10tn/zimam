#!/usr/bin/env bash
# create.sh <key artifact> creates the real server one run tests
# (e2e/vps/README.md): a Hetzner Cloud server from the Ubuntu 26.04 image
# for E2E_GOARCH (amd64 or arm64), labelled zimam-vps=<E2E_VPS_TAG>, that
# takes the SSH key the testing job made (OQ16). <key artifact> is that
# job's vps-pubkey artifact as handoff.sh saved it; hcloud.py reads the key
# from it in memory. With VPS_OWNER_SSH_PUBKEY set, the server takes the
# owner's key too. create.sh holds no private key and never logs in: it
# waits for SSH with ssh-keyscan, fetches Let's Encrypt's staging roots and
# checks them against the pins in STAGING_ROOT_SHA256, and waits for
# sslip.io to answer the test names. Writes what the testing job needs under
# $E2E_WORK/access/, all of it public (R08-D11): state.env, staging-roots.pem,
# known_hosts, and vps.env with the settings for GITHUB_ENV. vps.yml uploads
# that directory as vps-server-<E2E_VPS_TAG>, and attach.sh picks it up in
# the job that builds and tests, which has no token. Needs HCLOUD_TOKEN.
set -Eeuo pipefail

: "${E2E_WORK:?}" "${E2E_GOARCH:?amd64 or arm64}" "${E2E_VPS_TAG:?}" "${HCLOUD_TOKEN:?}" "${STAGING_ROOT_SHA256:?}"
artifact=${1:?the vps-pubkey artifact handoff.sh saved}
here=$(cd "$(dirname "$0")" && pwd)
log() { printf '== %s\n' "$*" >&2; }
die() {
	printf 'e2e: %s\n' "$*" >&2
	exit 1
}

access=$E2E_WORK/access
mkdir -p "$access"
python3 -I "$here/hcloud.py" create "$E2E_VPS_TAG" "$E2E_GOARCH" "$artifact" >"$E2E_WORK/server.env"
# shellcheck source=/dev/null
source "$E2E_WORK/server.env"
domain=${IPV4//./-}.sslip.io
cat >"$access/vps.env" <<EOF
E2E_TARGET=vps
E2E_SSH=root@$IPV4
E2E_DOMAIN=$domain
EOF
log "server $SERVER_ID ($SERVER_TYPE, $LOCATION, $IMAGE): $IPV4, $IPV6; names under $domain"

# The host keys the server shows first, so the testing job checks them
# instead of accepting whatever answers. Only a key line counts: ssh-keyscan
# can print a banner comment before sshd sends its keys.
end=$((SECONDS + 300))
until ssh-keyscan -q -T 10 "$IPV4" >"$access/known_hosts" 2>/dev/null; grep -q '^[^#]' "$access/known_hosts"; do
	((SECONDS < end)) || die "no SSH on $IPV4 after 5 minutes"
	sleep 5
done
log "SSH answers"
# CLIENT, this host's address as the server sees it, is added by attach.sh
# in the job that tests: that job runs on another runner.
printf 'BRIDGE=127.0.0.1\nCIP=%s\nCIP6=%s\n' "$IPV4" "$IPV6" >"$access/state.env"

roots=$access/staging-roots.pem
: >"$roots"
for name in letsencrypt-stg-root-x1 letsencrypt-stg-root-x2; do
	curl -fsS -o "$E2E_WORK/$name.pem" "https://letsencrypt.org/certs/staging/$name.pem"
	sum=$(sha256sum "$E2E_WORK/$name.pem" | cut -d' ' -f1)
	grep -qx "$sum" <<<"$STAGING_ROOT_SHA256" || die "$name.pem has SHA-256 $sum, not one of the pinned"
	cat "$E2E_WORK/$name.pem" >>"$roots"
done
log "Let's Encrypt's staging roots match their pins"

for name in panel static php84 php85; do
	end=$((SECONDS + 120))
	until [[ $(getent ahostsv4 "$name.$domain" | awk 'NR == 1 { print $1 }') == "$IPV4" ]]; do
		((SECONDS < end)) || die "$name.$domain doesn't resolve to $IPV4"
		sleep 5
	done
done
log "sslip.io answers the test names"
