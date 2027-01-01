#!/usr/bin/env bash
# Runs the browser tests (e2e/browser) on this host: Playwright's Chromium,
# trusting the run's root (common.sh's E2E_CA) through the NSS database
# Chromium reads. In LXD that is Pebble's issuing root, which changes every
# time Pebble starts, so it is fetched each run; on a VPS, Let's Encrypt's
# staging roots, which create.sh wrote. While the Git host plays github.com
# (githost.sh github-up), its CA is trusted too. Nothing stays trusted after
# the run.
# Arguments go to playwright test: --project recovery for milestone 1,
# --project m2-default for milestone 2.
# shellcheck source=common.sh
source "$(dirname "$0")/common.sh"
load_state

if [[ $E2E_TARGET == lxd ]]; then
	curl -fsS --cacert "$E2E_WORK/pebble/ca.pem" -o "$E2E_CA" "https://localhost:$E2E_PEBBLE_MGMT_PORT/roots/0"
fi
[[ -s $E2E_CA ]] || die "no $E2E_CA"
if ! type -P certutil >/dev/null; then
	as_root apt-get update -qq
	as_root apt-get install -y -qq libnss3-tools >/dev/null
fi
nssdb=$HOME/.pki/nssdb
if [[ ! -f $nssdb/cert9.db ]]; then
	mkdir -p "$nssdb"
	certutil -d "sql:$nssdb" -N --empty-password
fi
# forget removes every entry of this run and of earlier ones.
# certutil -L prints each name, then its trust column. The whole name is matched: another run's can be this one's plus a number.
forget() {
	local nicks nick
	while nicks=$(certutil -d "sql:$nssdb" -L | grep -E "^$E2E_NSS_NICK [0-9]+ +[^ ]+ *$" | sed -E 's/ +[^ ]+ *$//'); do
		while read -r nick; do
			certutil -d "sql:$nssdb" -D -n "$nick" || return
		done <<<"$nicks"
	done
}
forget
trap forget EXIT
# One NSS entry per certificate in the file.
roots=("$E2E_CA")
github_ca=$E2E_WORK/githost/github-ca.pem
[[ ! -f $github_ca ]] || roots+=("$github_ca")
split=$E2E_WORK/ca-split
rm -rf "$split" && mkdir -p "$split"
awk -v dir="$split" '/-----BEGIN CERTIFICATE-----/ { n++ } n { print > (dir "/" n ".pem") }' "${roots[@]}"
for pem in "$split"/*.pem; do
	certutil -d "sql:$nssdb" -A -t "C,," -n "$E2E_NSS_NICK $(basename "$pem" .pem)" -i "$pem"
done

cd "$E2E_ROOT/e2e/browser" || exit
# No package's install script runs here (R07-D16); the browser comes from
# playwright install below.
npm ci --ignore-scripts --no-audit --no-fund
npx playwright install --with-deps chromium
E2E_WORK=$E2E_WORK E2E_DOMAIN=$E2E_DOMAIN E2E_TARGET=$E2E_TARGET E2E_CA=$E2E_CA npx playwright test "$@"
