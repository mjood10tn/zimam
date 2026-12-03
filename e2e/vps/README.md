# The real-server run

`.github/workflows/vps.yml` runs every e2e scenario and probe from `e2e.yml`
against fresh Hetzner Cloud servers, one amd64 (`cx`) and one arm64
(`cax`), instead of an LXD container (design §14.3, D2). Each server is
installed from an e2e release with `curl | bash`, against Let's Encrypt
staging, with UFW on. `release.yml` calls it before publishing; you can also
start it by hand (Actions → vps → Run workflow).

## What a run does

Three jobs per architecture: `create` runs step 1, `vps` steps 2 and 3, and `delete` step 4.

1. `create.sh`
   - Makes a throwaway SSH key.
   - Creates the server through the API (`hcloud.py`), labelled `zimam-vps=<run>-<attempt>-<arch>`. The API picks the Ubuntu 26.04 image, the cheapest shared type with 2 cores and 4 GB, and a location that has it.
   - Waits for SSH and cloud-init, and stops apt's timers.
   - Fetches Let's Encrypt's staging roots and checks them against the SHA-256 pins in `vps.yml`.
   - Waits for sslip.io to answer the test names.
   - Leaves what the next job needs in `$E2E_WORK/access/`, uploaded as `vps-access-<arch>`.
2. `attach.sh` takes that artifact into the `vps` job: the key, the host key accepted in step 1, the staging roots, and this runner's address as the server sees it. Then the same scripts as `e2e.yml` run with `E2E_TARGET=vps`:
   - `lxc-ssh` stands in for `lxc`, so `in_c` and `lxc file push` go over SSH, through one master connection.
   - The test names sit under `<ip-with-dashes>.sslip.io` (`E2E_DOMAIN`).
   - The release is served on the server's `127.0.0.1:8080`.
   - The Git host that plays GitHub for v0.2.0's deploys (`e2e/githost`) runs in Docker on the runner; a reverse SSH tunnel, kept up by `githost.sh` until the job ends, makes the server's own `127.0.0.1:2222` reach it. Nothing stops them explicitly: the runner's cleanup ends the container and the tunnel with the job, and the `delete` job removes the server.
3. `ipv6.sh`
   - Checks the panel and the sites over IPv4 and real DNS from the runner.
   - Checks IPv6 on the server: Nginx on `[::]`, UFW's v6 rules, and `curl -6` to the server's own address.
4. `destroy.sh` deletes the server and the key, whatever happened before, unless the run was started with **keep_server**.

A third server, amd64 only to bound the cost and tagged `<run>-<attempt>-upgrade-amd64`, comes from its own `create-upgrade` job, so it can't hold up the main run. The `upgrade` job attaches to it and runs the upgrade scenario on it (`e2e/README.md`, "The upgrade"). `delete` removes it like the others. A fourth, tagged `<run>-<attempt>-upgrade-agent-amd64`, comes the same way from `create-upgrade-agent`; the `upgrade-agent` job runs the upgrade by the panel and the CLI on it (`e2e/README.md`, "Upgrade from the previous release across a key change").

`.github/workflows/vps-sweep.yml` runs `sweep.sh` daily. It deletes servers and keys labelled `zimam-vps` that are older than 3 hours, which is what a run that died before `destroy.sh` leaves behind. To test it, start `vps.yml` with **keep_server**, then start `vps-sweep.yml` with a small `hours`.

A failed browser spec's Playwright trace, in `vps-logs-<arch>`, holds what the panel revealed: the admin's throwaway password, from `v02-deploy` the webhook secret, the deploy URL's token and the site's `.env`, and from `v03-databases` each site's MySQL and Valkey passwords. They only open this run's server. With **keep_server** that server stays reachable until the sweep deletes it, so keep the artifact private until then.

## Secrets

`HCLOUD_TOKEN`: a Read & Write token for the Hetzner Cloud project. It reaches only the two jobs `create` and `delete`, neither of which runs package code: each checks the repository out fresh, sets nothing up, and runs only `create.sh` or `destroy.sh` with `hcloud.py`. The `vps` job, which runs Composer and npm code, never sees it. It gets only the artifact `vps-access-<arch>` (one day's retention): the server's address and the throwaway SSH key that opens this run's server alone.

## What isn't covered

- **Outside IPv6.** GitHub's runners have no IPv6, so traffic from outside the server over IPv6 isn't checked. A v6 firewall rule that drops outside traffic would pass.
- **IPv6 validation.** sslip.io names have only an A record, so Let's Encrypt validates over IPv4.
- **A real domain** is one variable away: set `E2E_DOMAIN` to a zone whose records point at the server.
- **Backups and notifications (v0.5.0).** The sinks (`e2e/sinks`: S3, SFTP and SMTP) run only in LXD, so `v05-backups.sh`, the `v05-backups` spec and `probes/backups.sh` skip on a VPS with that reason, and `audit.sh` asks for no backup command. Real S3 and SFTP over the internet are left to the owner's own check before a release.
