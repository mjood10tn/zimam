#!/usr/bin/env bash
# workflow-guard.sh keeps secrets away from untrusted triggers (R08-D11).
# A workflow that an outsider can start, by a pull request, an issue, a
# discussion, a fork, a star or a wiki edit, must hold no secret. EVENTS below
# lists those events; workflow_run is one because it can follow such a run.
# Every *.yml and *.yaml in the directory (default .github/workflows) is
# checked, and a file fails if its top-level `on` block has an untrusted
# trigger and the file also holds a secret.
#
# Untrusted trigger, read from the `on` block only (the column-0 key on, "on",
# 'on' or true, up to the next top-level mapping key; nothing in it is cut, so
# comments and quoted text count too):
#   - one of EVENTS, as a whole word, in any YAML spelling;
#   - a YAML alias (*name) or a merge key (<<:), which hide the events;
#   - a backslash, which can spell an event by escapes.
# A file with no top-level `on` fails.
#
# Holds a secret, from the whole file, comments included (GitHub expands
# ${{ }} even inside a shell comment of a run: block):
#   - secrets.NAME, secrets.* or secrets .NAME, for any NAME but GITHUB_TOKEN
#     (either case; GITHUB_TOKEN_X counts);
#   - secrets[...], or a bare ${{ secrets }};
#   - secrets passed whole to a function, e.g. toJSON(secrets);
#   - secrets: inherit, on the same line or on the line under the key;
#   - a uses: whose value holds .github/workflows/, on the same line or on the
#     lines under the key (also a folded or literal value): the called
#     workflow can read the environment's secrets itself, so this goes beyond
#     what the caller names.
# Prose such as "holds no secrets." passes. So do a step or job named secrets
# (steps.secrets.outputs.x) and a path filter such as
# .github/workflows/** that no uses: holds.
#
# Threat model: this catches a maintainer's honest mistake in a base-branch
# workflow. It is not a defence against deliberate obfuscation (escapes in a
# secret name, a line-folded expression); it fails closed where that is cheap.
#
#   workflow-guard.sh [dir]
# Portable on purpose: bash, grep -E and POSIX awk (mawk on the runner).
set -Eeuo pipefail

dir=${1:-.github/workflows}
EVENTS=(pull_request pull_request_target pull_request_review pull_request_review_comment
	workflow_run issue_comment issues discussion discussion_comment fork watch gollum)
q="[\"']"
# The top-level key of the `on` block: on, "on", 'on', or true (YAML 1.1).
ON_KEY="^(${q}on${q}|on|true)[[:space:]]*:"
# Any column-0 mapping key; it ends the `on` block.
MAP_KEY="^(\"[^\"]*\"|'[^']*'|[A-Za-z0-9_-]+)[[:space:]]*:"
# A YAML alias used as a value or item, or a merge key. A cron string such as
# '*/5 * * * *' has no : , [ { - before its stars.
ALIAS_RE='(^|[:,[{-])[[:space:]]*\*[A-Za-z0-9_-]|<<[[:space:]]*:'
# Secret rules besides secrets.NAME: a regex and what it means.
SECRET_RE=("(^|[^A-Za-z0-9_.-])secrets\\[" '(^|[^A-Za-z0-9_.])secrets[[:space:]]*\}\}'
	'[(,][[:space:]]*secrets[[:space:]]*[,)]'
	'(^|[^A-Za-z0-9_])secrets[[:space:]]*:[[:space:]]*'"${q}?inherit"
	"(^|[^A-Za-z0-9_])${q}?uses${q}?[[:space:]]*:[^#]*\\.github/workflows/")
SECRET_WHAT=('secrets[...]' 'secrets expression' 'secrets passed whole' 'secrets: inherit' 'calls a workflow (.github/workflows/)')

# A uses: or secrets: key whose value starts on a later line. It prints
# "uses N" or "inherit N" for the first line under the key that holds
# .github/workflows/ or is just inherit, and nothing otherwise.
# shellcheck disable=SC2016 # awk code, not shell
MULTILINE_AWK='
function indent(s,  t) { t = s; return match(t, /^[[:space:]]*(-[[:space:]]+)*/) ? RLENGTH : 0 }
{
	if (pend != "") {
		if ($0 ~ /^[[:space:]]*$/) next
		if (indent($0) <= pind) pend = ""
		else if ($0 ~ /^[[:space:]]*#/) next
		else {
			if (pend == "uses" && $0 ~ /\.github\/workflows\//) { print "uses " NR; exit }
			if (pend == "inherit" && $0 ~ inh) { print "inherit " NR; exit }
			next
		}
	}
	kind = ""
	if (match($0, usesre)) kind = "uses"
	else if (match($0, secre)) kind = "inherit"
	if (kind == "") next
	v = substr($0, RSTART + RLENGTH)
	if (v ~ /^[[:space:]]*(#.*)?$/ || v ~ /^[[:space:]]*[>|][-+0-9]*[[:space:]]*(#.*)?$/) { pend = kind; pind = indent($0) }
}'

errors=0
reason=
# holds_secret <file> sets reason to the first secret it finds and succeeds,
# or fails when the file holds none.
holds_secret() {
	local f=$1 n m name i r
	while IFS=: read -r n m; do
		name=${m##*.}
		[[ ${name,,} != github_token ]] || continue
		reason="secrets.$name (line $n)"
		return 0
	done < <(grep -n -o -i -E '(^|[^A-Za-z0-9_.-])secrets[[:space:]]*\.[A-Za-z0-9_*-]+' "$f" || true)
	for i in "${!SECRET_RE[@]}"; do
		n=$(grep -n -m1 -i -E "${SECRET_RE[i]}" "$f" || true)
		[[ -z $n ]] || {
			reason="${SECRET_WHAT[i]} (line ${n%%:*})"
			return 0
		}
	done
	r=$(awk -v usesre="(^|[^A-Za-z0-9_])${q}?uses${q}?[[:space:]]*:" \
		-v secre="(^|[^A-Za-z0-9_])${q}?secrets${q}?[[:space:]]*:" \
		-v inh="^[[:space:]]*${q}?inherit${q}?[[:space:]]*(#.*)?\$" "$MULTILINE_AWK" "$f")
	case $r in
	uses*) reason="calls a workflow (.github/workflows/) (line ${r#* })" ;;
	inherit*) reason="secrets: inherit (line ${r#* })" ;;
	*) return 1 ;;
	esac
}

count=0
for f in "$dir"/*.yml "$dir"/*.yaml; do
	[[ -f $f ]] || continue
	count=$((count + 1))
	# The `on` block as NR:line, from its column-0 key to the next column-0
	# mapping key outside a flow [ ] or { }, whose lines may start at column 0.
	# Quoted text is left out of the bracket count, so a quoted } can't end it.
	if ! block=$(awk -v on="$ON_KEY" -v key="$MAP_KEY" '
		!(inon && depth > 0) && $0 ~ key { inon = ($0 ~ on); depth = 0; if (inon) found = 1 }
		inon {
			print NR ":" $0
			s = $0
			gsub(/"[^"]*"|\047[^\047]*\047/, "", s)
			depth += gsub(/[[{]/, "", s) - gsub(/[]}]/, "", s)
			if (depth < 0) depth = 0
		}
		END { exit(found ? 0 : 3) }' "$f"); then
		printf "%s: no top-level 'on' block\n" "$f" >&2
		errors=1
		continue
	fi
	hits=()
	for ev in "${EVENTS[@]}"; do
		n=$(grep -m1 -E "(^|[^A-Za-z0-9_])$ev([^A-Za-z0-9_]|\$)" <<<"$block" || true)
		[[ -z $n ]] || hits+=("'$ev' trigger (line ${n%%:*})")
	done
	n=$(grep -m1 -E "$ALIAS_RE" <<<"$block" || true)
	[[ -z $n ]] || hits+=("'on' block uses a YAML alias or merge key, can't read its events (line ${n%%:*})")
	n=$(grep -m1 -F $'\\' <<<"$block" || true)
	[[ -z $n ]] || hits+=("escape in the 'on' block, can't read its events (line ${n%%:*})")
	((${#hits[@]})) || continue
	if holds_secret "$f"; then
		for h in "${hits[@]}"; do
			printf '%s: %s, but it holds a secret: %s\n' "$f" "$h" "$reason" >&2
		done
		errors=1
	fi
done

((count)) || {
	printf 'workflow-guard: no workflow files in %s\n' "$dir" >&2
	exit 1
}
((!errors)) || exit 1
printf 'workflow-guard: %d workflow files OK\n' "$count"
