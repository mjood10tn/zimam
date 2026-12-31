#!/usr/bin/env bash
# audit_lines and audit_since (probes/lib.sh) count over the rotated audit
# logs too, so a rotation at midnight between two calls changes nothing.
# Run by ci.yml's installer job. Nothing is reached: sudo and lxc are stubs
# on PATH, and the lxc one runs the command here, on a folder of its own in
# place of /var/log/zimam.
set -Eeuo pipefail

here=$(cd "$(dirname "$0")" && pwd)
t=$(mktemp -d)
trap 'rm -rf "$t"' EXIT
mkdir "$t/bin" "$t/log"
printf '#!/bin/sh\nexec "$@"\n' >"$t/bin/sudo"
cat >"$t/bin/lxc" <<EOF2
#!/usr/bin/env bash
shift 3 # exec <container> --
exec "\${@//\/var\/log\/zimam/$t/log}"
EOF2
chmod +x "$t/bin/"*
PATH=$t/bin:$PATH
export E2E_TARGET=lxd E2E_WORK=$t
# shellcheck source=../../probes/lib.sh
source "$here/../../probes/lib.sh"

# same <what> <got> <want>
same() {
	[[ $2 == "$3" ]] || die "FAIL  $1: got '$2', want '$3'"
	pass "$1"
}
# rotate <suffix> does what logrotate does with zimam-own.conf's rules: no
# new audit.log, the agent makes it with its next entry.
rotate() {
	mv "$t/log/audit.log" "$t/log/audit.log-$1"
	gzip "$t/log/audit.log-$1"
}

printf '%s\n' one two >"$t/log/audit.log"
before=$(audit_lines)
same "the live log's lines" "$before" 2
rotate 20261230-1798588815
same "no line added by a rotation" "$(audit_lines)" "$before"
same "no entry since, with no live log" "$(audit_since "$before")" ""
echo three >"$t/log/audit.log"
same "the entry after the rotation" "$(audit_since "$before")" three
rotate 20261231-1798675215
echo four >"$t/log/audit.log"
same "every log, oldest first" "$(audit_since 0 | tr '\n' ' ')" "one two three four "
rm "$t/log/"*
if (audit_lines) >/dev/null 2>&1; then die "FAIL  audit_lines succeeds with no audit log"; fi
pass "no audit log at all is an error"
