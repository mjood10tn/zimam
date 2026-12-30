#!/usr/bin/env bats
# The whole installer with every command stubbed: the steps run in §4's
# order, and stdout carries only the setup link, as the last line.

load helpers

LINK=https://panel.example.com/setup/abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQ

setup_file() {
	export KEYS=$BATS_FILE_TMPDIR
	openssl genpkey -algorithm ed25519 -out "$KEYS/key.pem"
	openssl pkey -in "$KEYS/key.pem" -pubout -out "$KEYS/pub.pem"
	TEST_KEYS=$(key_line dev "$KEYS/pub.pem")
	export TEST_KEYS
}

setup() {
	setup_installer
	export LINK
	for cmd in groupadd usermod systemctl; do
		stub_log "$cmd"
	done
	# Like the real ones, these talk on stdout, which must not reach the
	# installer's stdout.
	stub apt-get 'printf "%s\n" "$*" >>"$T/apt-get.log"; echo apt-get >>"$T/calls.log"; echo "Reading package lists..."'
	stub ufw 'printf "%s\n" "$*" >>"$T/ufw.log"; echo ufw >>"$T/calls.log"; echo "Rules updated"'
	stub useradd 'printf "%s\n" "$*" >>"$T/useradd.log"; echo useradd >>"$T/calls.log"; mkdir -p "$T/home/zimam"'
	stub id '[[ $1 == -u ]] && echo 0 || exit 1'
	# install -o root -g root -m 0755 <source> <target>
	stub install 'cp "${@: -2:1}" "${@: -1}" && chmod 0755 "${@: -1}"'
	# curl ... -o <file> <url>: serves $T/release by file name.
	stub curl 'printf "%s\n" "$*" >>"$T/curl.args"
while (($#)); do
	case $1 in
	-o) out=$2; shift 2 ;;
	*) url=$1; shift ;;
	esac
done
printf "%s\n" "$url" >>"$T/curl.log"
echo curl >>"$T/calls.log"
cp "$T/release/${url##*/}" "$out"'
	release 1.2.3 0
}

# release serves a signed release $1 whose agent prints the link and exits
# with $2. Its version --at-least compares with sort -V, which is enough
# for these versions; the real agent compares in Go. VERSION_EXIT makes it
# fail the way a binary that can't run does, and FLOOR gives the server a
# floor in release.json (R07-D5) that the real agent reads. The manifest
# expires at $3, in 30 days by default, kept in EXPIRES.
release() {
	EXPIRES=${3:-$(date -u -d '30 days' +%Y-%m-%dT%H:%M:%SZ)}
	mkdir -p "$T/release"
	cat >"$T/release/zimam-agent-linux-amd64" <<EOF
#!/usr/bin/env bash
printf "%s\n" "\$*" >>"\$T/agent.log"
if [[ \$1 == version ]]; then
	[[ -z \${VERSION_EXIT:-} ]] || exit "\$VERSION_EXIT"
	if [[ -n \${FLOOR:-} && \$(printf "%s\n" "\$FLOOR" "$1" | sort -V | head -1) != "\$FLOOR" ]]; then
		echo "zimam-agent $1 is older than \$FLOOR, the newest release this server has run" >&2
		exit 1
	fi
	[[ \$(printf "%s\n" "\$3" "$1" | sort -V | head -1) == "\$3" ]] && exit
	echo "zimam-agent $1 is older than \$3" >&2
	exit 1
fi
echo "bootstrap progress" >&2
[[ $2 == 0 ]] && echo "\$LINK"
exit $2
EOF
	local sum
	sum=$(sha256sum "$T/release/zimam-agent-linux-amd64" | cut -d' ' -f1)
	printf '{"version": "%s", "protocol": 1, "min_agent_version": "%s", "panel_php_min": "8.3", "expires": "%s", "artifacts": {"zimam-agent-linux-amd64": "sha256:%s"}}\n' \
		"$1" "$1" "$EXPIRES" "$sum" >"$T/release/manifest.json"
	openssl pkeyutl -sign -inkey "$KEYS/key.pem" -rawin -in "$T/release/manifest.json" -out "$T/release/manifest.json.sig"
}

install_sh() {
	installer_split 'RELEASE_KEYS=$TEST_KEYS; RELEASE_BASE_URL=https://releases.example.com/zimam; main "$@"' "$@"
}

@test "stdout is the setup link alone" {
	install_sh --panel-domain panel.example.com
	echo "$stderr"
	[ "$status" -eq 0 ]
	[ "$output" = "$LINK" ]
	[[ $stderr == *"bootstrap progress"* ]]
	[[ $stderr == *"within 60 minutes"* ]]
}

@test "the latest release is installed and named to bootstrap" {
	install_sh --panel-domain panel.example.com --email admin@example.com
	[ "$status" -eq 0 ]
	[ "$(head -1 "$T/curl.log")" = "https://releases.example.com/zimam/latest/download/manifest.json" ]
	grep -qx "https://releases.example.com/zimam/latest/download/zimam-agent-linux-amd64" "$T/curl.log"
	cmp "$T/zimam-agent" "$T/release/zimam-agent-linux-amd64"
	[ "$(cat "$T/agent.log")" = "bootstrap --panel-domain panel.example.com --version 1.2.3 --email admin@example.com" ]
}

@test "every download refuses a redirect to http" {
	install_sh --panel-domain panel.example.com
	[ "$status" -eq 0 ]
	[ -s "$T/curl.args" ]
	[ "$(grep -vc -e "--proto-redir =https" "$T/curl.args")" = 0 ]
}

@test "--version downloads that release" {
	install_sh --panel-domain panel.example.com --version 1.2.3
	[ "$status" -eq 0 ]
	[ "$(head -1 "$T/curl.log")" = "https://releases.example.com/zimam/download/v1.2.3/manifest.json" ]
}

@test "a manifest of another release than --version fails" {
	install_sh --panel-domain panel.example.com --version 1.2.4
	[ "$status" -eq 1 ]
	[[ $stderr == *"release 1.2.3, not 1.2.4"* ]]
	[ ! -e "$T/zimam-agent" ]
}

# installed puts an agent on the server that reports version $1, or, with
# no argument, an agent too old to have the version subcommand.
installed() {
	if [[ -n ${1:-} ]]; then
		printf '#!/usr/bin/env bash\n[[ $1 == version ]] && echo %s\n' "$1" >"$T/zimam-agent"
	else
		printf '#!/usr/bin/env bash\nexit 2\n' >"$T/zimam-agent"
	fi
	chmod 0755 "$T/zimam-agent"
}

# A repair run never moves a server to an older release (M1 review, M5): the
# verified new agent compares its version with the installed one's.
@test "a repair run refuses a release older than the installed agent" {
	installed 1.3.0
	install_sh --panel-domain panel.example.com
	[ "$status" -eq 1 ]
	[[ $stderr == *"can't move to release 1.2.3: zimam-agent 1.2.3 is older than 1.3.0."* ]]
	[[ $stderr == *"Run the installer again without --version to get the newest release."* ]]
	grep -qx "version --at-least 1.3.0" "$T/agent.log"
	run ! grep -q bootstrap "$T/agent.log"
	[ "$("$T/zimam-agent" version)" = 1.3.0 ]
	[ ! -e "$T/zimam-agent.zimam-new" ]
}

# The check runs the new agent from where it's installed, not from the
# download directory, which a hardened /tmp may mount noexec. An agent that
# can't run is reported as that, not as an older release.
@test "a downloaded agent that can't run says so, and changes nothing" {
	installed 1.2.3
	export VERSION_EXIT=126
	install_sh --panel-domain panel.example.com
	[ "$status" -eq 1 ]
	[[ $stderr == *"couldn't run the downloaded agent to compare versions (exit 126)"* ]]
	[[ $stderr != *"can't move to release"* ]]
	[ "$("$T/zimam-agent" version)" = 1.2.3 ]
	[ ! -e "$T/zimam-agent.zimam-new" ]
}

# R07-D5: after a rollback the installed agent is below the floor, the
# newest release the server ever ran; a repair run with a release between
# them is refused too, with the agent's reason, before the server changes
# (R08-D4).
@test "a release below the floor is refused before any change" {
	installed 1.2.0
	export FLOOR=1.3.0
	install_sh --panel-domain panel.example.com
	[ "$status" -eq 1 ]
	[[ $stderr == *"can't move to release 1.2.3: zimam-agent 1.2.3 is older than 1.3.0, the newest release this server has run."* ]]
	[[ $stderr != *"Release 1.2.3, signed by"* ]]
	nothing_changed
	run ! grep -q bootstrap "$T/agent.log"
	[ "$("$T/zimam-agent" version)" = 1.2.0 ]
}

@test "a repair run with the same or a newer release goes ahead" {
	for v in 1.2.3 1.0.0; do
		installed "$v"
		rm -f "$T/agent.log"
		install_sh --panel-domain panel.example.com
		[ "$status" -eq 0 ] || {
			echo "installed $v: $stderr"
			return 1
		}
		grep -qx "version --at-least $v" "$T/agent.log"
		cmp "$T/zimam-agent" "$T/release/zimam-agent-linux-amd64"
	done
}

# Packages may wait minutes for the dpkg lock: an upgrade from the panel
# that finishes meanwhile is compared again, not moved back (D25).
@test "an agent upgraded while the installer runs is not moved back" {
	installed 1.3.0
	mv "$T/zimam-agent" "$T/newer"
	installed 1.2.0
	stub apt-get 'cp "$T/newer" "$T/zimam-agent"'
	install_sh --panel-domain panel.example.com
	[ "$status" -eq 1 ]
	[[ $stderr == *"can't move to release 1.2.3: zimam-agent 1.2.3 is older than 1.3.0."* ]]
	[ "$("$T/zimam-agent" version)" = 1.3.0 ]
	[ ! -e "$T/zimam-agent.zimam-new" ]
	run ! grep -q bootstrap "$T/agent.log"
}

# By the second comparison packages and users exist, so the message must
# not say that nothing changed.
@test "an agent that can't run at the second comparison isn't installed" {
	installed 1.2.0
	stub apt-get 'printf "#!/usr/bin/env bash\nexit 2\n" >"$T/zimam-agent.zimam-new"'
	install_sh --panel-domain panel.example.com
	[ "$status" -eq 1 ]
	[[ $stderr == *"couldn't run the downloaded agent to compare versions (exit 2). The installed agent was not replaced."* ]]
	[[ $stderr != *"Nothing was changed."* ]]
	[ "$("$T/zimam-agent" version)" = 1.2.0 ]
	[ ! -e "$T/zimam-agent.zimam-new" ]
}

@test "a run that stops after the comparison leaves no compared agent behind" {
	installed 1.2.0
	stub apt-get 'exit 1'
	install_sh --panel-domain panel.example.com
	[ "$status" -ne 0 ]
	grep -qx "version --at-least 1.2.0" "$T/agent.log"
	[ ! -e "$T/zimam-agent.zimam-new" ]
	[ "$("$T/zimam-agent" version)" = 1.2.0 ]
}

@test "an installed agent without the version subcommand doesn't block a repair" {
	installed
	install_sh --panel-domain panel.example.com
	[ "$status" -eq 0 ]
	run ! grep -q "^version" "$T/agent.log"
}

# Replacing and restarting the agent would cut a panel restore's calls to it.
@test "a repair run waits for a running panel restore before it replaces the agent" {
	installed 1.2.0
	cp "$T/zimam-agent" "$T/old-agent"
	exec 8>"$T/panel-restore.lock"
	flock 8
	bash -c "$(installer_prelude)"'
RELEASE_KEYS=$TEST_KEYS
RELEASE_BASE_URL=https://releases.example.com/zimam
main --panel-domain panel.example.com' >"$T/out" 2>"$T/err" 3>&- 8>&- &
	local pid=$! waited=0
	for _ in $(seq 100); do
		grep -q "Waiting for the panel's database restore to finish" "$T/err" && waited=1 && break
		sleep 0.1
	done
	[ "$waited" = 1 ] || {
		cat "$T/err"
		return 1
	}
	cmp "$T/zimam-agent" "$T/old-agent"
	run ! grep -q try-restart "$T/systemctl.log"
	exec 8>&-
	wait "$pid"
	cmp "$T/zimam-agent" "$T/release/zimam-agent-linux-amd64"
	grep -q try-restart "$T/systemctl.log"
}

# A restore cut short leaves a swap to be undone, which the installed agent
# does: bootstrap must not migrate the database before that.
@test "an unfinished panel restore is refused before anything is downloaded or changed" {
	installed 1.2.0
	cp "$T/zimam-agent" "$T/old-agent"
	restore_record pending
	# With no lock file, as after a reboot, and with a free one.
	for _ in 1 2; do
		install_sh --panel-domain panel.example.com
		[ "$status" -eq 1 ]
		[[ $stderr == *"A panel restore didn't finish"*"Nothing was changed."*"see Recovery in the docs."* ]]
		[ ! -e "$T/curl.log" ]
		[ ! -e "$T/etc-zimam/installer.state" ]
		nothing_changed
		cmp "$T/zimam-agent" "$T/old-agent"
		touch "$T/panel-restore.lock"
	done
}

@test "a finished panel restore doesn't stop the installer" {
	restore_record undone
	install_sh --panel-domain panel.example.com
	echo "$stderr"
	[ "$status" -eq 0 ]
}

@test "a restore that ends unfinished while the installer waits leaves the old agent" {
	installed 1.2.0
	cp "$T/zimam-agent" "$T/old-agent"
	restore_record pending
	exec 8>"$T/panel-restore.lock"
	flock 8
	bash -c "$(installer_prelude)"'
RELEASE_KEYS=$TEST_KEYS
RELEASE_BASE_URL=https://releases.example.com/zimam
main --panel-domain panel.example.com' >"$T/out" 2>"$T/err" 3>&- 8>&- &
	local pid=$! waited=0 code=0
	for _ in $(seq 100); do
		grep -q "Waiting for the panel's database restore to finish" "$T/err" && waited=1 && break
		sleep 0.1
	done
	exec 8>&-
	wait "$pid" || code=$?
	cat "$T/err"
	# Preflight let a running restore pass.
	[ "$waited" = 1 ]
	[ "$code" = 1 ]
	grep -q "A panel restore didn't finish.*The installed agent was not replaced\." "$T/err"
	cmp "$T/zimam-agent" "$T/old-agent"
	[ ! -e "$T/zimam-agent.zimam-new" ]
	[ ! -e "$T/units/zimam-agent.socket" ]
	run ! grep -q bootstrap "$T/agent.log"
}

@test "the steps run in order" {
	install_sh --panel-domain panel.example.com
	[ "$status" -eq 0 ]
	[ -f "$T/etc-zimam/installer.state" ]
	# apt-get waits for a dpkg lock that cloud-init or unattended-upgrades
	# holds on a server that has just booted.
	[ "$(head -2 "$T/apt-get.log")" = "$(printf '%s\n' "-o DPkg::Lock::Timeout=300 update -q" \
		"-o DPkg::Lock::Timeout=300 install -y -q nginx certbot ufw cron curl ca-certificates openssl")" ]
	[ "$(cat "$T/groupadd.log")" = "--system zimam-agent" ]
	[ "$(cat "$T/useradd.log")" = "--system --create-home --home-dir $T/home/zimam --shell /usr/sbin/nologin --user-group --groups zimam-agent zimam" ]
	# zimam's groups are set, not added to, so a re-run takes away sudo.
	[ "$(cat "$T/usermod.log")" = "$(printf '%s\n' "--groups zimam-agent --shell /usr/sbin/nologin zimam" "--append --groups zimam www-data")" ]
	[ "$(stat -c %a "$T/home/zimam")" = 750 ]
	cmp "$T/units/zimam-agent.socket" "$FIXTURES/zimam-agent.socket"
	grep -qx "enable --now zimam-agent.socket" "$T/systemctl.log"
	# A first install has no panel restore to wait for, and makes no lock.
	[[ $stderr != *"Waiting for the panel's database restore"* ]]
	[ ! -e "$T/panel-restore.lock" ]
}

# locked_apt <n>: apt-get update loses the package lists' lock n times.
locked_apt() {
	stub sleep ':'
	stub apt-get 'printf "%s\n" "$*" >>"$T/apt-get.log"
[[ $* == *update* ]] || exit 0
if (($(grep -c update "$T/apt-get.log") <= '"$1"')); then
	echo "E: Could not get lock /var/lib/apt/lists/lock. It is held by process 1358 (apt-get)" >&2
	exit 100
fi'
}

@test "apt-get update waits while another program holds the package lists' lock" {
	locked_apt 2
	install_sh --panel-domain panel.example.com
	[ "$status" -eq 0 ]
	[ "$(grep -c update "$T/apt-get.log")" = 3 ]
	[ "$(grep -c "Another program is using the package lists" <<<"$stderr")" = 1 ]
}

@test "a package lists' lock that stays held stops the installer with apt's error" {
	locked_apt 1000
	install_sh --panel-domain panel.example.com
	[ "$status" -ne 0 ]
	[ "$(grep -c update "$T/apt-get.log")" = 25 ]
	[[ $stderr == *"Could not get lock /var/lib/apt/lists/lock"*"apt-get update failed."* ]]
	[ ! -e "$T/groupadd.log" ]
}

@test "the firewall allows SSH, HTTP and HTTPS, then is enabled" {
	stub sshd 'printf "port 22\nport 2222\n"'
	install_sh --panel-domain panel.example.com
	[ "$status" -eq 0 ]
	[ "$(cat "$T/ufw.log")" = "$(printf 'allow 22/tcp\nallow 2222/tcp\nallow 80/tcp\nallow 443/tcp\n--force enable')" ]
}

@test "--skip-firewall configures UFW without enabling it" {
	install_sh --panel-domain panel.example.com --skip-firewall
	[ "$status" -eq 0 ]
	run ! grep -q enable "$T/ufw.log"
	grep -qx "allow 443/tcp" "$T/ufw.log"
}

@test "a failed bootstrap fails the installer, with nothing on stdout" {
	release 1.2.3 1
	install_sh --panel-domain panel.example.com
	[ "$status" -eq 1 ]
	[ -z "$output" ]
	[[ $stderr == *"run the installer again"* ]]
}

@test "a failed preflight changes nothing" {
	os_release ubuntu 24.04
	install_sh --panel-domain panel.example.com
	[ "$status" -eq 1 ]
	[ ! -e "$T/apt-get.log" ]
	[ ! -e "$T/curl.log" ]
}

# R08-D4: the release is downloaded and verified, and its version checked,
# before the installer changes the server.

# nothing_changed: no package, user, group or firewall rule, no unit and no
# agent left half-installed.
nothing_changed() {
	local log
	for log in apt-get groupadd useradd usermod ufw; do
		[ ! -e "$T/$log.log" ]
	done
	[ ! -e "$T/units/zimam-agent.socket" ]
	[ ! -e "$T/zimam-agent.zimam-new" ]
}

@test "install verifies the release before installing packages, users or firewall rules" {
	stub openssl "echo openssl >>\"\$T/calls.log\"; exec $(command -v openssl) \"\$@\""
	install_sh --panel-domain panel.example.com
	[ "$status" -eq 0 ]
	[ "$(grep -vx systemctl "$T/calls.log" | uniq | paste -sd ' ')" = "curl openssl apt-get groupadd useradd usermod ufw" ]
}

@test "a tampered agent binary is never executed" {
	installed 1.0.0
	printf '\n' >>"$T/release/zimam-agent-linux-amd64"
	install_sh --panel-domain panel.example.com
	[ "$status" -eq 1 ]
	[[ $stderr == *"The agent binary doesn't match the signed manifest."* ]]
	[ ! -e "$T/agent.log" ]
	nothing_changed
	[ "$("$T/zimam-agent" version)" = 1.0.0 ]
}

@test "install prints the verified release, key and expiry before any change" {
	install_sh --panel-domain panel.example.com
	[ "$status" -eq 0 ]
	banner=$(grep -nxF "==> Release 1.2.3, signed by dev, valid until $EXPIRES" <<<"$stderr" | cut -d: -f1)
	packages=$(grep -n "^==> Installing nginx" <<<"$stderr" | cut -d: -f1)
	[ -n "$banner" ]
	[ "$banner" -lt "$packages" ]
}

@test "a bad manifest signature installs nothing" {
	sed -i 's/"protocol": 1/"protocol": 2/' "$T/release/manifest.json"
	install_sh --panel-domain panel.example.com
	[ "$status" -eq 1 ]
	[[ $stderr == *"The release manifest's signature is not valid."* ]]
	nothing_changed
	[ ! -e "$T/zimam-agent" ]
	[ ! -e "$T/agent.log" ]
}

@test "an expired manifest changes nothing" {
	release 1.2.3 0 "$(date -u -d '1 day ago' +%Y-%m-%dT%H:%M:%SZ)"
	install_sh --panel-domain panel.example.com
	[ "$status" -eq 1 ]
	[[ $stderr == *"The release manifest expired on $EXPIRES."* ]]
	nothing_changed
	[ ! -e "$T/zimam-agent" ]
	[ ! -e "$T/agent.log" ]
}

# After a rollback the floor is above the installed agent. Without --version
# the installer takes the newest release, which is the way out.
@test "a rolled-back server gets the way out with the floor" {
	installed 1.2.0
	FLOOR=1.3.0 install_sh --panel-domain panel.example.com
	[ "$status" -eq 1 ]
	[[ $stderr == *"the newest release this server has run. Run the installer again without --version to get the newest release."* ]]
	[[ $stderr != *"--version 1.2.0"* ]]
}

@test "without --version a rolled-back server moves to a release at its floor" {
	installed 1.2.0
	FLOOR=1.2.3 install_sh --panel-domain panel.example.com
	[ "$status" -eq 0 ]
	cmp "$T/zimam-agent" "$T/release/zimam-agent-linux-amd64"
}
