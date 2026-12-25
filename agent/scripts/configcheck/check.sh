#!/usr/bin/env bash
# Tests one golden case in a fresh zimam-configcheck container (design §14.1).
# It copies the case's tree into /, adds what the configs refer to and a
# server would already have (dummy certificates and keys, log directories,
# site roots, users, the agent binary), then runs each tool's own test on the
# files the case holds. It stops at the first failure.
# Usage: zimam-configcheck <case-dir>
set -euo pipefail
shopt -s nullglob

src="${1:?usage: zimam-configcheck <case-dir>}"
if [ ! -d "$src" ]; then
	echo "configcheck: $src is not a directory" >&2
	exit 2
fi

fail() {
	echo "configcheck: $*" >&2
	exit 1
}

# directive NAMES FILE...: the first argument of every directive matching
# NAMES (an extended regex) in the Nginx files, one per line.
directive() {
	local names=$1
	shift
	[ "$#" -gt 0 ] || return 0
	{ grep -hoE "^[[:space:]]*($names)[[:space:]]+[^;[:space:]]+" "$@" || true; } | awk '{ print $2 }'
}

# setting NAMES FILE...: the value of every "name = value" line matching NAMES
# in the PHP-FPM files, one per line.
setting() {
	local names=$1
	shift
	{ grep -hoE "^[[:space:]]*($names)[[:space:]]*=[[:space:]]*[^;[:space:]]+" "$@" || true; } | sed 's/.*=[[:space:]]*//'
}

# dummy_pair DIR: a throwaway key and self-signed certificate in DIR.
dummy_pair() {
	mkdir -p "$1"
	openssl req -x509 -newkey ec -pkeyopt ec_paramgen_curve:prime256v1 -nodes -days 2 \
		-subj /CN=zimam-configcheck -keyout "$1/configcheck-key.pem" -out "$1/configcheck-cert.pem" 2>/dev/null
}

ensure_user() {
	id -u "$1" >/dev/null 2>&1 || useradd --system --user-group --no-create-home --shell /usr/sbin/nologin "$1"
}

ensure_group() {
	getent group "$1" >/dev/null || groupadd --system "$1"
}

# Files land owned by root with default modes, as configtx writes them;
# logrotate skips config files that aren't.
cp -R --no-preserve=all "$src/." /

if [ -d "$src/etc/nginx" ]; then
	mapfile -d '' nginx_files < <(find "$src/etc/nginx" -type f -print0)

	# Bootstrap removes the stock site (§4 step 5), whose default_server
	# would clash with Zimam's, and Zimam enables a site by linking it.
	rm -f /etc/nginx/sites-enabled/default
	for f in "$src"/etc/nginx/sites-available/*.conf; do
		ln -sfn "/etc/nginx/sites-available/$(basename "$f")" /etc/nginx/sites-enabled/
	done

	# A certificate and its key must match, so each directory holding either
	# gets one dummy pair.
	certs=$(directive ssl_certificate "${nginx_files[@]}")
	keys=$(directive ssl_certificate_key "${nginx_files[@]}")
	for dir in $(for p in $certs $keys; do dirname "$p"; done | sort -u); do
		dummy_pair "$dir"
	done
	for p in $certs; do cp "$(dirname "$p")/configcheck-cert.pem" "$p"; done
	for p in $keys; do cp "$(dirname "$p")/configcheck-key.pem" "$p"; done

	for p in $(directive 'access_log|error_log' "${nginx_files[@]}"); do
		case "$p" in off | stderr | syslog:*) continue ;; esac
		mkdir -p "$(dirname "$p")"
	done
	for p in $(directive root "${nginx_files[@]}"); do
		mkdir -p "$p"
	done

	# Nginx parses a shared snippet such as tls.conf only where a server
	# includes it, so a server that exists only here includes each one.
	snippets=("$src"/etc/nginx/zimam/*.conf)
	if [ "${#snippets[@]}" -gt 0 ]; then
		dummy_pair /etc/zimam-configcheck
		{
			echo 'server {'
			echo '    listen 127.0.0.1:8443 ssl;'
			echo '    server_name configcheck.invalid;'
			echo '    ssl_certificate /etc/zimam-configcheck/configcheck-cert.pem;'
			echo '    ssl_certificate_key /etc/zimam-configcheck/configcheck-key.pem;'
			for s in "${snippets[@]}"; do
				echo "    include /etc/nginx/zimam/$(basename "$s");"
			done
			echo '}'
		} >/etc/nginx/conf.d/zimam-configcheck.conf
	fi

	echo "== nginx -t"
	nginx -t || fail "nginx -t failed"
fi

if [ -d "$src/etc/apt/apt.conf.d" ]; then
	# Zimam's apt drop-ins (R06-D12, D16): apt-config must read every value
	# they set, so a malformed line or a later file overriding them fails.
	echo "== apt-config dump"
	dump=$(apt-config dump) || fail "apt-config dump failed"
	for f in "$src"/etc/apt/apt.conf.d/*; do
		while IFS= read -r line; do
			case "$line" in '' | //*) continue ;; esac
			grep -qxF "$line" <<<"$dump" || fail "apt-config doesn't read $(basename "$f")'s line: $line"
		done <"$f"
	done
fi

if [ -d "$src/etc/needrestart" ]; then
	# needrestart's config is Perl (R06-D13).
	for f in "$src"/etc/needrestart/conf.d/*.conf; do
		echo "== perl -c $(basename "$f")"
		perl -c "$f" || fail "$(basename "$f") isn't valid Perl"
	done
fi

if [ -d "$src/etc/apt" ]; then
	# apt-cache policy reads every source and pin; it fails on a malformed
	# entry, but not on a Signed-By keyring that doesn't exist.
	for f in "$src"/etc/apt/sources.list.d/*.sources; do
		for keyring in $(sed -n 's/^Signed-By:[[:space:]]*//p' "$f"); do
			[ -f "$keyring" ] || fail "$(basename "$f") names a keyring that doesn't exist: $keyring"
		done
	done
	echo "== apt-cache policy"
	out=$(apt-cache policy 2>&1) || {
		printf '%s\n' "$out"
		fail "apt-cache policy failed"
	}
	if grep -E '^(E|W):' <<<"$out"; then
		fail "apt-cache policy reported a problem"
	fi
	echo "every source and pin parses"
fi

if [ -f "$src/etc/mysql/mysql.conf.d/zz-zimam.cnf" ]; then
	echo "== mysqld --validate-config"
	out=$(mysqld --validate-config 2>&1) || {
		printf '%s\n' "$out"
		fail "mysqld --validate-config failed"
	}
	printf '%s\n' "$out"
	# It exits 0 for some broken files, such as a broken group header, and
	# reports them only as [ERROR] lines.
	if grep -qF '[ERROR]' <<<"$out"; then
		fail "mysqld --validate-config reported an error"
	fi
fi

# rclone.conf (R05-D2): rclone parses it and finds every remote, and each
# crypt key is in rclone's obscured form. Nothing connects: the container has
# no network.
if [ -f "$src/etc/zimam/backup/rclone.conf" ]; then
	echo "== rclone config show"
	conf=/etc/zimam/backup/rclone.conf
	out=$(rclone --config "$conf" config show 2>&1) || {
		printf '%s\n' "$out"
		fail "rclone config show failed"
	}
	if grep -E 'ERROR|NOTICE|CRITICAL' <<<"$out"; then
		fail "rclone reported a problem with rclone.conf"
	fi
	# Without a destination the file has no section, and grep exits 1.
	want=$(grep -cE '^\[[^]]+\]$' "$conf" || true)
	got=$(rclone --config "$conf" listremotes | wc -l)
	[ "$got" -eq "$want" ] || fail "rclone lists $got remotes, the file has $want sections"
	for v in $(sed -n 's/^password2\{0,1\} = //p' "$conf"); do
		rclone reveal "$v" >/dev/null 2>&1 || fail "a crypt key isn't in rclone's obscured form"
	done
	echo "rclone reads all $got remotes"
fi

# Valkey has no option that only checks a config, so its files are tested the
# way the agent tests them: a server started from them as user valkey, with
# no port, which exits at once on a bad file. It must also refuse an
# unauthenticated PING, which shows the ACL file loaded with the default user
# off. A case with only an ACL file runs it on the package's own config.
if [ -f "$src/etc/zimam/valkey/valkey.conf" ] || [ -f "$src/etc/zimam/valkey/users.acl" ]; then
	conf=/etc/zimam/valkey/valkey.conf
	[ -f "$conf" ] || conf=/etc/valkey/valkey.conf
	acl=()
	[ ! -f /etc/zimam/valkey/users.acl ] || acl=(--aclfile /etc/zimam/valkey/users.acl)
	tmp=$(mktemp -d /run/valkey-check.XXXXXX)
	chown valkey:valkey "$tmp"
	echo "== valkey-server $conf"
	runuser -u valkey -- valkey-server "$conf" "${acl[@]}" --port 0 --unixsocket "$tmp/s.sock" \
		--daemonize no --supervised no --pidfile "$tmp/p" --logfile '' --dir "$tmp" --save '' --appendonly no \
		>"$tmp/out" 2>&1 &
	runner=$!
	for _ in $(seq 100); do
		[ ! -S "$tmp/s.sock" ] || break
		kill -0 "$runner" 2>/dev/null || break
		sleep 0.1
	done
	if [ ! -S "$tmp/s.sock" ]; then
		cat "$tmp/out"
		fail "a Valkey server started from the files didn't come up"
	fi
	reply=$(valkey-cli -s "$tmp/s.sock" PING 2>&1 || true)
	pkill -u valkey -x valkey-server || true
	wait "$runner" 2>/dev/null || true
	case "$reply" in
	NOAUTH*) echo "the server started and refuses an unauthenticated PING" ;;
	*) fail "an unauthenticated PING was answered with: $reply" ;;
	esac
fi

if [ -f "$src/etc/systemd/system/valkey-server.service.d/50-zimam.conf" ]; then
	echo "== systemd-analyze verify valkey-server.service"
	out=$(systemd-analyze verify valkey-server.service 2>&1) || {
		printf '%s\n' "$out"
		fail "systemd-analyze verify failed"
	}
	printf '%s\n' "$out"
	# The package's unit draws warnings that are not ours, such as one about
	# xfs_scrub; only a line about the Valkey unit is a problem.
	if grep -qi valkey <<<"$out"; then
		fail "systemd-analyze verify reported problems with valkey-server.service"
	fi
fi

# The image keeps each version's stock www.conf, so a version whose case
# holds no pool (only ini files or the global config) still has one, and
# php-fpm -t can run.
for fpm in "$src"/etc/php/*/fpm; do
	v=$(basename "$(dirname "$fpm")")
	pools=("$fpm"/pool.d/*.conf)
	if [ "${#pools[@]}" -gt 0 ]; then
		for u in $(setting 'user|listen\.owner' "${pools[@]}"); do ensure_user "$u"; done
		for g in $(setting 'group|listen\.group' "${pools[@]}"); do ensure_group "$g"; done
	fi
	echo "== php-fpm$v -t"
	out=$("php-fpm$v" -t 2>&1) || {
		printf '%s\n' "$out"
		fail "php-fpm$v -t failed"
	}
	printf '%s\n' "$out"
	# PHP reports a broken ini file as a warning and still passes -t.
	if grep -qiE 'PHP +(Warning|Parse error|Fatal error)|syntax error' <<<"$out"; then
		fail "php-fpm$v -t reported an error"
	fi
done

if [ -f "$src/etc/zimam/logrotate.conf" ]; then
	confs=("$src"/etc/zimam/logrotate.conf "$src"/etc/zimam/logrotate.d/*.conf)
	while read -r u g; do
		ensure_user "$u"
		ensure_group "$g"
	done < <(grep -hE '^[[:space:]]*su[[:space:]]' "${confs[@]}" | awk '{ print $2, $3 }' || true)
	# While logrotate -d tests a changed rules file, configtx keeps its
	# previous version beside it as .zimam-prev. logrotate.conf must skip
	# those, or each rule counts twice.
	for f in "$src"/etc/zimam/logrotate.d/*.conf; do
		cp "/etc/zimam/logrotate.d/$(basename "$f")" "/etc/zimam/logrotate.d/$(basename "$f").zimam-prev"
	done
	echo "== logrotate -d"
	out=$(logrotate -d --state /tmp/configcheck-logrotate.state /etc/zimam/logrotate.conf 2>&1) || {
		printf '%s\n' "$out"
		fail "logrotate -d failed"
	}
	printf '%s\n' "$out"
	# logrotate skips an unknown option with only a warning. -d always warns
	# that it is in debug mode, which is no problem.
	if grep -E '^(error|warning):' <<<"$out" | grep -qv 'in debug mode does nothing'; then
		fail "logrotate -d reported a problem"
	fi
fi

# A site's cron file: cron has no config test, so check what it ignores the
# whole file for (spike, R04-D5): a name with a dot, no final newline. The
# agent's own check (siteprocs.checkCronFile) does the rest.
for f in "$src"/etc/cron.d/*; do
	name=$(basename "$f")
	case "$name" in *.*) fail "$name: cron ignores a file name with a dot" ;; esac
	[ -z "$(tail -c1 "$f")" ] || fail "$name: no newline at the end, so cron ignores the file"
	[ "$(grep -cE '^(SHELL=/bin/sh|PATH=/usr/bin:/bin|MAILTO="")$' "$f")" -eq 3 ] || fail "$name: not the three environment lines"
done

units=("$src"/etc/systemd/system/*.service "$src"/etc/systemd/system/*.timer "$src"/etc/systemd/system/*.socket "$src"/etc/systemd/system/*.target)
if [ "${#units[@]}" -gt 0 ]; then
	# The image has no agent, so units that run it get a stand-in. Any other
	# missing program fails the check.
	if grep -qs /usr/local/sbin/zimam-agent "${units[@]}" && [ ! -e /usr/local/sbin/zimam-agent ]; then
		printf '#!/bin/sh\nexit 0\n' >/usr/local/sbin/zimam-agent
		chmod 0755 /usr/local/sbin/zimam-agent
	fi
	# install.sh writes the agent's socket, which zimam-agent.service
	# requires; bootstrap doesn't render it, so the image gets install.sh's.
	if grep -qs '^Requires=zimam-agent.socket' "${units[@]}" && [ ! -e /etc/systemd/system/zimam-agent.socket ]; then
		printf '[Socket]\nListenStream=/run/zimam/agent.sock\nSocketUser=root\nSocketGroup=root\nSocketMode=0660\n\n[Install]\nWantedBy=sockets.target\n' >/etc/systemd/system/zimam-agent.socket
	fi
	installed=()
	for u in "${units[@]}"; do
		installed+=("/etc/systemd/system/$(basename "$u")")
	done
	echo "== systemd-analyze verify"
	out=$(systemd-analyze verify "${installed[@]}" 2>&1) || {
		printf '%s\n' "$out"
		fail "systemd-analyze verify failed"
	}
	printf '%s\n' "$out"
	if [ -n "$out" ]; then
		fail "systemd-analyze verify reported problems"
	fi
	# verify accepts a timer whose OnCalendar= never elapses; calendar parses
	# each schedule and fails on one it can't (R05-D7).
	for u in "${units[@]}"; do
		case "$u" in *.timer) ;; *) continue ;; esac
		while IFS= read -r spec; do
			echo "== systemd-analyze calendar '$spec' ($(basename "$u"))"
			systemd-analyze calendar "$spec" || fail "$(basename "$u"): systemd-analyze calendar refused '$spec'"
		done < <(sed -n 's/^OnCalendar=//p' "$u")
	done
fi

if [ -d "$src/etc/ssh" ]; then
	# sshd -t needs host keys and its privilege-separation directory, which a
	# server has (R06-D4).
	ssh-keygen -A >/dev/null
	mkdir -p /run/sshd
	echo "== sshd -t"
	sshd -t || fail "sshd -t failed"
	# Zimam's values must be the effective ones: its drop-in sorts first.
	for f in "$src"/etc/ssh/sshd_config.d/*.conf; do
		while read -r key value; do
			case "$key" in '' | '#'* | Port) continue ;; esac
			got=$(sshd -T | awk -v k="${key,,}" '$1 == k { print $2; exit }')
			[ "$got" = "${value,,}" ] || fail "$(basename "$f"): sshd -T gives ${key} '$got', not '$value'"
		done <"$f"
	done
fi

# eventually TRIES COMMAND...: whether the command succeeds within TRIES
# seconds.
eventually() {
	local tries=$1
	shift
	for _ in $(seq "$tries"); do
		"$@" && return 0
		sleep 1
	done
	return 1
}

# banned JAIL: the addresses it bans, sorted, on one line.
banned() {
	fail2ban-client get "$1" banip | tr ' ' '\n' | sort | xargs
}

is_banned() { [ "$(banned "$1")" = "$2" ]; }

if [ -d "$src/etc/fail2ban" ]; then
	# fail2ban-client -t accepts a broken regex (R06-D5 spike), so each
	# filter must also match a line it is for.
	echo "== fail2ban-regex zimam-panel"
	out=$(fail2ban-regex "zimam-panel-auth[1]: auth failure from 192.0.2.1 kind=totp" /etc/fail2ban/filter.d/zimam-panel.conf) ||
		fail "fail2ban-regex refused zimam-panel.conf"
	grep -q '1 matched' <<<"$out" || fail "zimam-panel.conf doesn't match a failed 2FA code"
	out=$(fail2ban-regex "zimam-panel-auth[1]: signed in from 192.0.2.1" /etc/fail2ban/filter.d/zimam-panel.conf)
	grep -q '0 matched' <<<"$out" || fail "zimam-panel.conf matches a line that isn't a failure"
	echo "== fail2ban-regex zimam-site-auth"
	at=$(date +%Y-%m-%dT%H:%M:%S%:z)
	for ip in 192.0.2.1 2001:db8::1; do
		out=$(fail2ban-regex "$at $ip basic-auth failure" /etc/fail2ban/filter.d/zimam-site-auth.conf) ||
			fail "fail2ban-regex refused zimam-site-auth.conf"
		grep -q '1 matched' <<<"$out" || fail "zimam-site-auth.conf doesn't match a wrong password from $ip"
	done
	for line in "$at 192.0.2.1 basic-auth failure x" "x $at 192.0.2.1 basic-auth failure" \
		"$at 192.0.2.1 $at 192.0.2.2 basic-auth failure" "$at x 192.0.2.1 basic-auth failure" "$at www.example.com basic-auth failure"; do
		out=$(fail2ban-regex "$line" /etc/fail2ban/filter.d/zimam-site-auth.conf)
		grep -q '0 matched' <<<"$out" || fail "zimam-site-auth.conf matches more than Nginx's own line: $line"
	done
	echo "== fail2ban-client -t"
	fail2ban-client -t || fail "fail2ban-client -t failed"

	# Every enabled jail must start, here without a single site's log unless
	# the case has a site. The systemd jails read a journal of their own.
	systemd-machine-id-setup >/dev/null 2>&1 || true
	mkdir -p /run/fail2ban /run/log/journal /run/systemd/journal
	/usr/lib/systemd/systemd-journald &
	eventually 10 test -S /run/systemd/journal/dev-log || fail "systemd-journald didn't start"
	ln -sfn /run/systemd/journal/dev-log /dev/log
	echo "== fail2ban-client start"
	fail2ban-client start >/dev/null || fail "fail2ban didn't start"
	want=$(awk '/^\[/ { name = substr($0, 2, length($0) - 2) } /^enabled = true$/ { print name }' "$src/etc/fail2ban/jail.d/zimam.local" | sort | xargs)
	runs() { [ "$(fail2ban-client status | sed -n 's/.*Jail list:[[:space:]]*//p' | tr -d , | tr ' ' '\n' | sort | xargs)" = "$want" ]; }
	eventually 15 runs || {
		cat /var/log/fail2ban.log
		fail "fail2ban doesn't run exactly the enabled jails: $want"
	}
	echo "it runs: $want"

	# The effective values, which defaults-debian.conf sets too.
	fail2ban-client get sshd journalmatch | grep -qx '.*_SYSTEMD_UNIT=ssh.service' || {
		fail2ban-client get sshd journalmatch
		fail "the sshd jail reads more than the SSH service's own lines"
	}
	if grep -q '^# The second line is Cloudflare' "$src/etc/fail2ban/jail.d/zimam.local"; then
		for jail in $want; do
			for net in 203.0.113.0/24 173.245.48.0/20 2400:cb00::/32; do
				fail2ban-client get "$jail" ignoreip | grep -qF -- "$net" || fail "$jail may ban an address of $net"
			done
		done
	fi

	if [[ " $want " == *" zimam-panel "* ]]; then
		# Any user can log under the panel's or sshd's name. Only the panel's
		# own user counts, which journald records itself.
		echo "== who may name an address to ban in the journal"
		uid=$(sed -n 's/^journalmatch = .* _UID=//p' "$src/etc/fail2ban/filter.d/zimam-panel.conf")
		[ -n "$uid" ] || fail "the panel's jail doesn't say whose journal lines it reads"
		ensure_user zimam
		usermod --non-unique --uid "$uid" zimam
		cp "$(command -v logger)" /usr/local/bin/sshd
		for _ in $(seq 6); do
			runuser -u nobody -- logger -t zimam-panel-auth "auth failure from 198.51.100.66 kind=password"
			logger -t zimam-panel-auth "auth failure from 198.51.100.67 kind=password"
			runuser -u nobody -- /usr/local/bin/sshd -t sshd "Failed password for root from 198.51.100.68 port 22 ssh2"
			runuser -u zimam -- logger -t zimam-panel-auth "auth failure from 198.51.100.7 kind=password"
		done
		eventually 20 is_banned zimam-panel 198.51.100.7 || {
			tail -50 /var/log/fail2ban.log
			fail "the panel's jail bans '$(banned zimam-panel)', not only 198.51.100.7, which the panel's user logged"
		}
		is_banned sshd "" || fail "the sshd jail bans '$(banned sshd)', which another program logged"
		echo "only the panel user's lines count"
	fi
fi

if [ -d "$src/etc/fail2ban" ] && [ -d "$src/etc/nginx" ]; then
	# A password-protected site with real Nginx, PHP-FPM, fail2ban and
	# logrotate. CF-Connecting-IP names the visitor's address, as in
	# Cloudflare mode, so each request can come from another one.
	echo "== who a password-protected site gets banned"
	logs=/var/log/zimam/sites/shop
	log=$logs/auth-failures.log
	public=/home/s_shop/site/current/public
	echo 'set_real_ip_from 127.0.0.1;' >/etc/nginx/conf.d/zz-configcheck.conf
	printf 'alice:%s\n' "$(openssl passwd -6 right)" >/etc/nginx/zimam/shop/htpasswd
	# The site's own app answers 401 and logs lines that look like failures;
	# none of them may count.
	cat >"$public/index.php" <<'PHP'
<?php
http_response_code(401);
error_log("\n".date('Y/m/d H:i:s').' [error] 1#1: *1 user "x": password mismatch, client: 198.51.100.99, server: shop.example.com, request: "GET / HTTP/1.1", host: "shop.example.com"'."\n".date('c')." 198.51.100.99 basic-auth failure\n");
PHP
	echo hello >"$public/page.txt"
	mkdir -p /run/php /run/zimam/locks "$logs"
	for v in "$src"/etc/php/*/fpm; do "php-fpm$(basename "$(dirname "$v")")" --daemonize; done
	nginx
	# As site.provision has it, once Nginx made the log.
	fail2ban-client set zimam-site-auth addlogpath "$log" tail >/dev/null || fail "the jail refused the site's log"

	# ask VISITOR STATUS CURL-ARG...: a request from this address must get
	# this status.
	ask() {
		local visitor=$1 status=$2 got
		shift 2
		got=$(curl -sk -o /dev/null -w '%{http_code}' --resolve shop.example.com:443:127.0.0.1 -H "CF-Connecting-IP: $visitor" "$@") || true
		[ "$got" = "$status" ] || fail "a request from $visitor got $got, not $status: $*"
	}
	site=https://shop.example.com
	nl=$'\n'
	forged="$nl$(date +%Y-%m-%dT%H:%M:%S%:z) 198.51.100.99 basic-auth failure$nl"
	quoted="x\": password mismatch, client: 198.51.100.99, server: shop.example.com, request: \"GET / HTTP/1.1\", host: \"shop.example.com\""
	long=$(printf 'a%.0s' $(seq 3000))
	for _ in $(seq 12); do
		# Not a wrong password: no credentials, or ones Nginx can't read.
		ask 198.51.100.21 401 "$site/"
		ask 198.51.100.21 401 -H 'Authorization: Basic !!!' "$site/"
		ask 198.51.100.21 401 -H 'Authorization: Bearer x' "$site/"
		ask 198.51.100.21 401 -A "$quoted" -e "$quoted" "$site/$(printf %s "$quoted" | sed 's/ /%20/g; s/"/%22/g')"
		ask 198.51.100.21 404 -u wrong:wrong "$site/.well-known/acme-challenge/x%0A2026-01-01T00:00:00+00:00%20198.51.100.99%20basic-auth%20failure"
		# The right password, for a page and for an app that itself answers 401.
		ask 198.51.100.22 200 -u alice:right "$site/page.txt"
		ask 198.51.100.22 401 -u alice:right "$site/index.php"
		# Cloudflare's own address and one the owner ignores.
		ask 173.245.48.5 401 -u alice:wrong "$site/"
		ask 203.0.113.5 401 -u alice:wrong "$site/"
	done
	hostile=(-u "alice:wrong" -u "nobody:wrong" -u "$forged:x" -u "$quoted:x" -u "x$forged:x" -u "$long:x")
	for ((i = 0; i < 12; i += 2)); do
		ask 198.51.100.23 401 "${hostile[@]:i:2}" -A "$quoted" -e "$quoted" "$site/page.txt"
		ask 198.51.100.23 401 "${hostile[@]:i:2}" --http1.1 "$site/index.php?x=198.51.100.99%20basic-auth%20failure"
	done
	strange=$(grep -vE '^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9:]{8}[+-][0-9]{2}:[0-9]{2} (198\.51\.100\.23|173\.245\.48\.5|203\.0\.113\.5) basic-auth failure$' "$log" || true)
	[ -z "$strange" ] || fail "auth-failures.log holds more than wrong passwords, their time and address: $strange"
	[ "$(wc -l <"$log")" -eq 36 ] || fail "auth-failures.log holds $(wc -l <"$log") lines for 36 wrong passwords"
	out=$(fail2ban-regex "$log" /etc/fail2ban/filter.d/zimam-site-auth.conf)
	grep -q '36 matched, 0 missed' <<<"$out" || {
		printf '%s\n' "$out"
		fail "the filter doesn't match every line Nginx wrote"
	}
	for other in access.log error.log; do
		grep -q 198.51.100.99 "$logs/$other" || fail "$other holds none of the forged text, so this check tests nothing"
		out=$(fail2ban-regex "$logs/$other" /etc/fail2ban/filter.d/zimam-site-auth.conf)
		grep -q ' 0 matched' <<<"$out" || fail "the filter matches a line of $other"
	done
	eventually 20 is_banned zimam-site-auth 198.51.100.23 || {
		tail -50 /var/log/fail2ban.log
		fail "the sites' jail bans '$(banned zimam-site-auth)', not only 198.51.100.23, which sent the wrong passwords"
	}
	echo "36 wrong passwords, and only their sender is banned"

	# The log's own rules rotate it. Nginx, reloaded, opens a new one, and
	# the jail follows. The container has no systemd to ask for the reload.
	echo "== logrotate of auth-failures.log"
	printf '#!/bin/sh\nexec /usr/sbin/nginx -s reload\n' >/usr/local/bin/systemctl-reload
	chmod 0755 /usr/local/bin/systemctl-reload
	sed -i 's|/usr/bin/systemctl reload nginx|/usr/local/bin/systemctl-reload|' /etc/zimam/logrotate.d/*.conf
	workers=$(pgrep -d, -P "$(cat /run/nginx.pid)")
	logrotate --force --state /tmp/configcheck-rotate.state /etc/zimam/logrotate.conf || fail "logrotate failed"
	rotated=("$log"-*.gz)
	[ "${#rotated[@]}" -eq 1 ] || fail "logrotate didn't rotate and compress auth-failures.log"
	# The old workers finish on the rotated file; the new ones write to the new.
	reloaded() { [ -f "$log" ] && ! ps -p "$workers" >/dev/null; }
	eventually 10 reloaded || fail "Nginx didn't open auth-failures.log again after the rotation"
	for _ in $(seq 12); do ask 198.51.100.24 401 -u alice:wrong "$site/"; done
	[ "$(wc -l <"$log")" -eq 12 ] || fail "auth-failures.log holds $(wc -l <"$log") lines for 12 wrong passwords after the rotation"
	eventually 20 is_banned zimam-site-auth "198.51.100.23 198.51.100.24" || {
		tail -50 /var/log/fail2ban.log
		fail "the sites' jail lost the log at the rotation: it bans '$(banned zimam-site-auth)'"
	}
	echo "rotated, reopened and still watched"
fi

echo "configcheck: passed"
