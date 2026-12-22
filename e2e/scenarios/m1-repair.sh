#!/usr/bin/env bash
# Running the installer again repairs the server (design §4). The installed
# agent reports its release, the new one passes `version --at-least` for it
# (D25), bootstrap finds its steps done, and the last line is a new setup
# link. The panel restore lock is held while the installer starts, so it
# has to wait for it, as for a running restore. Runs last: the new link
# replaces the one the browser tests used.
# shellcheck source=../scripts/common.sh
source "$(dirname "$0")/../scripts/common.sh"
load_state

installed=$(in_c /usr/local/sbin/zimam-agent version)
[[ $installed == "$E2E_VERSION" ]] || die "FAIL repair: the installed agent reports $installed, not $E2E_VERSION"
cmd="curl -fsSL http://$BRIDGE:$E2E_PORT/latest/download/install.sh | bash -s -- --panel-domain $E2E_PANEL"
cmd+=" $E2E_INSTALL_FLAGS --yes"
log "$cmd"

# The holder lets go when letgo appears, or after 5 minutes by itself.
held=/run/zimam-e2e-restore-held letgo=/run/zimam-e2e-restore-letgo
in_c rm -f "$held" "$letgo"
# shellcheck disable=SC2016 # the container's shell expands it
in_c flock /run/zimam/locks/panel-restore.lock bash -c 'touch "$1"
	for _ in $(seq 600); do [[ -e $2 ]] && break; sleep 0.5; done' holder "$held" "$letgo" </dev/null &
holder=$!
installer=
drop_lock() {
	in_c touch "$letgo" || true
	wait "$holder" || true
	[[ -z $installer ]] || wait "$installer" || true
	in_c rm -f "$held" "$letgo" || true
}
trap drop_lock EXIT
for _ in $(seq 60); do
	in_c test -e "$held" && break
	sleep 0.5
done
in_c test -e "$held" || die "FAIL repair: couldn't hold the panel restore lock"

waiting="Waiting for the panel's database restore to finish"
in_c bash -c "$cmd" >"$E2E_WORK/repair.out" 2>"$E2E_WORK/repair.err" </dev/null &
installer=$!
for _ in $(seq 480); do
	grep -q "$waiting" "$E2E_WORK/repair.err" && break
	kill -0 "$installer" 2>/dev/null || break
	sleep 0.5
done
in_c touch "$letgo"
code=0
wait "$installer" || code=$?
installer=
cat "$E2E_WORK/repair.err" >&2
[[ $code == 0 ]] || die "FAIL repair: the installer exited $code"
grep -q "$waiting" "$E2E_WORK/repair.err" ||
	die "FAIL repair: the installer didn't wait for the panel restore lock"
last=$(tail -n 1 "$E2E_WORK/repair.out")
[[ $last =~ $E2E_SETUP_LINK ]] ||
	die "FAIL repair: the installer's last line isn't a setup link: $(hide_setup_links "$last")"
grep -q 'panel-release: already done' "$E2E_WORK/repair.err" ||
	die "FAIL repair: bootstrap installed the panel release again"
echo "PASS  repair: the installer ran again, waited for the panel restore lock, passed the version check and printed a new setup link"
