#!/usr/bin/env bash
# docs-only.sh prints true when every file changed between two commits is
# public documentation, which no end-to-end run reads: docs/ and the
# Markdown files at the root. e2e.yml skips its runs then. It prints false
# for anything else, also when it can't tell: no base (a new branch's push
# gives zeros), a base this clone doesn't have, or no changed file. A file
# moved into docs/ counts at its old path too (--no-renames).
#
#   docs-only.sh <base> [head]
set -Eeuo pipefail

base=${1:-}
head=${2:-HEAD}
if [[ -z $base ]] || ! git rev-parse -q --verify "$base^{commit}" >/dev/null ||
	! files=$(git diff --name-only --no-renames "$base" "$head" --) || [[ -z $files ]]; then
	echo false
	exit 0
fi
printf 'changed since %s:\n%s\n' "$base" "$files" >&2
if grep -qvE '^(docs/.+|[^/]+\.md)$' <<<"$files"; then
	echo false
else
	echo true
fi
