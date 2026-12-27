#!/usr/bin/env bash
# docs-check.sh checks the tracked public docs (R08-D2 (a)). It scans only
# what `git ls-files` lists under docs/ (any file type), plus README.md,
# SECURITY.md and CONTRIBUTING.md, never an untracked or local-only file.
# Run it from inside the repository.
#   - No local-only file may be tracked anywhere in the repository.
#   - Every scanned file goes through the leak guard: local-only names, AI
#     attribution and IP addresses. Only an image may be a binary file.
#   - Every .md file also has its relative links and #anchors checked.
#
#   docs-check.sh             link and leak checks (CI)
#   docs-check.sh --external  also check that external http(s) links answer
#                             (by hand at the release gate, never in CI)
set -Eeuo pipefail
export LC_ALL=C

# Local-only files named by their path from the repository root.
LOCAL_ROOT=(audits/ ROADMAP.md DESIGN.md PRODUCT.md AGENTS.md CLAUDE.md GEMINI.md .cursorrules
	docs/design/ prototypes/ docs/ARCHITECTURE.md docs/STATUS.md docs/CHANGELOG.md)
# Names that exist only on the owner's machine, refused in any case.
LOCAL_ONLY=(superpowers/ .superpowers "${LOCAL_ROOT[@]}")
# All local-only files as paths from the repository root.
LOCAL_PATHS=(docs/superpowers/ .superpowers/ .ai/ "${LOCAL_ROOT[@]}")
# AI attribution, refused in any case. "Generated with" is matched below only
# as written, so "generated with openssl" passes.
ATTRIBUTION=(Co-Authored-By noreply@anthropic.com Claude)

external=0
[[ ${1:-} != --external ]] || external=1

cd "$(git rev-parse --show-toplevel)"
errors=0
err() {
	printf '%s\n' "$*" >&2
	errors=1
}

while IFS= read -r -d '' f; do
	err "$f: local-only file is tracked"
done < <(git ls-files -z -- "${LOCAL_PATHS[@]}")

mapfile -d '' files < <(git ls-files -z -- docs README.md SECURITY.md CONTRIBUTING.md)
mdfiles=()
for f in "${files[@]}"; do [[ $f != *.md ]] || mdfiles+=("$f"); done
((${#mdfiles[@]})) || {
	echo 'docs-check: no tracked public docs' >&2
	exit 1
}
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT

# slugs <file> prints the #anchors of a Markdown file's headings, by GitHub's
# rules: link text only, emphasis underscores dropped (those inside code
# spans and snake_case stay), punctuation dropped, spaces to "-", a taken
# slug gets -1, -2.
# shortcut: ASCII only; the docs are English, upgrade if a heading ever holds
# other letters.
slugs() {
	awk '
	/^ *(```|~~~)/ { fence = !fence; next }
	fence { next }
	/^#+[ \t]+/ {
		h = $0
		sub(/^#+[ \t]+/, "", h); sub(/[ \t]+#+[ \t]*$/, "", h)
		while (match(h, /\[[^]]*\]\([^)]*\)/)) {
			t = substr(h, RSTART, RLENGTH); sub(/\]\(.*/, "", t); sub(/^\[/, "", t)
			h = substr(h, 1, RSTART - 1) t substr(h, RSTART + RLENGTH)
		}
		rest = h; h = ""
		while (match(rest, /`[^`]*`/)) {
			c = substr(rest, RSTART, RLENGTH); gsub(/_/, "\001", c)
			h = h substr(rest, 1, RSTART - 1) c; rest = substr(rest, RSTART + RLENGTH)
		}
		h = " " h rest " "
		while (match(h, /[^A-Za-z0-9_]_+/)) h = substr(h, 1, RSTART) substr(h, RSTART + RLENGTH)
		while (match(h, /_+[^A-Za-z0-9_]/)) h = substr(h, 1, RSTART - 1) substr(h, RSTART + RLENGTH - 1)
		h = tolower(substr(h, 2, length(h) - 2)); gsub(/\001/, "_", h)
		gsub(/[^a-z0-9 _-]/, "", h); gsub(/ /, "-", h)
		slug = h; i = 0
		while (slug in used) slug = h "-" ++i
		used[slug] = 1
		print slug
	}' "$1"
}

# --- links -> "file<TAB>line<TAB>target": [t](x), [t](<x>), [ref]: x and href="x"
awk '
function emit(t) {
	sub(/^</, "", t); sub(/>$/, "", t)
	if (t != "") print FILENAME "\t" FNR "\t" t
}
FNR == 1 { fence = 0 }
/^ *(```|~~~)/ { fence = !fence; next }
fence { next }
{
	line = $0; gsub(/`[^`]*`/, "", line)
	rest = line
	while (match(rest, /\]\(<?[^)> ]+>?/)) { emit(substr(rest, RSTART + 2, RLENGTH - 2)); rest = substr(rest, RSTART + RLENGTH) }
	rest = line
	while (match(rest, /href="[^"]*"/)) { emit(substr(rest, RSTART + 6, RLENGTH - 7)); rest = substr(rest, RSTART + RLENGTH) }
	if (match(line, /^ *\[[^]^][^]]*\]:[ \t]*<?[^ \t>]+>?/)) {
		t = substr(line, RSTART, RLENGTH); sub(/^[^]]*\]:[ \t]*/, "", t); emit(t)
	}
}' "${mdfiles[@]}" >"$tmp/links"

while IFS=$'\t' read -r f n target; do
	case $target in http://* | https://* | mailto:*) continue ;; esac
	path=${target%%#*}
	anchor=
	[[ $target != *'#'* ]] || anchor=${target#*#}
	if [[ -z $path ]]; then
		dest=$f
	else
		dest=$(realpath -m --relative-to=. "$(dirname "$f")/$path")
	fi
	if ! git ls-files --error-unmatch -- ":(literal)$dest" >/dev/null 2>&1; then
		err "$f:$n: dead link: $target"
		continue
	fi
	# The target may be any tracked .md, scanned or not. grep reads every
	# slug (no -q), so slugs never dies of a closed pipe.
	if [[ -n $anchor && $dest == *.md ]] && ! slugs "$dest" | grep -xF -- "${anchor,,}" >/dev/null; then
		err "$f:$n: dead anchor: $target"
	fi
done <"$tmp/links"

# --- leak guard

# leak <file> <label> <grep options> <pattern> [<name>] reports the first line
# of file that matches, under name (default: the pattern).
leak() {
	local hit
	if hit=$(grep -nI -m1 "$3" -- "$4" "$1"); then err "$1:${hit%%:*}: $2 '${5:-$4}'"; fi
}

for f in "${files[@]}"; do
	# grep -I skips a file it reads as binary (in this locale, one with a NUL
	# byte), so a UTF-16 text file would hide what it says.
	case ${f,,} in
	*.png | *.jpg | *.jpeg | *.gif | *.webp | *.ico) ;;
	*) cmp -s "$f" <(tr -d '\0' <"$f") || err "$f: binary file; only an image may be one" ;;
	esac
	for w in "${LOCAL_ONLY[@]}"; do leak "$f" 'local-only name' -iF "$w"; done
	# ".ai/" is matched only as a path, so "https://example.ai/" passes.
	leak "$f" 'local-only name' -iE '(^|[^[:alnum:]_.-])\.ai/' .ai/
	for w in "${ATTRIBUTION[@]}"; do
		# The AI access guide tells the owner how to connect Claude, so there
		# the word names a product. Every other attribution is still refused.
		[[ $f == docs/guide/ai-access.md && $w == Claude ]] || leak "$f" 'AI attribution' -iF "$w"
	done
	# What only that word caught there: a credit, a local folder or branch, a no-reply address.
	if [[ $f == docs/guide/ai-access.md ]]; then
		leak "$f" 'AI attribution' -iE '(generated|written|made|created|co-authored)[ -](with|by)[^.]{0,40}claude' 'a credit to Claude'
		leak "$f" 'local-only name' -iF 'claude/'
		leak "$f" 'AI attribution' -iF 'noreply@'
	fi
	leak "$f" 'AI attribution' -F 'Generated with'
done

# check_ip <file> <token> accepts a loopback, unspecified or documentation
# address, or one of the few networks (never hosts) the docs may name, and
# reports any other.
check_ip() {
	local ip=${2,,}
	case $ip in
	10.0.0.0/8 | 172.16.0.0/12 | 192.168.0.0/16) return 0 ;;
	esac
	case ${ip%%/*} in
	127.* | 0.0.0.0 | 192.0.2.* | 198.51.100.* | 203.0.113.* | ::1 | :: | 2001:db8:*) return 0 ;;
	esac
	err "$1: IP address $2"
}

# grep_p <pattern> <file> prints the matches. grep -P missing or failing
# (status 2) stops the check: it must never skip the IP scan silently.
grep_p() {
	local rc=0
	grep -oIP -- "$1" "$2" || rc=$?
	((rc < 2)) || {
		echo "docs-check: grep -P failed (status $rc)" >&2
		return 2
	}
}

for f in "${files[@]}"; do
	# IPv4, dotted or dashed (<a-b-c-d>.sslip.io): four numbers up to 255, not
	# glued to other digits, so "1.27.3" and "8.4" never match.
	toks=$(grep_p '(?<![0-9])(?<![0-9]\.)[0-9]{1,3}(\.[0-9]{1,3}){3}(/[0-9]{1,2})?(?![0-9]|\.[0-9])' "$f")
	toks+=$'\n'$(grep_p '(?<![0-9])[0-9]{1,3}(-[0-9]{1,3}){3}(?![0-9]|-[0-9])' "$f")
	while IFS= read -r tok; do
		[[ -n $tok ]] || continue
		tok=${tok//-/.}
		IFS=./ read -r a b c d _ <<<"$tok"
		((a > 255 || b > 255 || c > 255 || d > 255)) && continue
		check_ip "$f" "$tok"
	done <<<"$toks"
	# IPv6: hex groups with "::" or all eight groups (so "12:30:45" and
	# "Cache::forget" never match); "IPv6:2001:db8::1" does.
	toks=$(grep_p '(?<![0-9A-Za-z])([0-9A-Fa-f]{0,4}:){2,7}[0-9A-Fa-f]{0,4}(/[0-9]{1,3})?(?![0-9A-Za-z:])' "$f")
	while IFS= read -r tok; do
		[[ -n $tok ]] || continue
		addr=${tok%%/*}
		[[ $addr == *::* || ${addr//[^:]/} == ':::::::' ]] || continue
		check_ip "$f" "$tok"
	done <<<"$toks"
done

# --- external links (by hand)
if ((external)); then
	while IFS= read -r url; do
		curl -fsSL -o /dev/null --max-time 20 -- "$url" || err "external link does not answer: $url"
	done < <(grep -ohE 'https?://[^] )>"`]+' "${mdfiles[@]}" | sed -E 's/[.,;:]+$//' | grep -vE '://(localhost|127\.|[^/]*example\.)' | sort -u)
fi

((!errors)) || exit 1
echo "docs-check: ${#files[@]} files ok"
