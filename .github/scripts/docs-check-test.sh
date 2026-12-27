#!/usr/bin/env bash
# Fixture tests for docs-check.sh (R08-D2 (a)), run by ci.yml's docs job.
# Each case copies the clean fixture into a throwaway git repo, plants one
# error and expects the check to fail with a matching message. Host addresses
# are assembled from parts, so no address sits in this tracked file.
set -Eeuo pipefail

here=$(cd "$(dirname "$0")" && pwd)
check=$here/docs-check.sh
t=$(mktemp -d)
trap 'rm -rf "$t"' EXIT
out=$t/out
fail() {
	printf 'FAIL  %s\n' "$*" >&2
	[[ ! -s $out ]] || cat "$out" >&2
	exit 1
}

# run <repo> runs the check in repo, its output in $out.
run() { (cd "$1" && bash "$check") >"$out" 2>&1; }

# ip4 <a> <b> <c> <d> and ip6 <x> <y> <z> (x:y::z) print an address.
ip4() {
	local IFS=.
	printf '%s' "$*"
}
ip6() { printf '%s:%s::%s' "$@"; }

# repo <name> makes a git repo from the clean fixture and prints its path.
repo() {
	local r=$t/$1
	cp -r "$here/testdata/docs-check/clean" "$r"
	git -C "$r" init -q
	git -C "$r" add .
	printf '%s\n' "$r"
}

# fails <repo> <name> <message>: the check fails in repo with that message.
fails() {
	if run "$1"; then fail "$2: expected a failure"; fi
	grep -qF -- "$3" "$out" || fail "$2: no message containing '$3'"
	printf 'ok    %s\n' "$2"
}

# rejects <name> <message> <line planted in docs/a.md, or in the file named by $4>
rejects() {
	local r file=${4:-docs/a.md}
	r=$(repo "$1")
	mkdir -p "$(dirname "$r/$file")"
	printf '%s\n' "$3" >>"$r/$file"
	git -C "$r" add "$file"
	fails "$r" "$1" "$2"
}

# An image may be binary.
r=$(repo clean)
printf 'PNG\0\0\0' >"$r/docs/logo.png"
git -C "$r" add docs/logo.png
run "$r" || fail 'clean fixture should pass'
printf 'ok    clean fixture\n'

# Local-only files: untracked, so never scanned.
mkdir -p "$r/docs/superpowers"
printf '%s\n' 'Co-Authored-By: x' '[x](nope.md) superpowers/ AGENTS.md' >"$r/docs/superpowers/x.md"
printf '%s\n' "$(ip4 192 168 1 5) Claude" >"$r/docs/STATUS.md"
run "$r" || fail 'untracked local files must not be scanned'
printf 'ok    untracked local files are ignored\n'

rejects dead-link 'dead link' '[x](nope.md)'
rejects dead-anchor 'dead anchor' '[x](b.md#nope)'
rejects dead-same-page-anchor 'dead anchor' '[x](#nope)'
rejects link-to-status 'local-only name' '[x](../docs/STATUS.md)'
rejects superpowers 'local-only name' 'See superpowers/plans.'
rejects attribution 'AI attribution' 'Co-Authored-By: someone'
rejects private-host 'IP address' "host $(ip4 192 168 1 5)"
rejects public-host 'IP address' "host $(ip4 9 9 9 9)."
rejects public-host-v6 'IP address' "host $(ip6 2606 4700 1111)"
rejects dead-link-angle 'dead link' '[x](<nope.md>)'
rejects dead-link-reference 'dead link' '[r2]: nope.md'
rejects dead-link-href 'dead link' '<a href="nope.md">x</a>'
rejects dead-anchor-emphasis 'dead anchor' '[x](#the-_big_-one)'
rejects dead-anchor-outside-docs 'dead anchor' '[x](../e2e/README.md#nope)'
rejects attribution-claude-lowercase 'AI attribution' 'see claude.ai'
rejects non-markdown-file 'AI attribution' 'Co-authored-by: someone' docs/example.conf
rejects generated-with 'AI attribution' 'Generated with a tool'
rejects dot-ai 'local-only name' 'See .ai/rules.'
rejects tracked-local-file 'local-only file is tracked' 'Clean text.' docs/STATUS.md
rejects dotted-host-after-dot 'IP address' "panel.$(ip4 9 9 9 9).sslip.io"
rejects dashed-host 'IP address' "panel.$(ip4 9 9 9 9 | tr . -).sslip.io"
rejects v6-after-colon 'IP address' "IPv6:$(ip6 2606 4700 1111)"

# The AI access guide may name Claude. That one word, in that one file.
guide=docs/guide/ai-access.md
r=$(repo guide-names-claude)
mkdir -p "$r/docs/guide"
printf '%s\n' 'Connect Claude at [claude.ai](https://claude.ai/customize/connectors).' \
	'See [Claude Code](https://code.claude.com/docs/en/mcp).' >"$r/$guide"
git -C "$r" add "$guide"
run "$r" || fail 'the AI access guide may name Claude'
printf 'ok    guide-names-claude\n'
rejects guide-co-author 'AI attribution' 'Co-Authored-By: someone' "$guide"
rejects guide-noreply 'AI attribution' 'noreply@anthropic.com' "$guide"
rejects guide-generated-with 'AI attribution' 'Generated with a tool' "$guide"
rejects guide-credit-generated 'AI attribution' 'generated with Claude' "$guide"
rejects guide-credit-written 'AI attribution' 'Written by Claude.' "$guide"
rejects guide-credit-made 'AI attribution' 'MADE WITH [Claude Code](x)' "$guide"
rejects guide-credit-created 'AI attribution' 'Created by claude' "$guide"
rejects guide-credit-co-authored 'AI attribution' 'Co-authored with Claude' "$guide"
rejects guide-local-folder 'local-only name' 'See .Claude/rules' "$guide"
rejects guide-branch 'local-only name' 'On claude/some-branch' "$guide"
rejects guide-noreply-other 'AI attribution' 'mail NoReply@example.com' "$guide"
rejects similar-name 'AI attribution' 'Connect Claude.' docs/guide/ai-access-2.md
rejects same-name-elsewhere 'AI attribution' 'Connect Claude.' docs/other/ai-access.md

# grep skips a file it reads as binary (here UTF-16), so such a file fails.
r=$(repo utf-16)
printf 'host %s\n' "$(ip4 9 9 9 9)" | iconv -t UTF-16LE >"$r/docs/install-output.txt"
git -C "$r" add docs/install-output.txt
fails "$r" utf-16 'binary file'

# grep -P failing must stop the check, not skip the address scan.
mkdir "$t/nopcre"
cat >"$t/nopcre/grep" <<EOF
#!/bin/sh
for a; do case \$a in -*P*) exit 2 ;; esac; done
exec $(command -v grep) "\$@"
EOF
chmod +x "$t/nopcre/grep"
r=$(repo nopcre-repo)
if PATH=$t/nopcre:$PATH run "$r"; then fail 'grep -P failing should fail the check'; fi
grep -qF 'grep -P failed' "$out" || fail 'grep -P failing: no message'
printf 'ok    grep -P failing stops the check\n'
