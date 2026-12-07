#!/usr/bin/env bash
# hcloud.py's pubkey(), the create job's reader of a vps-pubkey artifact,
# passes one ssh-ed25519 line as ssh-keygen writes it and refuses anything
# else, each with its reason: any job of the run could upload an artifact by
# that name (R08-D11, OQ16). Run by ci.yml's installer job.
set -Eeuo pipefail

here=$(cd "$(dirname "$0")" && pwd)
t=$(mktemp -d)
trap 'rm -rf "$t"' EXIT
fail() {
	printf 'FAIL  %s\n' "$*" >&2
	exit 1
}

# artifact <zip> <name>=<content>... writes a zip with one member per pair.
artifact() {
	python3 -I - "$@" <<'PY'
import sys, zipfile

with zipfile.ZipFile(sys.argv[1], "w") as z:
    for member in sys.argv[2:]:
        name, _, content = member.partition("=")
        z.writestr(name, content)
PY
}
# read_key <zip> prints what pubkey() returns; -B keeps __pycache__ out of
# the tree.
read_key() {
	python3 -I -B -c 'import sys; sys.path.insert(0, sys.argv[1]); import hcloud; print(hcloud.pubkey(sys.argv[2]))' \
		"$here/.." "$1"
}

# The flags vps.yml's test jobs use.
ssh-keygen -q -t ed25519 -N '' -C '' -f "$t/id_ed25519"
key=$(cat "$t/id_ed25519.pub")
artifact "$t/good.zip" "id_ed25519.pub=$key"$'\n'
[[ $(read_key "$t/good.zip") == "${key% }" ]] || fail "the key ssh-keygen wrote isn't read back"
echo "PASS  one ssh-ed25519 line passes"

line='not a single ssh-ed25519 public key line'
artifact "$t/two-lines.zip" "id_ed25519.pub=$key"$'\n'"$key"$'\n'
artifact "$t/rsa.zip" 'id_ed25519.pub=ssh-rsa AAAAB3NzaC1yc2EAAAADAQABAAABAQC7 x'
artifact "$t/empty.zip" 'id_ed25519.pub='
artifact "$t/crlf.zip" "id_ed25519.pub=${key% }"$'\r\n'
artifact "$t/options.zip" "id_ed25519.pub=command=\"x\" $key"
# 68 base64 characters that decode to 51 zero bytes, not an ed25519 blob.
artifact "$t/blob.zip" "id_ed25519.pub=ssh-ed25519 $(printf 'A%.0s' {1..68})"
artifact "$t/extra.zip" "id_ed25519.pub=$key" 'run.sh=echo hi'
echo 'not a zip' >"$t/not-zip.zip"
for case in "two-lines:$line" "rsa:$line" "empty:$line" "crlf:$line" "options:$line" \
	'blob:not an ssh-ed25519 key blob' 'extra:2 files, not one public key' 'not-zip:File is not a zip file'; do
	bad=${case%%:*} why=${case#*:}
	! read_key "$t/$bad.zip" >/dev/null 2>"$t/err" || fail "$bad: refused nothing"
	grep -qF "$t/$bad.zip: $why" "$t/err" || fail "$bad: not refused as \"$why\": $(cat "$t/err")"
	echo "PASS  $bad: refused, $why"
done
