#!/usr/bin/env bash
# Fixture tests for workflow-guard.sh (R08-D11), run by ci.yml's installer job.
# Each case runs the guard on one directory under testdata/workflow-guard/
# and expects it to pass, or to fail with a matching message. The last case
# runs the guard on the real .github/workflows.
set -Eeuo pipefail

here=$(cd "$(dirname "$0")" && pwd)
guard=$here/workflow-guard.sh
data=$here/testdata/workflow-guard
t=$(mktemp -d)
trap 'rm -rf "$t"' EXIT
out=$t/out
fail() {
	printf 'FAIL  %s\n' "$*" >&2
	[[ ! -s $out ]] || cat "$out" >&2
	exit 1
}

# run <dir> runs the guard on dir, its output in $out.
run() { bash "$guard" "$1" >"$out" 2>&1; }

# passes <case>: the guard accepts testdata/workflow-guard/<case>.
passes() {
	run "$data/$1" || fail "$1: expected a pass"
	printf 'ok    %s\n' "$1"
}

# fails <case> <message>: the guard rejects the case with that message.
fails() {
	if run "$data/$1"; then fail "$1: expected a failure"; fi
	grep -qF -- "$2" "$out" || fail "$1: no message containing '$2'"
	printf 'ok    %s\n' "$1"
}

# The plan's five cases.
fails secret-pull-request "'pull_request' trigger"
fails reusable-inherit-pull-request 'secrets: inherit'
fails secret-workflow-run "'workflow_run' trigger"
passes github-token-pull-request

# Other trigger spellings.
fails block-list-bare-dash "'pull_request' trigger"
fails multiline-flow-list "'pull_request_target' trigger"
fails multiline-flow-map "'pull_request' trigger"
fails flow-map-quoted-brace "'pull_request' trigger"
fails hash-in-quoted-flow-list "'pull_request' trigger"
fails on-alias 'YAML alias'
fails on-escape 'escape in the'
fails scalar-issue-comment "'issue_comment' trigger"
fails flow-list-pull-request-target "'pull_request_target' trigger"
fails pull-request-target-only "'pull_request_target' trigger"
fails quoted-on "'pull_request' trigger"
fails no-on "no top-level 'on'"

# Every untrusted event, each put into the scalar-issue-comment fixture.
mkdir "$t/event"
for ev in pull_request pull_request_target pull_request_review pull_request_review_comment \
	workflow_run issue_comment issues discussion discussion_comment fork watch gollum; do
	sed "s/^on: issue_comment\$/on: $ev/" "$data/scalar-issue-comment/w.yml" >"$t/event/w.yml"
	if run "$t/event"; then fail "event $ev: expected a failure"; fi
	grep -qF -- "'$ev' trigger" "$out" || fail "event $ev: no message naming it"
	printf 'ok    event %s\n' "$ev"
done

# Other ways to hold a secret.
fails secret-in-comment 'secrets.X'
fails secrets-star 'secrets.*'
fails secrets-space-dot 'secrets.DEPLOY_KEY'
fails secrets-bare 'secrets expression'
fails uses-no-secrets-pull-request 'calls a workflow'
fails multiline-uses 'calls a workflow'
fails folded-uses 'calls a workflow'
fails multiline-inherit 'secrets: inherit'
fails secret-bracket "secrets[...]"
fails secret-whole 'secrets passed whole'
fails token-prefix-secret 'secrets.GITHUB_TOKEN_X'
fails remote-reusable 'calls a workflow'

# What must pass.
passes mixed-case-github-token
passes secret-push-only
passes comment-no-secrets
passes paths-workflows-pull-request
passes event-outside-on
passes id-named-secrets

# An empty directory is an error, not a pass. Git does not track one.
mkdir "$t/empty"
if run "$t/empty"; then fail 'empty directory: expected a failure'; fi
grep -qF -- 'no workflow files' "$out" || fail "empty directory: no message containing 'no workflow files'"
printf 'ok    empty directory\n'

# The real workflows.
run "$(cd "$here/../.." && pwd)/.github/workflows" || fail 'the real .github/workflows: expected a pass'
printf 'ok    real .github/workflows\n'
