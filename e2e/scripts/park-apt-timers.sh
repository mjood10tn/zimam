#!/usr/bin/env bash
# Runs on the test server, as root, from up.sh and vps/attach.sh. Installing
# Zimam turns Ubuntu's daily updates on, so stopping apt's timers beforehand
# isn't enough: between 06:00 and 07:00 UTC they upgrade packages and restart
# PHP under the tests. This moves both timers to 2099. They still count as
# enabled and active, which the automatic-updates check asks for.
set -Eeuo pipefail

for timer in apt-daily.timer apt-daily-upgrade.timer; do
	mkdir -p "/etc/systemd/system/$timer.d"
	# The empty line drops Ubuntu's own time.
	printf '[Timer]\nOnCalendar=\nOnCalendar=2099-01-01\n' >"/etc/systemd/system/$timer.d/zimam-e2e.conf"
done
systemctl daemon-reload
for timer in apt-daily.timer apt-daily-upgrade.timer; do
	times=$(systemctl show -P TimersCalendar "$timer")
	if [[ $(grep -c OnCalendar= <<<"$times") != 1 || $times != *OnCalendar=2099-* ]]; then
		echo "e2e: $timer still has another time: $times" >&2
		exit 1
	fi
done
