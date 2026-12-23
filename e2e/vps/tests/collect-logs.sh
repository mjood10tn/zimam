#!/usr/bin/env bash
# collect-logs.sh on a VPS keeps Playwright's traces and every setup link
# out of the logs, which vps.yml uploads as a public artifact (R08-D11,
# OQ17); in LXD it keeps both. Both keep apt's and dpkg's logs. Run by
# ci.yml's installer job. Nothing is reached: sudo, ssh, lxc and journalctl
# are stubs on PATH, under common.sh's as_root and in_c (which
# collect-logs.sh defines by sourcing it). The ssh and lxc stubs answer the
# Nginx log commands with a setup link and a harmless line, and apt's and
# dpkg's with a line each.
set -Eeuo pipefail

here=$(cd "$(dirname "$0")" && pwd)
t=$(mktemp -d)
trap 'rm -rf "$t"' EXIT
run=
fail() {
	printf 'FAIL  %s\n' "$*" >&2
	[[ -z $run ]] || cat "$run" >&2
	exit 1
}

mkdir "$t/bin"
printf '#!/bin/sh\nexec "$@"\n' >"$t/bin/sudo"
printf '#!/bin/sh\nexit 0\n' >"$t/bin/journalctl"
cat >"$t/bin/ssh" <<'EOF'
#!/bin/sh
case "$*" in
*/var/log/nginx/error.log* | */var/log/nginx/access.log*) printf '%s\n' 'GET /setup/xyz HTTP/2.0' 'GET /up HTTP/2.0' ;;
*/var/log/apt/term.log*) echo 'Setting up mysql-server' ;;
*/var/log/dpkg.log*) echo 'status half-configured mysql-server' ;;
esac
EOF
cp "$t/bin/ssh" "$t/bin/lxc"
chmod +x "$t/bin/"*

link=https://panel.192-0-2-1.sslip.io/setup/0123456789abcdefghijABCDEFGHIJ_-0123456789a
# collect <target> runs collect-logs.sh on a work folder shaped like a failed
# run's, its output in $run (which fail prints), and prints where the logs
# went.
collect() {
	local work=$t/$1
	mkdir -p "$work/playwright/setup-chromium"
	echo trace >"$work/playwright/setup-chromium/trace.zip"
	printf 'Zimam is installed.\n%s\n' "$link" >"$work/install.out"
	printf 'Zimam is upgraded.\n%s\n' "$link" >"$work/install.upgrade.out"
	echo 'a warning' >"$work/install.err"
	PATH=$t/bin:$PATH E2E_TARGET=$1 E2E_WORK=$work E2E_SSH=root@192.0.2.1 \
		bash "$here/../../scripts/collect-logs.sh" >"$run" 2>&1
	echo "$work/logs"
}

packages=(apt-term.txt:'Setting up mysql-server' dpkg.txt:'status half-configured mysql-server')
run=$t/vps/run.log
logs=$(collect vps)
[[ ! -e $logs/playwright ]] || fail "vps: the logs hold playwright/"
! grep -rqF /setup/ "$logs" || fail "vps: the logs hold a setup link: $(grep -rlF /setup/ "$logs")"
for f in install.out:'Zimam is installed.' install.upgrade.out:'Zimam is upgraded.' install.err:'a warning' \
	nginx-access.txt:'GET /up HTTP/2.0' nginx-error.txt:'GET /up HTTP/2.0' "${packages[@]}"; do
	grep -qxF "${f#*:}" "$logs/${f%%:*}" || fail "vps: ${f%%:*} lost its other lines"
done
echo "PASS  vps: no playwright/ and no setup link in the logs, the other lines kept"

run=$t/lxd/run.log
logs=$(collect lxd)
[[ -f $logs/playwright/setup-chromium/trace.zip ]] || fail "lxd: the trace is missing"
[[ $(tail -n 1 "$logs/install.out") == "$link" ]] || fail "lxd: install.out lost its setup link"
grep -qxF 'GET /setup/xyz HTTP/2.0' "$logs/nginx-error.txt" || fail "lxd: nginx-error.txt lost a line"
for f in "${packages[@]}"; do
	grep -qxF "${f#*:}" "$logs/${f%%:*}" || fail "lxd: ${f%%:*} is missing its line"
done
echo "PASS  lxd: the logs keep playwright/, install.out and the Nginx logs whole, and apt's and dpkg's"
