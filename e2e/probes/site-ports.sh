#!/usr/bin/env bash
# A site's program that takes MySQL's or Valkey's port while the
# server is down would be sent the passwords meant for it. So every service a
# site's code can run in denies both ports: PHP-FPM, cron, Zimam's own units
# with the workers and the jobs, and the service manager a site user starts by
# turning lingering on for itself. Here, as s_php84:
#   - each of them has both ports in its SocketBindDeny;
#   - a program in each of them is refused both ports, over multipath TCP
#     too, and gets another one. The refusal comes before the check whether
#     the port is taken, so MySQL and Valkey stay up;
#   - a job that changes packages is not refused MySQL's port: at an update
#     MySQL's package starts mysqld inside the job. Valkey's stays refused.
# The kernel enforces it with a BPF program, which systemd can't load in a
# container: there a control sees that, and only the settings are checked.
# shellcheck source=lib.sh
source "$(dirname "$0")/lib.sh"

user=s_php84
uid=$(in_c id -u "$user")
# shellcheck disable=SC2016 # Python's text
bind='import socket, sys
for port, proto in ((3306, 0), (6379, 0), (6379, 262), (6390, 0)):
    s = socket.socket(socket.AF_INET, socket.SOCK_STREAM, proto)
    try:
        s.bind(("127.0.0.1", port))
        print(port, proto, "bound")
    except OSError as e:
        print(port, proto, e.strerror)'
want=$'3306 0 Operation not permitted\n6379 0 Operation not permitted\n6379 262 Operation not permitted\n6390 0 bound'

# in_unit <unit> runs the program as the site user among the unit's own.
in_unit() {
	# shellcheck disable=SC2016 # the container's shell
	in_c bash -c 'echo $$ >"/sys/fs/cgroup$(systemctl show -P ControlGroup "$1")/cgroup.procs" && exec setpriv --reuid "$2" --regid "$2" --clear-groups python3 -I -c "$3"' - "$1" "$user" "$bind" 2>&1
}

# as_manager runs it in the site user's own service manager, as the site can.
as_manager() {
	in_c systemd-run --quiet --wait --pipe -p "User=$user" env "XDG_RUNTIME_DIR=/run/user/$uid" systemd-run --user --quiet --wait --pipe python3 -I -c "$bind" 2>&1
}

in_c setpriv --reuid "$user" --regid "$user" --clear-groups loginctl enable-linger "$user" || die "$user can't turn lingering on, so this probe proves nothing: look at what changed"
trap 'in_c loginctl disable-linger "$user"; in_c systemctl stop "user@$uid.service"' EXIT
for _ in {1..20}; do
	in_c systemctl is-active --quiet "user@$uid.service" && break
	sleep 0.5
done

units=(php8.4-fpm.service cron.service zimam-agent.service zimam-panel-queue.service "user@$uid.service")
for unit in "${units[@]}"; do
	denied=$(in_c systemctl show -P SocketBindDeny "$unit" | tr ' ' '\n' | sort | paste -sd ' ')
	if [[ $denied == '3306 6379' ]]; then
		pass "$unit denies the ports 3306 and 6379"
	else
		fail "$unit denies the ports '$denied', not 3306 and 6379"
	fi
done

if in_c systemd-run --quiet --wait --pipe -p User=nobody -p SocketBindDeny=6390 python3 -I -c "$bind" 2>/dev/null | grep -qx '6390 0 bound'; then
	[[ $E2E_TARGET != vps ]] || die "this server doesn't enforce SocketBindDeny"
	echo "      a container: systemd can't load the program that refuses a port, so no port was tried"
	exit "$failed"
fi
for unit in "${units[@]}"; do
	if [[ $unit == user@* ]]; then out=$(as_manager || true); else out=$(in_unit "$unit" || true); fi
	if [[ $out == "$want" ]]; then
		pass "in $unit, $user can't listen on 3306 or 6379"
	else
		fail "in $unit, $user got: $(paste -sd ';' <<<"$out")"
	fi
done
# As the agent starts such a job (agent/internal/jobs/limits.go).
out=$(in_c systemd-run --quiet --wait --pipe --unit=zimam-job-probe -p User=nobody -p SocketBindAllow=3306 python3 -I -c "$bind" 2>&1 || true)
if grep -qxE '3306 0 (bound|Address already in use)' <<<"$out" && grep -qx '6379 0 Operation not permitted' <<<"$out"; then
	pass "a job that changes packages may listen on 3306, and not on 6379"
else
	fail "a job that changes packages got: $(paste -sd ';' <<<"$out")"
fi
exit "$failed"
