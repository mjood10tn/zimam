# The real-server run

`.github/workflows/vps.yml` runs the e2e scenarios and probes from `e2e.yml`,
except those under "What isn't covered",
against fresh Hetzner Cloud servers, one amd64 (`cx`) and one arm64
(`cax`), instead of an LXD container (design §14.3, D2). Each server is
installed from an e2e release with `curl | bash`, against Let's Encrypt
staging, with UFW on. `release.yml` calls it before publishing; you can also
start it by hand (Actions → vps → Run workflow).

## What a run does

Three jobs per architecture: `create` runs step 1, `vps` steps 2 and 3, and `delete` step 4. `create` and `vps` start together and hand each other what they need through run artifacts (`handoff.sh`):

- The `vps` job's first step, before any package code runs, makes an SSH key pair. It uploads only the public key, as `vps-pubkey-<run>-<attempt>-<arch>`.
- `create` waits for that artifact, makes the server with that key and uploads `vps-server-<run>-<attempt>-<arch>`: the server's addresses, its host keys and the staging roots. Nothing in it opens the server.
- `handoff.sh` asks GitHub's REST API for an artifact of this run by its exact name every 15 seconds, and gives up after 20 minutes. A failed request counts as a miss. The name holds the run attempt, so a re-run never takes an earlier attempt's artifact. Only the jobs that call it get `actions: read`. If one side never uploads, the other fails after 20 minutes, and `delete` still runs.
- So re-run a failed run with **Re-run all jobs**, for `vps.yml` and for `release.yml`'s `vps` call alike. **Re-run failed jobs** can't work: a failed `vps` job runs again under the next attempt, but its `create` partner, which passed, doesn't, so the `vps` job waits 20 minutes for a server that never comes.

1. `create.sh`
   - Reads the `vps` job's public key from the artifact in memory (`hcloud.py`'s `pubkey()`). It takes only a single `ssh-ed25519` line, since any job of the run could upload an artifact by that name.
   - Creates the server through the API (`hcloud.py`), labelled `zimam-vps=<run>-<attempt>-<arch>`. The API picks the Ubuntu 26.04 image, the cheapest shared type with 2 cores and 4 GB, and a location that has it.
   - Never logs in: it waits for SSH with `ssh-keyscan` and keeps the host keys it sees first.
   - Fetches Let's Encrypt's staging roots and checks them against the SHA-256 pins in `vps.yml`.
   - Waits for sslip.io to answer the test names.
   - Leaves what the `vps` job needs in `$E2E_WORK/access/`, uploaded as `vps-server-<run>-<attempt>-<arch>`.
2. `attach.sh` takes that artifact into the `vps` job: the host keys seen in step 1, the staging roots, and this runner's address as the server sees it. It logs in with the job's own key, waits for cloud-init and stops apt's timers. Then the same scripts as `e2e.yml` run with `E2E_TARGET=vps`:
   - `lxc-ssh` stands in for `lxc`, so `in_c` and `lxc file push` go over SSH, through one master connection.
   - The test names sit under `<ip-with-dashes>.sslip.io` (`E2E_DOMAIN`).
   - The release is served on the server's `127.0.0.1:8080`.
   - The Git host that plays GitHub for v0.2.0's deploys (`e2e/githost`) runs in Docker on the runner; a reverse SSH tunnel, kept up by `githost.sh` until the job ends, makes the server's own `127.0.0.1:2222` reach it. Nothing stops them explicitly: the runner's cleanup ends the container and the tunnel with the job, and the `delete` job removes the server.
3. `ipv6.sh`
   - Checks the panel and the sites over IPv4 and real DNS from the runner.
   - Checks IPv6 on the server: Nginx on `[::]`, UFW's v6 rules, and `curl -6` to the server's own address.
4. `destroy.sh` deletes the server and the key, whatever happened before, unless the run was started with **keep_server**.

A third server, amd64 only to bound the cost and tagged `<run>-<attempt>-upgrade-amd64`, comes from its own `create-upgrade` job, so it can't hold up the main run. The `upgrade` job attaches to it and runs the upgrade scenario on it (`e2e/README.md`, "The upgrade"). `delete` removes it like the others. A fourth, tagged `<run>-<attempt>-upgrade-agent-amd64`, comes the same way from `create-upgrade-agent`; the `upgrade-agent` job runs the upgrade by the panel and the CLI on it (`e2e/README.md`, "Upgrade from the previous release across a key change"). Each of these pairs hands off the key and the server the same way, under its own tag.

`.github/workflows/vps-sweep.yml` runs `sweep.sh` daily. It deletes servers and keys labelled `zimam-vps` that are older than 3 hours, which is what a run that died before `destroy.sh` leaves behind. To test it, start `vps.yml` with **keep_server**, then start `vps-sweep.yml` with a small `hours`.

The repository is public, and any signed-in GitHub user can download a run's artifacts. So `vps-logs-<arch>`, uploaded when a job fails, is kept one day and leaves out two things:

- **Playwright's traces.** A failed browser spec's trace holds what the panel revealed: the admin's throwaway password, from `v02-deploy` the webhook secret, the deploy URL's token and the site's `.env`, and from `v03-databases` each site's MySQL and Valkey passwords. Reproduce a browser failure in LXD, where the traces stay on your machine.
- **Setup links.** `collect-logs.sh` drops every line with `/setup/` from the installer's output (`install*.out`) and from the Nginx logs. A setup link is valid for 60 minutes, and the server stays up until `delete` runs.

## Secrets and access

`HCLOUD_TOKEN`: a Read & Write token for the Hetzner Cloud project. It reaches only the jobs that create and delete servers (`create*` and `delete`, here and in `vps-published.yml`) and `vps-sweep.yml`, none of which runs package code: each checks the repository out fresh, sets nothing up, and runs only `handoff.sh`, `create.sh`, `destroy.sh` or `sweep.sh`, with `hcloud.py`. The `vps` job, which runs Composer and npm code, never sees it.

The server's root login takes the key its `vps` job made, plus the owner's key below when that is set. The private key never leaves that job's runner, and no artifact holds anything that opens the server.

`VPS_OWNER_SSH_PUBKEY` (optional) is a repository variable, not a secret: your own SSH public key. When it is set and a run is started with **keep_server**, `hcloud.py` adds it to the servers through cloud-init (`ssh_authorized_keys`), so you can log in as root until the sweep deletes them. It is never a Hetzner SSH key: parallel `create` jobs would collide on its fingerprint, and `destroy.sh` and `sweep.sh` delete every key labelled `zimam-vps`.

## A published release

`.github/workflows/vps-published.yml` installs a release that is already on GitHub, by the command the README gives, on one fresh server per architecture. It runs only when started by hand (Actions → vps-published → Run workflow), and it costs the same as a `vps.yml` run with no upgrades. Inputs:
- `tag`: a release tag such as `v0.8.0-rc.1`, or `latest`. `latest` only resolves to a full release, never a pre-release, so run an rc by its tag.
- `version`: the version it must install, such as `0.8.0`. Required for `latest`. For a tag it must be that tag's version, or left empty.
- `keep_server`: as in `vps.yml`.

Three jobs: `create` and `test` for each architecture, and `delete`. They work as in `vps.yml`: `test` makes its own SSH key and hands `create` only the public key, `create` hands back the server's addresses and host keys, only `create` and `delete` see `HCLOUD_TOKEN`, and `delete` runs whatever happened. The servers are labelled `zimam-vps=<run>-<attempt>-published-<arch>`, so `vps-sweep.yml` deletes any that a dead run leaves. The test names are under sslip.io, and the installer runs against Let's Encrypt staging with UFW on.

The `test` job runs `e2e/scripts/install-published.sh` (`e2e/README.md`, "A published release") against the server, with the tag and the version as environment variables. A failed run uploads `vps-published-logs-<arch>`, kept a day, with no Playwright traces and no setup links, as for `vps.yml`. The job log never shows a setup link either: the script never prints the installer's stdout, which holds it (only its last line, token hidden, if the installer fails), and prints its stderr, banner included, with any token hidden.

## Tests

`tests/handoff.sh` (against a stub API), `tests/pubkey.sh` (the key reader) and `tests/collect-logs.sh` (the logs on a VPS and in LXD) need no server. `ci.yml`'s `installer` job runs them in one step.

## What isn't covered

- **Outside IPv6.** GitHub's runners have no IPv6, so traffic from outside the server over IPv6 isn't checked. A v6 firewall rule that drops outside traffic would pass.
- **IPv6 validation.** sslip.io names have only an A record, so Let's Encrypt validates over IPv4.
- **A real domain** is one variable away: set `E2E_DOMAIN` to a zone whose records point at the server.
- **Automatic patches and the upgrade's refusal probes (v0.7.0).** `v07-upgrade.sh` and `probes/upgrade.sh` run only in LXD.
- **The Server security page in the browser (v0.6.0).** The `v06-security` spec runs only in LXD; `v06-security.sh` runs on both.
- **AI access (v1.1.0).** The `v11-ai` spec runs only in LXD: its site's name gets its DNS answer from challtestsrv.
- **Backups and notifications (v0.5.0).** The sinks (`e2e/sinks`: S3, SFTP and SMTP) run only in LXD, so `v05-backups.sh`, the `v05-backups` spec, `probes/backups.sh` and `probes/restore-dump.sh` skip on a VPS with that reason, and `audit.sh` asks for no backup command. Real S3 and SFTP over the internet are left to the owner's own check before a release.
