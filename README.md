<p align="center">
  <img src="brand/zimam-logo-horizontal.svg" alt="Zimam" width="360">
</p>

<p align="center">
  A self-hosted server control panel for Ubuntu 26.04 LTS.<br>
  Run Laravel, PHP and static sites on your own VPS, with a panel that can't hand out root.
</p>

<p align="center">
  <a href="https://github.com/mjood10tn/zimam/releases/latest">Latest release</a> ·
  <a href="#install">Install</a> ·
  <a href="#features">Features</a> ·
  <a href="#security-model">Security model</a> ·
  <a href="#development">Development</a>
</p>

---

> [!IMPORTANT]
> v1.1.3 is the current release. It covers install, sites with extra domains, PHP versions, certificates, monitoring, security settings and logs, Git deploys and Laravel sites, MySQL and Valkey, queue workers, the scheduler and cron jobs, Node.js, encrypted backups, restoring the panel from a backup, notifications, firewall, SSH, fail2ban and Cloudflare settings, OS updates, access for AI apps over MCP, and upgrades of Zimam from the panel. Some features are still missing (see [Not yet](#not-yet)). Keep backups you have tried to restore, and read the [known issues](docs/known-issues.md) before you rely on a server.

## What is Zimam?

Zimam (زِمَام, Arabic for "reins") is for solo developers who run their own VPS. You install it on a clean Ubuntu 26.04 server with one command. You then manage the server from a web panel: PHP versions, sites, Git deploys, databases and cache, HTTPS certificates, security settings, monitoring and logs.

It has two parts:

- **The agent** (`zimam-agent`) is a small Go program that runs as root. It is the only code with root privileges. It accepts a fixed set of validated commands over a Unix socket and writes every change to an audit log.
- **The panel** is a Laravel + Filament web app that runs as the unprivileged `zimam` user. It can only ask the agent to do things. It can't run shell commands as root, and it has no sudo.

## Features

**Install and access**
- One-command install on a clean server, which prints a one-time setup link.
- Two-factor authentication is required for the admin account. Login is throttled, and you can limit the panel to an IP allowlist.
- Lost your password or your 2FA device? `sudo zimam-agent panel setup-link` over SSH issues a new link.

**PHP**
- Several PHP versions side by side (8.2 to 8.5) from the [sury](https://deb.sury.org) packages. You install and remove them from the panel.
- One server default, which sets the version for new sites and for `php` over SSH.
- Each site runs on its own PHP version. You can switch a site's version with no failed requests.

**Sites**
- Static sites, generic PHP sites and Laravel sites, each with a primary domain and up to 20 extra domains, served or redirected to the primary one, on one certificate.
- Each site runs as its own Linux user (`s_<name>`) with its own PHP-FPM pool, so one site can't read another's files.
- Let's Encrypt certificates over HTTP-01, with automatic renewal and an HTTP-to-HTTPS redirect.
- Per-site security settings:
  - force HTTPS;
  - HSTS;
  - security headers;
  - IP allow and deny lists;
  - password protection;
  - blocking risky PHP functions;
  - keeping PHP inside the site's folder.

  A broken config never goes live: Zimam tests every change and rolls it back if the test fails.

**Git deploys and Laravel sites**
- From v1.2.0, connect your GitHub account once and choose a repository and branch from a list, with no key or webhook to add. See [GitHub](docs/guide/github.md).
- Or connect a repository (`owner/repo`) with a deploy key: each site gets its own, which you add on GitHub with write access off. The key can be rotated.
- The site is served from the repository's `public/` folder. A deploy without one is refused, and the live release stays.
- Zero-downtime releases. Each deploy fetches the branch, unpacks the commit into a new release folder, runs `composer install` and your deploy script as the site's user, then switches the site's `current` link to it in one step.
- Zimam keeps the last 5 releases by default (1 to 20). You can roll back to any kept release.
- Deploy from the panel, on push through GitHub (signed with HMAC-SHA256 and filtered by branch), or by calling the site's secret deploy URL. A newer deploy replaces older ones still waiting.
- Laravel sites share one `.env` and one `storage/` folder across releases, and start with a ready-made deploy script. Their Laravel log shows in the log viewer.
- An Environment tab edits the site's `.env`, behind a password confirmation. Connecting or changing the repository, changing the deploy script, and adding or editing a worker or a cron job also ask for the password.

**Monitoring and checks**
- Live CPU, memory, swap, disk, load and network figures, and a sample every minute kept for 7 days.
- A security screen that checks the server and each site, including:
  - the firewall and SSH settings;
  - pending security updates and whether a reboot is required;
  - world-writable files and home folder permissions;
  - certificates and the HTTPS redirect;
  - that every site's config still matches its template.

**Logs**
- A log viewer that can follow logs live and search them. It covers each site's Nginx and PHP logs, the system journal, SSH, Nginx, PHP-FPM, Certbot, APT and the panel's own log.
- Logs over 200 MB are rotated and compressed. Old archives are deleted after a retention period (14 days by default) and a size cap per site (5 GiB by default).
- An audit log of every change, every call that carries a secret and every rejected call. Passwords are redacted.

**Databases and cache**
- MySQL 8.4 and Valkey, installed from Ubuntu's own archive when you ask for them in the panel. A server that doesn't need them never gets them, and upgrading Zimam installs neither. Both listen on localhost only.
- Each site gets its own MySQL user (`s_<site>`) with full rights on that site's databases and nothing else. A database's name starts with `s_<site>_`, with dashes in the site's name written as underscores. You create databases from the panel and drop them there too, with a password confirmation.
- Each site gets its own Valkey user (`s_<site>`), limited to the keys and channels that start with `s_<site>:`. The Valkey `default` user is turned off.
- The panel generates each password, shows it once and never stores it. To get a new one, rotate the password on the site's Database or Cache tab, which also closes the connections made with the old one. **Write to .env** on the same tab sets the site's `DB_*` or `REDIS_*` keys and keeps every other line of its `.env`. For Valkey it writes `REDIS_CLIENT=phpredis`, `REDIS_HOST=127.0.0.1`, `REDIS_PORT=6379`, `REDIS_USERNAME`, `REDIS_PASSWORD` and `REDIS_PREFIX=s_<site>:`. It leaves `CACHE_STORE`, `QUEUE_CONNECTION` and `SESSION_DRIVER` as they are, and a site with a cached config reads the new values from its next deploy.
- Deleting a site removes its MySQL and Valkey users and the Valkey keys under its prefix. Its databases are dropped only if you tick the box, and a site that still has databases isn't deleted without it.
- There is no uninstall for MySQL or Valkey in this release.

**Workers, scheduler, cron and Node.js**
- Queue workers per site: a Laravel queue worker (connection, queues, processes, memory, tries, timeout, sleep, backoff) or your own command such as `php artisan horizon`. Each runs as the site's user in a hardened systemd unit with a memory limit, restarts after a deploy, a rollback, a `.env` save or a PHP switch, and shows as failed when it keeps crashing.
- The Laravel scheduler as one switch per site, and your own cron jobs with their next five runs shown in the server's time zone. A job still running when the next is due is skipped. Output goes to the site's `logs/cron.log`.
- Node.js 24 or 26 from NodeSource, installed, updated, switched and removed from the panel, so deploy scripts can run `npm ci && npm run build`.

**Backups**
- Back up sites' files (the shared folder and the live release), MySQL databases and, if you want, the panel's own database, to S3-compatible storage (AWS, Backblaze B2, Cloudflare R2, Wasabi, MinIO and others) or an SFTP server.
- Everything is encrypted on the server by rclone before it leaves. The panel generates the encryption keys, shows them once, and sends them only after you type back the end of the password; it never stores them. You can show them again with your password, and the read is audited.
- Plans run hourly, daily or weekly from a systemd timer, even while the panel is down, or on demand. Each keeps the last N backups plus daily, weekly and monthly ones.
- Every part of a backup is checked before it counts: the database dump to its last line, and every program's exit status. A manifest written last lists the parts that passed. If one site or database fails, the run is marked failed and names it, and the other parts can still be restored.
- Restore a database into a new database, or over an existing one with your password; restore a site's files into `~/restores/<backup>/` in its home, never over the live site. Each part's checksum is verified before anything is written.
- A database's views, triggers, stored routines and events are restored too, owned by a locked account that has rights on that one database. Objects that use another database don't work after a restore.
- Restore the panel itself from a backup that holds its database. The panel checks the copy first, keeps the database it replaces for an undo, and brings sites, services, backup plans and destinations in line with the server. Same server only.
- A database with an event that holds `;;` in its code, name or comment is left out within seconds, and the run names it, because `mysqldump` can't finish dumping it.
- SFTP servers get a key pair made on the server, and their host key is pinned on the first test (or the fingerprint you give).
- Edit a destination's settings, or pin a new SFTP host key, without losing its encryption keys.

**Notifications**
- Email (through your SMTP server), Telegram, Slack and Discord. Each channel picks its events: monitoring warnings, crash-looping workers, an unreachable agent, failed jobs, deploys, backups, certificate problems, failed security checks and automatic patches of Zimam.
- Warnings notify when they start, once a day while they last and when they clear; other events notify once. Each channel has a test button and shows its last error, and you can replace its bot token or webhook URL.
- Slack, Discord and Telegram messages go only to those services' own addresses. Tokens, webhook URLs and the SMTP password are encrypted in the panel's database.

**Server security**
- Edit the UFW firewall rules (allow, deny or rate-limit; ports and ranges; from anywhere or from listed addresses) and the SSH settings (password login, root login, ports, `MaxAuthTries`, `LoginGraceTime`) on the Server security page, with your password. The SSH, HTTP and HTTPS rules are locked, rules Zimam didn't make are listed and left alone, and root login can never be set to `yes`.
- Firewall and SSH changes are guarded: a countdown asks you to keep the change, and if you don't within 120 seconds (firewall) or 300 seconds (SSH), the server puts the previous settings back. A change that locks you out undoes itself, even across a reboot.
- fail2ban, with jails for SSH, the panel's sign-in and sites' password protection, and a list of addresses that are never banned. See who is banned and unban them from the panel, also an address the list leaves out.
- Cloudflare mode: Nginx takes the visitor's real address from Cloudflare's header, only on connections from Cloudflare's address ranges, which are refreshed weekly. Proxy every name on the server first, the panel's too. You can also open ports 80 and 443 to Cloudflare only; the panel first lists every site that would stop answering.
- OS updates: turn Ubuntu's automatic security updates on or off, with an optional automatic reboot at a set time. Install pending updates now with the live log, then reboot, schedule a reboot within 24 hours or cancel one.

**AI access**
- New in v1.1.0. Off until you turn it on. An AI app connects to the panel over MCP, and you approve it with your two-factor sign-in and password, ticking a Read and a Write box for each part of the panel.
- Most risky changes wait for your approval in Zimam. Deploys, backup runs and job cancels run at once, and a site the tool has just created needs less approval until it is set up.
- What the tool reads goes to the AI's provider. [AI access](docs/guide/ai-access.md) says which apps it was tested with. ChatGPT was not.

**Upgrades and releases**
- Upgrade Zimam from the panel's Updates screen, which lists newer releases with their notes, or over SSH with `sudo zimam-agent upgrade <version>`. The new panel is unpacked and migrated beside the live one, then the agent and the panel are swapped together and checked. If anything fails after the swap, both are swapped back. The dashboard shows a warning when a newer release is out.
- Roll back one step to the release the upgrade kept, within the same minor version, from the Updates screen or with `sudo zimam-agent rollback`.
- Automatic patch updates, off by default: once a day, inside a window you set (from 03:00 for 2 hours unless you change it), the server moves to the newest patch of its minor version. A failed automatic patch turns them off.
- After an upgrade the new agent runs `zimam-agent bootstrap --repair`, which brings the server back in line with its settings, brings fail2ban's jails up to date with your settings kept, and re-renders each site's config files when the release fixes a security issue in their templates. A site whose new files fail their test, or whose job is still running, keeps its old ones until the next repair.
- Release channel: a server is offered stable releases only, unless you choose pre-releases too on the Updates screen.
- Signed releases: each release's manifest is signed with Ed25519 and lists every file's SHA-256, and the installer and the agent check both before they run anything they downloaded. They carry the release keys named in `release/keys/active` (`zimam-2027` from v0.7.1) and refuse a manifest signed by any other key.
- A server never moves to a release older than the newest one it has run. A release can also name the oldest release that may upgrade to it (`release/min-upgrade-from`; `0.7.1` for v1.1.3).

### Databases and cache: limits to know

- **One Valkey for every site.** A site's user can read and write only the keys and channels under `s_<site>:`. It can still see other sites' key names, but not their values, through `SCAN`, `RANDOMKEY` and `DBSIZE`. Don't put anything secret in a key name. Keep `REDIS_PREFIX` at `s_<site>:` (Write to .env sets it) and don't override the prefix of the Redis connection, because a key outside that prefix is refused.
- **Denied Valkey commands.** `FLUSHDB` and `FLUSHALL`, everything in the admin and dangerous command groups, the `FUNCTION` commands and `SCRIPT KILL`, `SCRIPT FLUSH` and `SCRIPT DEBUG` are denied. So `php artisan cache:clear` and `optimize:clear` fail for a site that caches in Valkey. Use `config:clear`, `route:clear`, `view:clear`, `event:clear` or `optimize` instead.
- **MySQL binary logging is off.** Zimam turns it off, because the logs grow quickly on a small server and keep deleted site data. Installing MySQL over a server that already writes binary logs turns them off and leaves the old log files on disk. If you need replication or point-in-time recovery, turn binary logging back on yourself, in a config file in `/etc/mysql/mysql.conf.d/` whose name sorts after `zz-zimam.cnf`, which Zimam owns and rewrites.
- **Deleting a site needs its services running.** If a site has a MySQL user or databases, MySQL must be running when you delete it. If it has a Valkey user, Valkey must be. Otherwise the delete is refused and nothing changes.

## Requirements

- A **clean** Ubuntu 26.04 LTS server (amd64 or arm64), without Nginx, Apache, PHP, MySQL or MariaDB installed.
- At least 2 GB of RAM (4 GB recommended) and 15 GB free on `/`.
- Root access over SSH.
- A domain name for the panel (for example `panel.example.com`) whose DNS already points at the server. Ports 80 and 443 must be reachable for Let's Encrypt.

## Install

On the server, as root:

```bash
curl -fsSL https://github.com/mjood10tn/zimam/releases/latest/download/install.sh | sudo bash -s -- --panel-domain panel.example.com
```

To check the installer and the release before you run anything, see [Verify the install](docs/security/verify-install.md).

The installer:
1. Checks the server.
2. Downloads the agent and checks its signature, then prints the release, key and expiry it verified. No package, user or firewall rule has changed yet. (From v0.8.0; older installers install their packages and the `zimam` user first.)
3. Installs Nginx, Certbot and UFW.
4. Creates the `zimam` user.
5. Opens the firewall for SSH, HTTP and HTTPS.
6. Sets up PHP, the panel and its HTTPS certificate.

Its last line is a one-time setup link:

```
https://panel.example.com/setup/<token>
```

Open the link within 60 minutes, then set your email and password. After your first login, the panel makes you set up 2FA.

### Options

| Flag | Meaning |
| --- | --- |
| `--panel-domain <fqdn>` | Required. The panel's domain; it must already point at this server. |
| `--email <address>` | Email for the Let's Encrypt account. |
| `--php <x.y>` | Default PHP version for sites and the `php` command. Defaults to the newest supported version. |
| `--version <x.y.z>` | Release to install. Defaults to the latest. |
| `--skip-firewall` | Configure UFW but don't enable it. |
| `--yes` | Never prompt. |

### Re-running and recovery

- The installer is safe to run again. Every step checks before it acts, so a second run repairs a broken or interrupted install.
- To get a new setup link, run `sudo zimam-agent panel setup-link`. If the admin already exists, the link resets their password and 2FA. It also prints the panel IP allowlist.
- If the allowlist has locked you out, add `--clear-ip-allowlist`.
- `sudo zimam-agent bootstrap --repair` runs every install step again from the server's saved settings, except the setup link.
- The installer never moves a server to an older release than the newest one it has run. It stops and says why.

### Upgrading

- **From v0.7.1 or later:** open the panel's Updates screen and pick the release, or run `sudo zimam-agent upgrade 1.1.3` over SSH.
- **From v0.7.0:** upgrade to v0.7.2 first, the same way, then to v1.1.3. v1.1.3 accepts upgrades only from v0.7.1 or later.
- **From v0.6.0 or older:** these releases can't upgrade themselves. Run the install command above again, with the same `--panel-domain`. It moves the server to the latest release and keeps its sites and settings.
- Upgrading from v0.6.0 or older re-renders every site's config files. PHP-FPM pool sockets are then owned by root, so a site's own cron jobs and workers can no longer talk FastCGI to the pool; use the PHP CLI instead. A password-protected site with a certificate also starts redirecting HTTP to HTTPS.
- Upgrading from v0.9.1 or older re-renders every site's config files. If a site's PHP-FPM socket still belongs to the site's user, that PHP version's PHP-FPM restarts once, and the PHP requests it is running at that moment fail. See [Upgrades](docs/guide/upgrades.md).

## Security model

Zimam is built on the assumption that the web panel is the part most likely to be attacked, so the panel gets no power of its own.

- **One privileged process.** Only the agent runs as root, and its socket accepts only root and `zimam`. Every request is decoded strictly: unknown fields, duplicate keys, oversized input and invalid values are refused, and the refusal itself is audited.
- **No path from a site to root.** Root never opens files inside a site's home folder. Work there runs as the site's own user through a small helper that can't follow symlinks or `..` out of the home.
- **Safe config changes.** Every config file comes from a template, and each change is tested (`nginx -t`, `php-fpm -t`, and so on) before it goes live. If the test fails, the previous files come back.
- **Limits and sandboxes.** The agent serves at most 64 connections at once, and its systemd unit caps its memory, tasks and open files. The panel's queue and scheduler run in the same systemd sandbox as site workers. After five wrong passwords in a password confirmation, every attempt is refused for the rest of the minute, and changing the IP allowlist asks for the password.
- **Signed upgrades only.** An upgrade, whether from the panel, over SSH or by automatic patch, checks the release against a signed channel index, the release keys the agent carries and the oldest release the server may move from, and checks every file's SHA-256 before it installs anything.
- **Tested on every change.** Each commit runs the agent's golden-file and fuzz tests, then a full end-to-end install on Ubuntu 26.04. That run includes a suite of root-escalation probes, which must all be refused and must leave the system unchanged. Before each release the same suite runs on real amd64 and arm64 servers.

Found a security issue? Please report it privately, not in a public issue. See the [security policy](SECURITY.md).

## Not yet

These are planned but not in v1.1.3:

- Backups to Google Drive or Dropbox.
- Wildcard certificates and DNS-01.
- Teams (one admin account for now).

## How it fits together

```
 browser ──HTTPS──▶ Nginx ──▶ panel (Laravel + Filament, user zimam)
                                   │
                                   │ JSON over /run/zimam/agent.sock
                                   ▼
                     zimam-agent (Go, root) ──▶ Nginx, PHP-FPM, Certbot, UFW, sshd, fail2ban, apt, MySQL, Valkey, systemd, rclone
                                   │
                                   └──▶ site-user helper (runs as s_<name>)
```

| Path | Contents |
| --- | --- |
| `agent/` | The Go agent (`module github.com/mjood10tn/zimam/agent`). It uses only the standard library and `golang.org/x/sys`. |
| `contract/` | JSON Schemas for the agent's commands, generated from its Go types. CI fails when they drift. |
| `panel/` | The Laravel 13 + Filament 5 panel, on SQLite. |
| `installer/` | `install.sh` and its tests. |
| `release/` | The release public keys (`keys/<id>.pub`), the keys agents carry (`keys/active`) and the oldest release that may upgrade to this one (`min-upgrade-from`). |
| `e2e/` | The end-to-end harness: LXD and real-server runs, browser tests and the root-escalation probes. |
| `brand/` | Logo and icons. |
| `.github/workflows/` | CI, end-to-end, nightly fuzzing, real-server runs, releases and weekly re-signing of release manifests. |

## Development

### Agent

Agent work happens on Linux; on Windows, use WSL with an Ubuntu 26.04 distro. Unit tests run as an ordinary user:

```bash
cd agent && test -z "$(gofmt -l .)" && go vet ./... && go test ./...
```

Every file root writes is rendered from a template, and `agent/internal/templates/testdata/golden/` holds the expected output. After changing a template, rewrite the golden files and review the diff:

```bash
cd agent && go test ./internal/templates -update
```

CI's `configcheck` job tests each golden case in an Ubuntu 26.04 container with the tools that read it: `nginx -t`, `php-fpm<v> -t`, `apt-cache policy`, `logrotate -d` and `systemd-analyze verify`. To run it locally with Docker:

```bash
cd agent && docker build -t zimam-configcheck scripts/configcheck && bash scripts/configcheck/run.sh zimam-configcheck internal/templates/testdata/golden
```

### Panel

The panel runs locally against a fake agent (`ZIMAM_AGENT=fake`), so you don't need a server:

```bash
cd panel && composer install && cp .env.example .env && php artisan key:generate && php artisan migrate && npm ci && npm run build
```

Serve it with your usual local PHP setup (for example `herd link zimam-panel`). Run `npm run build` again after changing the theme, or keep `npm run dev` running. The tests don't need the build:

```bash
cd panel && php artisan test
```

`composer.json` sets `config.platform.php` to 8.3, the lowest PHP the panel supports, and CI tests on PHP 8.3 and 8.5. On Windows, `composer` runs through cmd, which drops a `^` typed on the command line, so write version constraints there with `~`.

### End-to-end

`e2e/README.md` explains how to run the full install and the probes in an LXD container, or against a real server.

### Checks

Every pull request must pass the `agent`, `contract`, `configcheck`, `panel`, `installer`, `e2e`, `deps` and `docs` checks.

See [CONTRIBUTING.md](CONTRIBUTING.md) for how to contribute.

## License

Zimam is licensed under Apache-2.0. See [LICENSE](LICENSE).

The copyright notices and license texts that a release has to pass on are in [THIRD_PARTY_NOTICES](THIRD_PARTY_NOTICES): for the agent binaries (Go), Filament, the front-end libraries bundled in the Filament and Livewire files, and the Inter and Atkinson Hyperlegible fonts. Each release carries it, with LICENSE, at the root of its panel tarball. The other packages in the panel keep their own license files inside the tarball, under `vendor/`.
