#!/usr/bin/env bats
# Step 4 of design §4: the release manifest's signature, its expiry and the
# agent's digest. Every run makes its own throwaway key: no private key is
# committed (global rule 10).

load helpers

setup_file() {
	export KEYS=$BATS_FILE_TMPDIR
	openssl genpkey -algorithm ed25519 -out "$KEYS/key.pem"
	openssl pkey -in "$KEYS/key.pem" -pubout -out "$KEYS/pub.pem"
	openssl genpkey -algorithm ed25519 -out "$KEYS/other.pem"
	openssl pkey -in "$KEYS/other.pem" -pubout -out "$KEYS/other.pub.pem"
	head -c 4096 /dev/urandom >"$KEYS/agent"
}

setup() {
	setup_installer
	R=$T/release
}

# release writes a signed v1 release into $R that expires at $1, as
# v0.1–v0.6 published.
release() {
	mkdir -p "$R"
	cp "$KEYS/agent" "$R/zimam-agent-linux-amd64"
	local sum
	sum=$(sha256sum "$R/zimam-agent-linux-amd64" | cut -d' ' -f1)
	printf '{\n  "version": "1.2.3",\n  "protocol": 1,\n  "min_agent_version": "1.2.3",\n  "panel_php_min": "8.3",\n  "expires": "%s",\n  "artifacts": {\n    "zimam-agent-linux-amd64": "sha256:%s"\n  }\n}\n' \
		"$1" "$sum" >"$R/manifest.json"
	openssl pkeyutl -sign -inkey "$KEYS/key.pem" -rawin -in "$R/manifest.json" -out "$R/manifest.json.sig"
}

# release_v2 writes a v2 release (R07-D1) naming the key $1, signed by the
# private key $2.
release_v2() {
	mkdir -p "$R"
	cp "$KEYS/agent" "$R/zimam-agent-linux-amd64"
	local sum
	sum=$(sha256sum "$R/zimam-agent-linux-amd64" | cut -d' ' -f1)
	printf '{\n  "manifest_version": 2,\n  "key_id": "%s",\n  "version": "1.2.3",\n  "protocol": 1,\n  "min_agent_version": "1.2.3",\n  "panel_php_min": "8.3",\n  "template_versions": {"current": 3, "security": 0},\n  "expires": "%s",\n  "artifacts": {\n    "zimam-agent-linux-amd64": "sha256:%s"\n  }\n}\n' \
		"$1" "$(in_days 30)" "$sum" >"$R/manifest.json"
	openssl pkeyutl -sign -inkey "$2" -rawin -in "$R/manifest.json" -out "$R/manifest.json.sig"
}

in_days() {
	date -u -d "$1 days" +%Y-%m-%dT%H:%M:%SZ
}

# verify runs verify_release with the key set dev (key.pem) and, given
# "both", zimam-2027 (other.pem) after it.
verify() {
	TEST_KEYS=$(key_line dev "$KEYS/pub.pem"; [[ ${1:-} != both ]] || key_line zimam-2027 "$KEYS/other.pub.pem")
	export TEST_KEYS
	installer 'RELEASE_KEYS=$TEST_KEYS; verify_release "$1" amd64' "$R"
}

@test "a valid release passes" {
	release "$(in_days 30)"
	verify
	[ "$status" -eq 0 ]
}

@test "a tampered manifest fails on its signature" {
	release "$(in_days 30)"
	sed -i 's/"protocol": 1/"protocol": 2/' "$R/manifest.json"
	verify
	[ "$status" -eq 1 ]
	[[ $output == *"The release manifest's signature is not valid."* ]]
}

@test "a tampered signature fails" {
	release "$(in_days 30)"
	openssl pkeyutl -sign -inkey "$KEYS/other.pem" -rawin -in "$R/manifest.json" -out "$R/manifest.json.sig"
	verify
	[ "$status" -eq 1 ]
	[[ $output == *"The release manifest's signature is not valid."* ]]
}

@test "nothing in the manifest is read before its signature passes" {
	release "$(in_days 30)"
	printf 'not json' >>"$R/manifest.json"
	verify
	[ "$status" -eq 1 ]
	[[ $output == *"signature is not valid"* ]]
	[[ $output != *Traceback* ]]
}

@test "an expired manifest fails" {
	release "$(in_days -1)"
	verify
	[ "$status" -eq 1 ]
	[[ $output == *"The release manifest expired on "* ]]
}

@test "an agent binary that doesn't match fails" {
	release "$(in_days 30)"
	printf 'x' >>"$R/zimam-agent-linux-amd64"
	verify
	[ "$status" -eq 1 ]
	[[ $output == *"The agent binary doesn't match the signed manifest."* ]]
}

@test "an architecture the manifest doesn't list fails" {
	release "$(in_days 30)"
	cp "$R/zimam-agent-linux-amd64" "$R/zimam-agent-linux-arm64"
	TEST_KEYS=$(key_line dev "$KEYS/pub.pem")
	export TEST_KEYS
	installer 'RELEASE_KEYS=$TEST_KEYS; verify_release "$1" arm64' "$R"
	[ "$status" -eq 1 ]
	[[ $output == *"doesn't list zimam-agent-linux-arm64"* ]]
}

@test "install verifies with the manifest's key" {
	release_v2 zimam-2027 "$KEYS/other.pem"
	verify both
	[ "$status" -eq 0 ]
	release_v2 dev "$KEYS/key.pem"
	verify both
	[ "$status" -eq 0 ]
}

@test "a manifest naming another key of the set than the one that signed it fails" {
	release_v2 dev "$KEYS/other.pem"
	verify both
	[ "$status" -eq 1 ]
	[[ $output == *'names the key "dev" but is signed by "zimam-2027"'* ]]
}

@test "install refuses a key not in its set" {
	release_v2 zimam-2027 "$KEYS/other.pem"
	verify
	[ "$status" -eq 1 ]
	[[ $output == *"The release manifest's signature is not valid."* ]]
}

@test "an unknown manifest_version fails" {
	release_v2 dev "$KEYS/key.pem"
	sed -i 's/"manifest_version": 2/"manifest_version": 3/' "$R/manifest.json"
	openssl pkeyutl -sign -inkey "$KEYS/key.pem" -rawin -in "$R/manifest.json" -out "$R/manifest.json.sig"
	verify
	[ "$status" -eq 1 ]
	[[ $output == *"manifest_version"* ]]
}

@test "trailing data after the manifest fails" {
	release "$(in_days 30)"
	printf '{"version": "9.9.9"}\n' >>"$R/manifest.json"
	openssl pkeyutl -sign -inkey "$KEYS/key.pem" -rawin -in "$R/manifest.json" -out "$R/manifest.json.sig"
	verify
	[ "$status" -eq 1 ]
	[[ $output != *Traceback* ]]
}
