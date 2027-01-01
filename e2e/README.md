# End-to-end runs

The end-to-end harness (design §14.2): a release built with the `e2e` tag and a throwaway key, installed by `install.sh` in a fresh Ubuntu 26.04 LXD container, with [Pebble](https://github.com/letsencrypt/pebble) as the ACME server. `.github/workflows/e2e.yml` runs it on every pull request and on every push to `master`, in eight jobs side by side, each on its own runner with its own container:
- `main`: every scenario, spec and probe but the upgrades, in five parts (below);
- `upgrade`: the upgrade from the previous release by the installer;
- `upgrade-v07`: v0.7.0's upgrades, rollback and key rotation;
- `upgrade-agent`: the upgrade from the previous release by the panel and the CLI.

The `e2e` job, the check branch protection requires, passes only when all eight did and the five parts' audit counts add up. When a change touches nothing but `docs/` and the Markdown files at the root (`.github/scripts/docs-only.sh`), the runs are skipped and `e2e` passes.

## The parts

`main` is a matrix of five jobs. Each builds the release, installs its own server and runs recovery, then its share of the steps below. `E2E_PART` names the part (`scripts/common.sh`); without it, as on a VPS, one server runs everything.

| Part | Runs | `scripts/seed.sh` gives it |
| --- | --- | --- |
| `sites` | the contract suite, the root-only Go tests, `m2-default`, `m3-settings`, v0.6.0's scenario and spec, the installer run again | nothing |
| `deploys` | `v02-deploy`, v1.2.0's scenarios, `v03-databases`, `v11-ai` and `v04-workers` in Chromium, `probes/deploy.sh` | PHP 8.4 as the default, Node.js 26 |
| `backups` | v0.5.0's scenario and spec, `probes/backups.sh` | PHP 8.4 as the default, MySQL |
| `workers` | v0.4.0's scenario, v0.9.0's extra domains, the panel restore through the socket and in Chromium, `probes/panel-restore-archive.sh`, `shellcheck` | PHP 8.4 as the default, Valkey, the S3 destination |
| `probes` | every other probe | PHP 8.4 as the default, MySQL, Valkey, the S3 destination, the sites `static`, `php84`, `php85` and `laravel`, `php84`'s rotated access log |

A step that needs what another part tests gets it from `scripts/seed.sh`, straight through the agent, as the actor `seed`. A new scenario goes to the part whose server already has what it needs; add to the seed only when none has.

`scenarios/audit.sh` checks each part's own log: one outcome per accepted job, the redaction, the `cli:root` steps. The checks on the whole run, that every command ran and how often, need all five logs. So each part leaves `audit-counts.json`, numbers without any params, and the `e2e` job adds them up with `scenarios/audit.py totals`. Entries by `seed` are left out of the counts, so a seed never hides a scenario that didn't run. On one server with every part, `audit.sh` runs the same totals on its one file.

## The steps, in order

This is the order on a server that runs everything. Each upgrade starts over in a fresh container: the rows from its `scripts/up.sh` on are a job of their own.

| Step | Script | Where |
| --- | --- | --- |
| LXD, the container, Pebble and `pebble-challtestsrv` | `scripts/up.sh` | host |
| A throwaway key, the e2e release, the panel with its dev dependencies, `probeclient`, the `roottest` binaries | `scripts/build.sh` | host with Go, PHP and Composer, and npm |
| Serve the release on the bridge, port 8080 | `scripts/serve-release.sh` | host |
| `curl … install.sh \| bash` in the container | `scripts/install.sh` | container |
| Done-when 1: the installer's last line is the setup link | `scenarios/m1-install.sh` | host |
| Done-when 2 and recovery, in Chromium | `scripts/browser.sh --project recovery` (`browser/`) | host |
| The contract suite against the real agent, as `zimam` | `scenarios/m1-contract.sh` | container |
| The root-only Go tests | `scenarios/m1-roottests.sh` | container |
| Done-when 3 to 7 in Chromium: install PHP 8.4, create `static`, `php84` and `php85`, issue their certificates, switch `php84` to 8.5 and back under a request loop, make 8.4 the default. The specs call `scenarios/m2-*.sh` for the checks from outside the browser | `scripts/browser.sh --project m2-default` | host |
| Monitoring, `php84`'s security settings and the log settings, in Chromium. The specs call `scenarios/m3-*.sh` for the checks from outside the browser | `scripts/browser.sh --project m3-settings` | host |
| The Git host that plays GitHub (below): a second container, `$E2E_CONTAINER-git`, holding `zimam-e2e/laravel-app`; the server's `agent.json` gets `e2e_git_host` | `githost/githost.sh up` | host |
| v0.2.0 done-when 1 to 8 in Chromium: a Laravel site connects the repository (the webhook secret and the deploy URL shown once, kept through polls, replaced by Regenerate, gone after a reload), deploys with Composer and the Laravel preset, has its `.env` edited (a refused save keeps the text), deploys again under a request loop, keeps its release through a failing script, rolls back, and deploys on a signed webhook and on its deploy URL; its Laravel log shows the app's line. The spec calls `scenarios/v02-deploy.sh` for the checks from outside the browser | `scripts/browser.sh --project v02-deploy` | host |
| v1.2.0: the site `hub`, connected by its GitHub ids without a deploy key, deploys over HTTPS with an access token of 520 characters; the token is revoked once, after the fetch, and refused afterwards; a deploy without a token or with one for another repository is refused before a job, and a fetch GitHub refuses also revokes; the site goes back to a deploy key and deploys over SSH; it moves to GitHub again, keeps the key through a deploy that fails, and loses it with the first one that succeeds; going back makes a new key; no token is in the agent's folders, the site's home or the journal. LXD only | `scenarios/v12-github.sh` | host |
| v1.2.0 in Chromium, the GitHub connection (LXD only): the owner connects the organization `zimam-e2e` with the password; the Git host's github.com makes the app from the manifest and sends the code back; the return address of an installation that doesn't exist changes nothing; after the installation the page counts one repository. The Laravel site `cloud` takes the private `zimam-e2e/laravel-app` from the list on its Deployments tab, gets no deploy key and deploys; a deploy whose token request GitHub answers with 503 once shows that it waits, and then goes live. With Auto-deploy on, a push event signed as the app's webhook deploys its commit; the same delivery again deploys nothing, and one with a wrong signature gets 404. Then it goes back to a deploy key from the tab, and to GitHub again: the key stays until the next deploy, which deletes it, and the tab asks for the rest on GitHub. GitHub got every token back, and none is in a log, a row of the panel's database, the agent's folders or the site's home. The site is deleted. Then AI access is turned on and a test AI app connects with **GitHub repositories** and Write for sites, deploys and jobs: it lists the private repository, creates `cloudai` and connects it, which asks the owner although the site is new; once approved, the site has no deploy key and deploys. The app deletes the site, again with approval, and AI access is turned off. The disconnect takes the app off the account. The code and the state are in none of Nginx's, the panel's and the journal's logs, nor in the panel's database. Afterwards the server reaches the real GitHub again. Screenshots at 400 and 1280 px go to `$E2E_WORK/screens` | `scenarios/v12-github-page.sh`, which runs `scripts/browser.sh --project v12-github` | host |
| v0.3.0 in Chromium: two Laravel sites, `alpha` and `beta`; MySQL and Valkey installed from the panel; a database each (and a second one for `alpha`, dropped again); each site's MySQL user and Valkey user, shown once, written to `.env` (the site picks `CACHE_STORE` and `QUEUE_CONNECTION` itself); the fixture app deployed, writing its own row and cache key and running a queue job through Valkey; `alpha`'s passwords rotated, which closes its queue worker, and a redeploy; `beta` deleted, first without its databases (refused) and then with them, then `alpha`. The spec calls `scenarios/v03-databases.sh` for the checks from outside the browser, among them one before-and-after file snapshot: only what installing MySQL and Valkey changes may differ | `scripts/browser.sh --project v03-databases` | host |
| v1.1.0 in Chromium, AI access, with a test AI app made of the spec itself: turned on (before that, all its addresses answer 404); the app registers, the owner signs in with 2FA on the authorize link and connects it with a return address on `127.0.0.1`; it creates the Laravel site `aiblog` with a database, connects the database and the repository, deploys and gets a certificate, all without asking, and the site answers over HTTP and HTTPS; changing the repository then asks; deleting the site asks, and happens when the owner approves on the request's page; Disconnect ends both tokens, neither is in the panel's, Nginx's or the journal's logs, and AI access is turned off again. Screenshots of the connect and the approval page at 400 and 1280 px go to `$E2E_WORK/screens`. LXD only: the site's name gets its DNS answer from challtestsrv | `scripts/browser.sh --project v11-ai` | host |
| v0.4.0: Node.js 24, a change of major to 26, an uninstall and 26 again; the Laravel site `workers` deploys with `npm ci && npm run build` in its script; a `laravel-queue` worker with 2 processes on Valkey runs a queued job; the scheduler and a `*/1` cron job run (the scheduled command's file within two minutes, the job's line in `cron.log`); a deploy and a switch to PHP 8.5 restart both processes onto the new release and binary; deleting the site leaves no unit, target, script, cron file or process. Also cron runs and `/etc/cron.allow` and `/etc/at.allow` name only root | `scenarios/v04-workers.sh` | host |
| v0.4.0 in Chromium, on the site `laravel`: a custom worker added and shown running, a cron job added with its next runs, the scheduler on and off, the Node.js page's version; both deleted again. Screenshots of the two tabs and the page at 400 and 1280 px go to `$E2E_WORK/screens` | `scripts/browser.sh --project v04-workers` | host |
| v0.5.0's sinks: a third container, `$E2E_CONTAINER-sinks`, that plays S3 (`rclone serve s3` over HTTPS, the rclone release the agent pins), SFTP (OpenSSH, user `sftpbackup`) and an SMTP server (`sinks/smtp-sink.py`); the server trusts its CA and resolves `s3-sink.zimam.test` to it. LXD only | `sinks/sinks.sh up` | host |
| v0.5.0: an S3 and an SFTP destination, tested (the SFTP host key pinned, the keys read back); a plan with a Laravel site's files, its 200,000-row database and the panel's database runs; nothing on the S3 sink is readable (no name, row, SQL or SQLite text); the database restores into a new one with the same row count and the files into `~/restores/<backup>/` with the same hash; a run whose database holds an event with `;;`, and one whose `mysqldump` is killed, each fail and keep the other parts, which restore; `keep_last 2` keeps two backups and two copies of each part; the plan's timer runs it, audited as `cli:root`; the SFTP plan runs; a test disk past 85% mails a warning through the SMTP sink, and its clear. Skipped on a VPS | `scenarios/v05-backups.sh` | host |
| v0.5.0 in Chromium: a destination added with its keys shown once and sent after their last 6 characters are typed back, tested, its keys shown again behind the password, deleted; screenshots of the Backups and Notifications pages | `scripts/browser.sh --project v05-backups` | host |
| v0.6.0: automatic security updates off (the `automatic_security_updates` check warns) and on again (it passes, and `apt-config` reads the drop-ins); Install updates now (security) waits for apt's lists lock, then reports what it upgraded and the security updates left; a reboot 30 minutes ahead shows in `system.status` and is cancelled; fail2ban bans a TEST-NET address after six failed panel sign-ins, logged by the panel's user and by nobody else, and `fail2ban.unban` lifts it; an SSH ban covers every port but 80 and 443; the sites' jail watches a new site at once and drops a destroyed one, with earlier bans kept, and counts wrong passwords, not visits without one; a repair renews jails an earlier release wrote and keeps their settings; Cloudflare mode passes `nginx -t`, a forged `CF-Connecting-IP` from outside Cloudflare keeps the real peer in the access log, and no jail bans Cloudflare's ranges until the mode is off. Where UFW is active (VPS), also a kept firewall rule for 8181, a rule nobody kept gone after 120 s, SSH moved to 22 and 2223 and kept after a login on 2223, and, with a `ListenAddress` line that sets the ports, a move to another port refused with nothing changed and the pinned ports saved and open | `scenarios/v06-security.sh` | host |
| v0.6.0 in Chromium: the Server security page with its locked firewall rules and every section, a reboot scheduled and cancelled, screenshots at 400 and 1280 px | `scripts/browser.sh --project v06-security` | host |
| v0.9.0: extra domains on one certificate, against Pebble: `www` and a second name added redirecting (each answers `301` to `https://<main>/path?q`, over HTTPS and HTTP, and the certificate's SANs list all three), then serving (`200` on each, the certificate kept), one removed (the SANs drop it, `nginx -t` passes), and every extra name removed. The names get DNS answers from challtestsrv and a line in the server's `/etc/hosts`. LXD only | `scenarios/v09-domains.sh` | host |
| v0.9.0: the panel restored from a backup through the socket, against the S3 sink: the plan's panel part is restored while `site.list` is still answered and other jobs are refused; the notification channel made after the backup is gone, a site made after it is imported, a panel-only site is removed, a GitHub account connected after the backup stays and one disconnected after it doesn't come back, the banner names the backup; the restore's wall time is printed; the undo brings the channel back; a backup whose database another install's key sealed is refused; a restore whose after-restore command fails (the scenario breaks it on purpose) puts the database from before back. LXD only | `scenarios/v09-panel-restore.sh` | host |
| v0.9.0 in Chromium: the Backups page's Restore the panel, the progress page's restart notice with no error dialog on the way, the login with the setup spec's 2FA seed, a tab left on the old session that ends on the login page, the banner's Undo restore, and a restore that fails after the swap, which the owner is told about. LXD only | `scripts/browser.sh --project v09-restore` | host |
| The caller (`nobody`, `s_php84`), protocol, validation, log and job-limit (`e2e.memhog` ends `oom-kill`) probes between two file snapshots, then the `site.destroy` symlink, deploy (`probes/deploy.sh`), database and cache (`probes/databases.sh`), workers (`probes/workers.sh`), ports (`probes/site-ports.sh`), backups (`probes/backups.sh`), database restores (`probes/restore-dump.sh`), panel restore archives (`probes/panel-restore-archive.sh`), server security (`probes/server-security.sh`), and maintenance (planted links, a 1 KiB cap, a closed log folder) probes | `probes/run-all.sh` | container |
| Done-when 11: the audit log, for every command so far | `scenarios/audit.sh` (`scenarios/audit.py`) | host |
| Running the installer again repairs, after `zimam-agent version --at-least` (D25), and waits while the panel restore lock is held | `scenarios/m1-repair.sh` | host |
| The upgrade (`upgrade`): a fresh container, Pebble and challtestsrv | `scripts/up.sh` | host |
| The previous release, built by its own `build.sh`, then rebuilt to carry `{e2e, e2e-next}` (below) | `scripts/build-previous.sh` with `E2E_PREVIOUS_ROTATE=1` | host |
| This tree as the next release, signed by `e2e-next` and carrying it alone | `scripts/build-next.sh` | host |
| Install the previous release, set it up in Chromium, provision `up-static` and `up-php`, deploy `up-repo` with a deploy key (LXD, with the Git host), then run this tree's installer: the upgrade's checks, then a refused downgrade | `scenarios/upgrade.sh` | host |
| v0.7.0 (`upgrade-v07`): a fresh container, Pebble and challtestsrv | `scripts/up.sh` | host |
| v0.7.0: three builds of this tree, `0.7.0-e2e.1`, `.2` and `.3`, with rotating throwaway keys (below) | `scripts/build-upgrades.sh` | host with Go, PHP and Composer, and npm |
| v0.7.0: install `.1`; the refusal probes; the panel upgrades to `.2` under a request loop, and a site set below the security templates is re-rendered; a failed health check swaps back; the panel rolls back to `.1`, and a release below the floor is refused; `.1` refuses `.3` and reaches it through `.2`; an automatic patch moves `.2` to `.3` | `scenarios/v07-upgrade.sh` | host |
| The upgrade by the panel and the CLI (`upgrade-agent`): a fresh container, and the same two builds as the upgrade's | `scripts/up.sh`, `scripts/build-previous.sh`, `scripts/build-next.sh` | host |
| Install the previous release, set it up, provision two sites; the panel upgrades to this tree's release under a request loop, rolls back, and `zimam-agent upgrade` moves it forward again (below) | `scenarios/upgrade-agent.sh` | host |
| Logs for a failed run, then tear down, in every job | `scripts/collect-logs.sh`, `scripts/down.sh` | host |

`up.sh` writes `$E2E_WORK/state.env` (the bridge and container addresses), and every later step reads it. `E2E_WORK` defaults to `/tmp/zimam-e2e`; `E2E_CONTAINER`, `E2E_IMAGE` and `E2E_VERSION` can be set too (`scripts/common.sh`). `serve-release.sh` serves `$E2E_WORK/dist` by default, or the release in `E2E_DIST`, and reads the version from its manifest.

## The sinks

v0.5.0's backups need somewhere to go and its notifications someone to tell. `sinks/sinks.sh up` starts one more LXD container with all three, made on the run and gone with it:
- **S3:** `rclone serve s3` on port 443 with a certificate from a CA the container makes, the bucket `zimam-e2e` in `/srv/s3`, and a random access key and secret. The binary is the agent's pinned rclone release, its zip checked against the SHA-256 in `agent/internal/rclone/binary.go`, so there is no second pin. (The plan named MinIO; rclone's own S3 server needs no second download to pin.) `sinks.sh s3-files` and `s3-grep <text>` read what landed there.
- **SFTP:** OpenSSH with a user `sftpbackup` (Ubuntu already has a system user `backup`); `sinks.sh authorize <key>` installs the agent's public key, as the owner would.
- **SMTP:** `smtp-sink.py`, standard-library Python on port 2525, without STARTTLS or a password, so the panel sends to it with Security set to `none`, as to a relay on a private address (R05-D11). `sinks.sh mail` prints what it took.

The server gets the CA in `/usr/local/share/ca-certificates/` and the S3 name in `/etc/hosts`, before the probes' first snapshot. The sinks' settings are in `$E2E_WORK/sinks/sinks.env` (0600). A VPS has no LXD on the runner, so `vps.yml` skips the backup scenario, the spec, `probes/backups.sh` and `probes/restore-dump.sh` with that reason, and `audit.sh` asks for no backup command there.

## The upgrade

`scenarios/upgrade.sh` checks that a server installed from the previous release takes this tree's release when the installer runs again (design §4, D25). It runs in a fresh container, in `e2e.yml`'s `upgrade` job. `vps.yml` runs it on a fresh amd64 server of its own, in its own `upgrade` job.

`build-previous.sh` builds the previous release with that release's own `e2e/scripts/build.sh`, unchanged, since this tree's script may rely on files the old tree lacks.
- The previous release is the highest final tag (`vX.Y.Z`, no pre-release) whose commit does not contain `HEAD`, on any branch.
  - `scripts/previous-tag.sh` finds it by version, not by name (v0.10.0 is above v0.9.0). So the checkout needs its tags (`fetch-depth: 0`).
  - A tag on another branch counts, as v0.7.2 does for v0.8.0's own commit. A tagged commit gets the tag before its own.
  - A tag on a higher minor line than the highest tag below `HEAD` is a later release on another branch. It is left out.
  - `scripts/previous-tag.sh [rev]` prints the choice for any commit and builds nothing. With no match it stops with a message.
  - A tag up to v0.7.1 (only by `E2E_PREVIOUS_TAG`) cannot install PHP on a fresh server. Its sury pin holds back the libpcre2 that sury's PHP 8.5 needs. v0.7.2 and later carry the fix.
- The tag is checked out with `git worktree add` into `$E2E_WORK/tree-previous`. The worktree is removed when the build ends, whatever the outcome.
- The old `build.sh` runs with `E2E_WORK=$E2E_WORK/release-previous`, where `build-previous.sh` copies `state.env` first. Its release, contract copy, binaries and throwaway key land there.
- `build-previous.sh` also writes `release-previous/next-version`, the version for this tree's build.

This tree's `build.sh` then builds the current release.
- `E2E_RELEASE_KEY` points it at `release-previous/keys/release-key`, so one key signs both releases.
- v0.1.0's `build.sh` reads no key variable and always makes its own key. That is why the key passes from the old build to the new one, not the other way.
- `e2e.yml` and `vps.yml` run it across a key change instead (`E2E_PREVIOUS_ROTATE=1` and `build-next.sh`, below), as v0.7.1 did with the real key. Without the variable, both builds are as described here; `upgrade.sh` runs either way, and a previous tag before v0.7.0 needs the plain form.

The installer refuses to move a server to an older release (D25), in SemVer order, where a pre-release sorts before its release. So the two builds carry explicit versions:
- the previous release is built as the tag's version (`v0.1.0` gives `0.1.0`);
- this tree is built with the patch number one higher and the pre-release `e2e` (`0.1.1-e2e`).

The settings:

| Variable | Read by | Default |
| --- | --- | --- |
| `E2E_PREVIOUS_TAG` | `build-previous.sh` | `scripts/previous-tag.sh`: the highest final tag not containing `HEAD` |
| `E2E_PREVIOUS_VERSION` | `build-previous.sh`, passed to the old `build.sh` as `E2E_VERSION` | the tag without its `v` |
| `E2E_RELEASE_KEY` | `build.sh`: sign with this private key instead of a new one | unset: a new throwaway key |
| `E2E_VERSION` | `build.sh` | `0.0.0-e2e`; set it to `release-previous/next-version` for the upgrade |
| `E2E_DIST` | `serve-release.sh` | `$E2E_WORK/dist` |
| `E2E_PREVIOUS_ROTATE` | `build-previous.sh`: `1` rebuilds the previous release across a key change (below) | unset |
| `E2E_RELEASE_KEYS_DIR`, `E2E_PREVIOUS_CHANNEL`, `E2E_PREVIOUS_CHANNEL_KEY_ID`, `E2E_MIN_UPGRADE_FROM` | `build.sh`: the key set to carry, the channel to extend, the retired key that signed that channel, the manifest's `min_upgrade_from`; `build-next.sh` sets all four | unset: `{e2e}`, a new channel, none (the channel must be signed by a carried key), none |

The scenario:
1. Serves the previous release and installs it with `scripts/install.sh`.
2. Completes setup through the setup link with the browser's `setup` project.
3. Provisions `up-static` and `up-php` through the socket with `probeclient`. `up-php` runs on the default PHP. Both must answer before the upgrade.
   In LXD, the Git host is then brought up (`githost.sh up`), and the previous release's panel creates `up-repo`, connects `zimam-e2e/laravel-app` to it with a deploy key and deploys it.
   In LXD, the sinks (a third container) then play a backup destination, and the previous release's agent backs up the panel and `up-static`; the manifest names the previous version.
4. Serves this tree's release and runs the installer again. Then:
   - `zimam-agent version` reports the new version;
   - bootstrap installed the new panel release;
   - both sites answer 200 with their placeholder;
   - `/admin/login` answers 200;
   - `zimam-agent maintenance` exits 0;
   - both sites' state files keep the `template_version` they had or, if it was below this release's security template version, record the current one after a re-render; they have no `repository`, `releases` or `keep_releases` (R02-D9);
   - both vhosts, `up-php`'s FPM pool and both sites' logrotate rules have the same SHA-256 as before the upgrade, except the files a re-render changes;
   - `up-php`'s running PHP-FPM socket, given to `s_up-php` before the upgrade, belongs to root again;
   - the upgrade installs neither MySQL nor Valkey;
   - cron runs, and `/etc/cron.allow` and `/etc/at.allow` name only root;
   - in LXD, `up-repo`'s state file has no `github` and `site.list` gives none, its deploy key is the same file with the same content, and it deploys again;
   - a new site, `up-new`, can be provisioned and answers 200;
   - the audit log has the cli:root `bootstrap` entries of both installer runs.
   - in LXD, `panel.restore` of the backup the previous release made succeeds on this one: the panel's database gets this release's tables (`sites.redirect_aliases`), `up-new` is taken from the server, `/admin/login` answers 200, the sites answer, and the panel's row for `up-repo` says `deploy_key` with its key's fingerprint.
5. Serves the previous release again and runs its installer. This is the `refuses a downgrade` case: the installer must exit non-zero with D25's message, the new agent must stay, and the audit log must not grow.

## Upgrade from the previous release across a key change

v0.7.1 moved the real release key from `dev` to `zimam-2027` (R07-D4, R071-D5): v0.7.0 is signed by `dev` and carries both, v0.7.1 is signed by `zimam-2027` and carries it alone. The release keys have not changed since, but the upgrade still runs across a change like it, with throwaway keys, from the real previous tag's code; the table takes `v0.8.1` as the previous tag:

| Release | Built by | Signed by | Agents and `install.sh` carry | `min_upgrade_from` |
| --- | --- | --- | --- | --- |
| previous (`v0.8.1` gives `0.8.1`) | the tag's own `build.sh`, then the tag's `build-release.sh` again from that build's panel | `e2e` | `{e2e, e2e-next}` | the tag's: none |
| this tree (`0.8.2-e2e`) | `build-next.sh`: this tree's `build.sh`, extending the previous release's channel | `e2e-next` | `{e2e-next}` | `release/min-upgrade-from`'s line |

`build-previous.sh` with `E2E_PREVIOUS_ROTATE=1` (a tag from v0.7.0 on) makes `e2e-next` and leaves in `release-previous/keys/`:
- `next-key`, `e2e-next`'s private key (0600);
- `next-set/`, with `e2e.pub`, `e2e-next.pub` and `active` naming `e2e-next`. The previous channel, signed by `e2e`, verifies through `e2e.pub` only because `build-next.sh` names `e2e` as the retired key (`E2E_PREVIOUS_CHANNEL_KEY_ID`).

`scenarios/upgrade.sh` runs on that pair in the upgrade's container (the installer path). `scenarios/upgrade-agent.sh` runs on the same pair in a fresh container (the `upgrade-agent` job, in `e2e.yml` and, on a server, in `vps.yml`), and checks first that the two releases are that key change. In order:
1. serve the previous release, install it, set it up (`setup`), provision `up-static` and `up-php`; both answer;
2. serve this tree's release as the latest and the previous one under `download/v<previous>/` (`E2E_RELEASES`). A request loop against both sites runs until step 5 ends, and every answer must be 200;
3. the panel upgrades (`--project v07-upgrade`). The agent and the panel's `current` say the new version; `release.json` says installed new from this tree's manifest (its `manifest_sha256`), previous old, floor new;
4. the panel rolls back (`--project v07-rollback`): the old release runs, the floor stays new, both sites answer;
5. `zimam-agent upgrade <new>` as root, on the old agent, moves it forward again; `release.json` as in step 3;
6. the audit log has `zimam.upgrade` by `user:1` and by `cli:root`, and `zimam.rollback` by `user:1`, all `ok`.

No step rewrites a served file, so it runs on a VPS too.

## v0.7.0's upgrades

`scenarios/v07-upgrade.sh` checks the agent's own upgrade path (`zimam.upgrade`, `zimam.rollback`, automatic patches) and a key rotation (R07-D4), between three builds of this tree that `scripts/build-upgrades.sh` makes in `$E2E_WORK/releases`, with throwaway keys in `$E2E_WORK/upgrade-keys`:

| Release | Signed by | Agents carry | `min_upgrade_from` |
| --- | --- | --- | --- |
| `0.7.0-e2e.1` | `e2e-a` | `{e2e-a}` | – |
| `0.7.0-e2e.2` | `e2e-a` | `{e2e-a, e2e-b}` | – |
| `0.7.0-e2e.3` | `e2e-b` | `{e2e-b}` | `0.7.0-e2e.2` |

A third key, `e2e-c`, is in no set. Each release's channel extends the previous one's, as `release.yml`'s do; `.3` names `e2e-a` as the retired key that signed `.2`'s. The panel is built once; its tarball holds no version. `serve-release.sh` with `E2E_RELEASES` serves all three under `download/v<version>/` and the one the scenario names as `latest/download/`, whose channel is also at `download/pre-release/`.

The scenario runs in LXD only: `probes/upgrade.sh` rewrites the served files on this host (and puts them back). In order:
1. install `.1`, set it up in Chromium (`setup`), provision `up-static` and `up-php`;
2. with `.2` the latest, `zimam.updates` doesn't offer it until `zimam.channel` puts the server on the pre-release channel (every e2e version is a pre-release); then `probes/upgrade.sh signed` (`probes/README.md`);
3. `up-php`'s state is set to template version 3 and its vhost edited; the panel upgrades to `.2` (`--project v07-upgrade`): Check now lists it, Upgrade with the password, and the progress follows the job through the panel's own restart without the test reloading. A request loop against both sites runs throughout and every answer must be 200. Then the agent, the panel's `current` and `release.json` say `.2` (previous `.1`, floor `.2`), and `up-php` is re-rendered (R07-D12);
4. with `.3` the latest and the panel's HTTPS on 127.0.0.1 blocked (an nftables rule in the container), `zimam-agent upgrade` to `.3` fails at its health step and swaps both back: `.2` runs, `release.json` is unchanged, `/up` answers;
5. the panel rolls back to `.1` (`--project v07-rollback`); the floor stays `.2`, and `probes/upgrade.sh floor` refuses a signed release between `.1` and `.2`;
6. on `.1`, `zimam-agent upgrade` refuses `.3` (signed by a key it doesn't carry) and reaches `.2` through `.2`'s own channel, the latest being `e2e-b`'s;
7. `zimam.auto_patch` turns automatic patches on with a window starting now, and one `zimam-maintenance.service` run moves `.2` to `.3` as `cli:root`, with a panel IP allowlist of `203.0.113.0/24` set first (no loopback): the health check still passes, and the list is cleared afterwards;
8. the audit log has the upgrades and the rollback, and both sites still answer.

A site's security template version is the same in all three builds, so step 3 sets `up-php` below it by hand: the repair's re-render is the same code path a release with a newer security version takes. `vps.yml` doesn't run this scenario.

## The Git host

v0.2.0's deploys fetch from GitHub over SSH with each site's deploy key and GitHub's pinned host keys. The run can't push to GitHub, so `githost/githost.sh` starts a Git host that plays it:
- OpenSSH, and a user `git` whose shell is `git-shell`, holding `~git/zimam-e2e/laravel-app.git` (`githost/server.sh`). Its host key is made when it starts.
- In LXD it is a second container on `lxdbr0`, reached at its address, port 22. On a VPS it is a Docker container on the runner, and a reverse SSH tunnel makes the server's own `127.0.0.1:2222` reach it.
- `up` sets `e2e_git_host` (address, port, host key) in the server's `agent.json`. Only e2e builds accept the field; a release build refuses an `agent.json` that has it. With it, `site.repo` writes the Git host's key to the site's `known_hosts` under the name `github.com`, and git's SSH command gains `-o HostKeyAlias=github.com -o HostName=<address> -o Port=<port>`. The remote is still `git@github.com:<owner>/<name>.git`, and every other option is the release build's.
- `github-up` (LXD only) also serves the repository over HTTPS, for deploys with an access token: `githost/github.py` plays `github.com` (git's `http-backend` behind a token check) and `api.github.com`, with a certificate from a CA made there. The server gets the CA in its trust store and both names in its `/etc/hosts`, so the agent and git run the release build's URLs and settings, without an e2e setting. `github-down` takes both back out: everything else in the run needs the real `github.com`. `token` lets the token on stdin fetch, and `github-log` prints the requests.
- Next to it, `githost/github_app.py` plays GitHub's side of a GitHub App, on both names: the page that makes an app from a manifest, the code exchanged once for its key, the installation, `PATCH /app/hook/config`, and access tokens for all repositories or for some ids. It checks the signature of the app's JWT. The repositories and branches it lists, and the one repository it gives by name, are the ones on disk (`zimam-e2e/laravel-app` has the id 22, its organization 11), and git fetches with its tokens until `DELETE /installation/token`. `push <commit>` prints a push event of that commit, signed with the app's webhook secret, which stays there; the browser spec sends it to the panel. `github-up` forgets every app.
- `authorize <key>` lets a site's deploy key fetch (the scenario plays the owner adding it on GitHub), `revoke <key>` takes that back, and fails for a key it doesn't have, and `commit <marker>` pushes a new commit whose `release.txt` holds the marker the app prints.

In LXD, a failed spec leaves a Playwright trace (`retain-on-failure`) in the uploaded logs. A trace of `v02-deploy` holds what the panel revealed: the webhook secret, the deploy URL's token and the site's `.env`. A trace of `v11-ai` holds the pages of the connect and approval flow and can hold the return address with its code, which is worth nothing without the verifier that stays in the test process. A trace of `v12-github` holds a return address too: its code was used once, at the Git host. They are throwaway values that work only on this run's container, which is gone when the run ends. On a VPS the server is reachable from the internet, so its logs leave the traces and setup links out (`vps/README.md`). The job log is public too, so nothing prints an unused setup link: a spec opens one with `openSetupLink` and passes any text that may hold one through `hideSetupLinks` (`browser/support.ts`), and a scenario uses `hide_setup_links` (`scripts/common.sh`).

`fixtures/laravel-app` is Laravel-shaped but needs nothing from Packagist: its `composer.json` has no dependencies, so `composer install` runs for real and writes the autoloader the app and `artisan` need, without depending on Packagist or GitHub's download limits from CI. Its `artisan` does what the Laravel preset's commands do to a release: `storage:link`, `migrate --force`, `config:cache` (from the shared `.env`), `route:cache` and `view:cache`. The app prints its release marker and `E2E_GREETING`, and `?log=<word>` writes a line to `storage/logs/laravel.log`. With the DB_ and REDIS_ keys in its `.env` (and `CACHE_STORE` and `QUEUE_CONNECTION` set to `redis`), `?db=<word>` writes a row to the site's MySQL database and reads it back, `?cache=<word>` does the same with a key in Valkey database 1 (where Laravel's Redis cache lives), `?queue=<word>` pushes a job to the Redis queue with Laravel's Lua scripts, and `?done=<word>` says whether `php artisan queue:work` ran it. Its `artisan` has `queue:work`, which ends with the error when Valkey closes its connection; each job it runs leaves `~/e2e/job-<word>` with the PHP version and the release that ran it. `schedule:run` adds a line of the same to `~/e2e/schedule.log`. `npm ci && npm run build` builds its front end in the shape Vite leaves (`public/build/manifest.json` and one asset, plus `node.txt` with the Node version), without Vite: `package.json` has no dependencies and `.npmrc` keeps npm offline, so the build needs nothing from the npm registry. No deploy script calls `cache:clear`: a site's Valkey user can't `FLUSHDB`.

## Running it locally

On an Ubuntu host with LXD, or one where `snap install lxd` works (a VM is fine), run the steps in the order above as root or as a user with sudo. `build.sh` needs Go, PHP 8.3+ with Composer, and npm. If the LXD host has none of them, run `up.sh` there first, copy its `state.env` to a machine that has them, run `build.sh` there with the same `E2E_WORK`, and copy `$E2E_WORK` back.

`scripts/as.sh <user> <command>` runs a command in the container as a user, and `scripts/down.sh` removes everything `up.sh` started.

A second run on a host that already runs one shares nothing with it when these are set (`scripts/common.sh`; the defaults are what CI uses): `E2E_WORK`, `E2E_CONTAINER`, `E2E_PORT` (the release server), `E2E_PEBBLE_PORT`, `E2E_PEBBLE_MGMT_PORT`, `E2E_DNS_PORT` and `E2E_CHALL_PORT` (Pebble and challtestsrv), `E2E_UNIT` (the host units are `$E2E_UNIT-pebble`, `-challtestsrv` and `-www`), `E2E_PROFILE` (the LXD profile `up.sh` writes and `down.sh` deletes, unless it is the default `zimam-e2e`) and `E2E_NSS_NICK` (the name Chromium's NSS database keeps the run's root under).

## A published release

`scripts/install-published.sh <tag|latest>` installs a release that is already on GitHub, by the command the README gives. It does not build or serve anything, so it skips `build.sh` and `serve-release.sh`. Run `up.sh` first, and `down.sh` after.

```bash
scripts/install-published.sh v0.8.0
E2E_EXPECT_VERSION=0.8.0 scripts/install-published.sh latest
```

- A tag runs `curl -fsSL https://github.com/mjood10tn/zimam/releases/download/<tag>/install.sh | bash -s -- --version <version> …`.
- `latest` runs `…/releases/latest/download/install.sh` with no `--version`. `E2E_EXPECT_VERSION` is then required: it is the version the run must end up with.
- With no flags it uses the same ones as `install.sh` above (Pebble in LXD, Let's Encrypt staging on a VPS). Flags you give (`--acme-server`, `--acme-ca-bundle`, `--skip-firewall`) replace all of those, so give every one you need. In LXD, `--skip-firewall` alone drops Pebble.
- `latest` means the newest full release. A pre-release such as `v0.8.0-rc.1` is installed by its tag.
- In LXD it refuses the defaults that name `zimam-e2e`. Set `E2E_CONTAINER`, `E2E_WORK`, `E2E_UNIT`, `E2E_PROFILE` and `E2E_NSS_NICK` (the name of the run's root in Chromium's shared NSS database), and the ports (`scripts/common.sh`), so it shares nothing with a run that exists.

It checks, in order:
1. The release's assets verify. It downloads every file the manifest lists, plus the manifest, the channel and their signatures, and runs `release verify -keys release/keys` on the folder (`$E2E_WORK/published`).
2. The installer exits 0 and its last line is a setup link. Its output goes to `install.out`, `install.err` and `install.status`, as `install.sh` leaves them, so `browser.sh` and `collect-logs.sh` work unchanged. `install.out` holds the setup link and is never printed, except its last line, with the token hidden, when the installer fails. `install.err`, which holds the banner, is printed whole with any setup link hidden.
3. From 0.8.0, `install.err` has the line `==> Release <version>, signed by zimam-2027, valid until <expiry>`. Older releases print no banner, so none is required.
4. `zimam-agent version` reports the version.
5. Setup and 2FA pass in Chromium (`--project setup`).
6. `https://panel.<domain>/up` answers 200 over HTTPS.
7. A static site, `up-static`, provisioned through `probeclient`, answers 200.

The server runs the published release's panel and agent, while the browser specs and `probeclient` come from the tree you run this in. A spec that changed since the release can fail on that difference.

`.github/workflows/vps-published.yml` runs the same script on real servers (`vps/README.md`).

## What it relies on

- Pebble v2.10.1 and `pebble-challtestsrv`, pinned by SHA-256 in `up.sh`. Pebble's API certificate comes from a CA made on each run; its issuing root changes on every start, so `browser.sh` fetches it each time.
- The container's `/etc/hosts` points the test names at itself and `pebble` at the host, and `challtestsrv` answers the same names for Pebble's HTTP-01 validation.
- Chromium resolves `*.zimam.test` to the container with `--host-resolver-rules`, and trusts Pebble's root through the NSS database.
