#!/usr/bin/env bash
# Tests for docs-only.sh, run by ci.yml's docs job, on a repository made
# here: each case is one commit, and the answer for it is true or false.
set -Eeuo pipefail

script=$(cd "$(dirname "$0")" && pwd)/docs-only.sh
t=$(mktemp -d)
trap 'rm -rf "$t"' EXIT
cd "$t"
git init -q
git config user.name test
git config user.email test@example.invalid
git config commit.gpgsign false

# commit <file>... writes each file anew and commits everything.
commit() {
	local f
	for f in "$@"; do
		mkdir -p "$(dirname "$f")"
		echo "$RANDOM$RANDOM" >>"$f"
	done
	git add -A
	git commit -q --allow-empty -m change
}
# wants <true|false> <what> [base] checks the answer, for the last commit by default.
wants() {
	local got
	got=$(bash "$script" "${3-HEAD^}" 2>/dev/null)
	[[ $got == "$1" ]] || {
		printf 'FAIL  %s: %s, want %s\n' "$2" "$got" "$1" >&2
		exit 1
	}
	printf 'ok    %s: %s\n' "$2" "$got"
}

commit agent/main.go docs/guide/a.md README.md
start=$(git rev-parse HEAD)
commit docs/guide/a.md README.md SECURITY.md
wants true 'docs/ and root Markdown'
commit docs/a.md agent/main.go
wants false 'docs and code'
wants false 'several commits, one with code' "$start"
commit e2e/README.md
wants false 'Markdown outside docs/ and the root'
commit docs.sh
wants false 'a root file that only starts like docs'
git mv agent/main.go docs/main.go
commit
wants false 'code moved into docs/'
git rm -q docs/a.md
commit
wants true 'a deleted doc'
commit
wants false 'no changed file'
wants false 'no base' ''
wants false 'a new branch, whose base is zeros' 0000000000000000000000000000000000000000
wants false 'a base this clone lacks' 1234567890123456789012345678901234567890
