#!/usr/bin/env bash
# Installs a published release the way the README tells an admin to, and
# checks what that gives (R08-D10):
#   install-published.sh <tag|latest> [--acme-server <url>] [--acme-ca-bundle <path>] [--skip-firewall]
# <tag> is a release tag such as v0.7.1: the command is
#   curl -fsSL https://github.com/mjood10tn/zimam/releases/download/<tag>/install.sh | bash -s -- --version <version> ...
# <latest> runs releases/latest/download/install.sh with no --version, and
# E2E_EXPECT_VERSION must name the version that should come out. With no
# flags it uses common.sh's E2E_INSTALL_FLAGS: Pebble in LXD, Let's Encrypt
# staging with the firewall on for a VPS (E2E_TARGET=vps). Any flag given
# replaces all of those, so give every ACME flag you need: --skip-firewall
# alone in LXD drops Pebble.
# "latest" resolves to the newest full release; a pre-release (an rc) is
# installed by its tag.
# After up.sh (no build.sh, no serve-release.sh: the release is the real
# one) it:
#   1. downloads every asset of the release and runs `release verify` on them;
#   2. installs, keeping install.out, install.err and install.status as
#      install.sh does, so browser.sh and collect-logs.sh work unchanged;
#   3. checks the banner "Release <version>, signed by zimam-2027, valid
#      until <expiry>" (releases from 0.8.0, which print it);
#   4. checks zimam-agent version, the panel's /up over HTTPS, setup and 2FA
#      (the browser's setup project) and a static site provisioned through
#      probeclient.
# install.out holds the setup link and a VPS job's log is public, so it is
# never printed (on a failure, only its last line, through
# hide_setup_links). install.err, which holds the banner, is printed whole
# through hide_setup_links. The server runs the published release's panel and agent
# while the browser specs and probeclient come from this tree.
# LXD needs its own E2E_CONTAINER, E2E_WORK, E2E_UNIT, E2E_PROFILE and
# E2E_NSS_NICK (and its own ports, README.md): the defaults name zimam-e2e, the CI run's, and
# are refused.
# shellcheck source=../probes/lib.sh
source "$(dirname "$0")/../probes/lib.sh"

usage="usage: install-published.sh <tag|latest> [--acme-server <url>] [--acme-ca-bundle <path>] [--skip-firewall] (flags given replace all the defaults)"
(($# >= 1)) || die "$usage"
tag=$1
shift
flags=()
while (($#)); do
	case $1 in
	--acme-server | --acme-ca-bundle)
		(($# >= 2)) || die "$1 needs a value. $usage"
		flags+=("$1" "$2")
		shift 2
		;;
	--skip-firewall)
		flags+=("$1")
		shift
		;;
	*) die "unknown argument $1. $usage" ;;
	esac
done
if ((${#flags[@]} == 0)); then
	# shellcheck disable=SC2206 # E2E_INSTALL_FLAGS holds plain words
	flags=($E2E_INSTALL_FLAGS)
fi

if [[ $E2E_TARGET == lxd ]]; then
	[[ $E2E_CONTAINER != zimam-e2e && $E2E_UNIT != zimam-e2e && $E2E_PROFILE != zimam-e2e && $E2E_WORK != /tmp/zimam-e2e && $E2E_NSS_NICK != "Zimam e2e root" ]] ||
		die "in LXD set E2E_CONTAINER, E2E_WORK, E2E_UNIT, E2E_PROFILE and E2E_NSS_NICK (and the ports): the defaults name zimam-e2e, which another run may own"
fi
[[ $E2E_WORK == /* ]] || die "E2E_WORK must be an absolute path"

# The command's URL and --version, from the tag.
base=https://github.com/mjood10tn/zimam/releases
expect=${E2E_EXPECT_VERSION:-}
if [[ $tag == latest ]]; then
	[[ -n $expect ]] || die "latest needs E2E_EXPECT_VERSION: the version it should install"
	url=$base/latest/download
	version_flag=()
else
	[[ $tag =~ ^v[0-9]+\.[0-9]+\.[0-9]+(-[0-9A-Za-z.-]+)?$ ]] || die "the tag $tag isn't vX.Y.Z or latest"
	[[ -z $expect || $expect == "${tag#v}" ]] || die "E2E_EXPECT_VERSION $expect isn't the tag's version ${tag#v}"
	expect=${tag#v}
	url=$base/download/$tag
	version_flag=(--version "$expect")
fi
[[ $expect =~ ^[0-9]+\.[0-9]+\.[0-9]+(-[0-9A-Za-z.-]+)?$ ]] || die "E2E_EXPECT_VERSION $expect isn't a release version"
# Releases from 0.8.0 print the banner; older installers don't.
core=${expect%%-*}
banner=0
[[ $(printf '%s\n' 0.8.0 "$core" | sort -V | head -n 1) == 0.8.0 ]] && banner=1

load_state
agent=/usr/local/sbin/zimam-agent

# 1. The release's assets, as published, and release verify on them: the
# manifest names every file, and the folder may hold nothing else.
dir=$E2E_WORK/published
rm -rf "$dir" && mkdir -p "$dir" "$E2E_WORK/bin"
fetch() { curl -fsS --retry 3 -L -o "$dir/$1" "$url/$1"; }
log "downloading the assets of $tag from $url"
fetch manifest.json
manifest_version=$(python3 -I -c 'import json, sys; print(json.load(open(sys.argv[1]))["version"])' "$dir/manifest.json")
[[ $manifest_version == "$expect" ]] || die "FAIL $tag: the manifest is for release $manifest_version, not $expect"
# The manifest isn't verified yet: its names must be plain file names, as
# release verify requires (artifactName), before any is fetched.
mapfile -t names < <(python3 -I -c 'import json, sys; print(*json.load(open(sys.argv[1]))["artifacts"], sep="\n")' "$dir/manifest.json")
((${#names[@]} > 0)) || die "FAIL $tag: the manifest lists no artifacts"
for name in "${names[@]}"; do
	[[ $name =~ ^[A-Za-z0-9][A-Za-z0-9._+-]*$ ]] || die "FAIL $tag: the manifest lists the artifact name '$name', which isn't a plain file name"
done
for name in manifest.json.sig channel.json channel.json.sig "${names[@]}"; do
	fetch "$name"
done
verified=$(go -C "$E2E_ROOT/agent" run ./tools/release verify -keys ../release/keys -agent-version "$expect" "$dir") ||
	die "FAIL verify: release verify refused the assets of $tag"
pass "verify: $verified"

# The probe client, as build.sh builds it, for the server's architecture.
[[ -z ${E2E_GOARCH:-} ]] || export GOARCH=$E2E_GOARCH
(cd "$E2E_ROOT/e2e/probeclient" && CGO_ENABLED=0 go build -trimpath -o "$E2E_WORK/bin/probeclient" .)

# 2. The documented command. A VPS run installs from the real release on
# the server itself; LXD gets Pebble's CA and the test names first.
if [[ $E2E_TARGET == lxd ]]; then
	lxc file push -q "$E2E_WORK/pebble/ca.pem" "$E2E_CONTAINER/root/pebble-ca.pem"
	bash "$(dirname "$0")/hosts.sh"
fi
cmd="curl -fsSL $url/install.sh | bash -s -- ${version_flag[*]} --panel-domain $E2E_PANEL ${flags[*]} --yes"
log "$cmd"
code=0
in_c bash -c "$cmd" >"$E2E_WORK/install.out" 2>"$E2E_WORK/install.err" || code=$?
hide_setup_links "$(cat "$E2E_WORK/install.err")" >&2
echo "$code" >"$E2E_WORK/install.status"
log "the installer exited $code"
last=$(tail -n 1 "$E2E_WORK/install.out")
((code == 0)) || die "FAIL install: the installer for $tag exited $code; its last line: $(hide_setup_links "$last")"
[[ $last =~ $E2E_SETUP_LINK ]] || die "FAIL install: the installer's last line isn't a setup link: $(hide_setup_links "$last")"
printf '%s\n' "$last" >"$E2E_WORK/setup-link"
pass "install: the installer for $tag exited 0 and printed a setup link"

# 3. The banner, from 0.8.0.
if ((banner)); then
	line=$(grep -xE "==> Release ${expect//./[.]}, signed by zimam-2027, valid until .+" "$E2E_WORK/install.err" || true)
	[[ -n $line ]] || die "FAIL banner: install.err has no line '==> Release $expect, signed by zimam-2027, valid until <expiry>'"
	pass "banner: $line"
else
	log "$expect is older than 0.8.0: no banner to check"
fi

# 4. The agent, setup, /up and a site.
installed=$(in_c "$agent" version)
[[ $installed == "$expect" ]] || die "FAIL version: zimam-agent version reports $installed, not $expect"
pass "version: zimam-agent version reports $expect"

bash "$E2E_ROOT/e2e/scripts/browser.sh" --project setup || die "FAIL setup: the setup project failed on $expect"
pass "setup: the admin set up through the link, with 2FA, on $expect"

# browser.sh has fetched the run's root, E2E_CA, by now.
code=$(curl -sS -m 20 -o /dev/null -w '%{http_code}' --cacert "$E2E_CA" --resolve "$E2E_PANEL:443:$CIP" "https://$E2E_PANEL/up") || code=none
[[ $code == 200 ]] || die "FAIL /up: https://$E2E_PANEL/up answered $code"
pass "/up: https://$E2E_PANEL/up answers 200"

lxc file push -q --mode 0755 "$E2E_WORK/bin/probeclient" "$E2E_CONTAINER$PROBECLIENT"
run_job site.provision "{\"name\":\"up-static\",\"domain\":\"up-static.$E2E_DOMAIN\",\"type\":\"static\"}"
# A provision job ends right after nginx reloads, and a request then can
# reach a worker that is shutting down: a failed request is tried again for
# up to 20 seconds; any HTTP answer is final.
code=none
for try in $(seq 10); do
	if code=$(curl -sS -m 10 -o "$E2E_WORK/site.body" -w '%{http_code}' --resolve "up-static.$E2E_DOMAIN:80:$CIP" "http://up-static.$E2E_DOMAIN/"); then
		break
	fi
	code=none
	((try < 10)) && sleep 2
done
[[ $code == 200 ]] || die "FAIL site: up-static answered $code"
pass "site: up-static, provisioned on $expect, answers 200"
exit "$failed"
