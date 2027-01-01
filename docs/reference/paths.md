# Paths

Every path Zimam owns on a server. `<name>` is a site name, `<id>` a job, plan or change id, and `<v>` a PHP version such as `8.4`. Most paths come from one place in the agent (`agent/internal/paths/paths.go`). The ones that do not, such as the agent socket unit, a site's worker target and the files inside a site's home, are listed here too.

Do not edit these files by hand unless a [guide](../guide/troubleshooting.md) tells you to. Zimam renders them from templates and overwrites them.

## On the server

### Program and configuration

| Path | What it is |
| --- | --- |
| `/usr/local/sbin/zimam-agent` | The agent binary. |
| `/usr/local/lib/zimam/agent/zimam-agent-<version>` | The agent an upgrade replaced, kept (root only) for one rollback. |
| `/etc/zimam/agent.json` | The agent's settings: panel domain, ACME settings, PHP versions, log retention and cap. |
| `/etc/zimam/installer.state` | The installer's marker, written by its preflight. |
| `/etc/zimam/logrotate.conf` | Logrotate settings for Zimam's logs. |
| `/etc/zimam/logrotate.d/` | Logrotate rules: `site-<name>.conf` for each site, and `zimam-own.conf` for the audit log and the panel's Laravel log. |
| `/etc/zimam/backup/` | Backup secrets (root only): `rclone.conf`, and for each SFTP destination `<id>.key` and `<id>.known_hosts`. |
| `/etc/zimam/valkey/` | Valkey settings: `valkey.conf`, `users.acl` and `admin.pass` (the admin password, root only). |

### Runtime files

These live in `/run`, so a reboot clears them.

| Path | What it is |
| --- | --- |
| `/run/zimam/agent.sock` | The socket the panel uses to reach the agent. |
| `/run/zimam/locks/` | Lock files. Each job subject has `<subject>.lock`, such as `site_<name>.lock` or `server.lock`. Other locks: `submit`, `audit`, `reload`, `maintenance`, `apt-repo`, `composer`, `sites`, `logrotate`, `changes`, `agent-config`, `release-swap`, `panel-restore`, `rclone`, `backup-plans`, `backup-<plan>`, `valkey-acl` and `uid`. |
| `/run/zimam/job-secrets/<id>` | A secret of a job that must never be on disk, such as a one-use access token (root only). It is there only until the job starts or is cancelled. |
| `/run/zimam/fpm-reload/<v>` | A mark that says PHP-FPM `<v>` serves new code and needs a graceful reload. |
| `/run/zimam-valkey-test/` | A scratch directory for testing a Valkey config before it goes live. |

### State

| Path | What it is |
| --- | --- |
| `/var/lib/zimam/` | The agent's state. The agent has no database; this is JSON files. |
| `/var/lib/zimam/jobs/<id>/` | A job: `spec.json`, `state.json` and `cancel.lock`. |
| `/var/lib/zimam/sites/<name>.json` | A site's state file. |
| `/var/lib/zimam/configtx/` | The record of each configuration change in flight. |
| `/var/lib/zimam/changes/<id>.json` | A guarded change waiting for its confirmation. |
| `/var/lib/zimam/certs/<name>.json` | A certificate's expiry record. `<name>` is `panel` or a site name. |
| `/var/lib/zimam/release.json` | The installed release, the one kept for a rollback, and the floor (root only). |
| `/var/lib/zimam/channel.json` | The signed release channel last downloaded and verified (root only). |
| `/var/lib/zimam/auto-patch.json` | The window and the job of the last automatic patch (root only). |
| `/var/lib/zimam/cli-runs.json` | The last 10 upgrades and rollbacks run over SSH, for the panel's history (root only). |
| `/var/lib/zimam/services.json` | Which optional services (MySQL, Valkey) Zimam installed, and their versions (root only). |
| `/var/lib/zimam/uid-highwater.json` | The highest user id given to a site user, so a deleted site's id is never reused (root only). |
| `/var/lib/zimam/updates.json` | The cached count of OS updates. |
| `/var/lib/zimam/cloudflare-ranges.json` | The Cloudflare address ranges maintenance last fetched. |
| `/var/lib/zimam/keyring-refresh.json` | Maintenance's last try at refreshing the PHP repository key. |
| `/var/lib/zimam/node-keyring-refresh.json` | The same for the Node.js repository key. |
| `/var/lib/zimam/downloads/` | Release files downloaded during an install or an upgrade (root only). |
| `/var/lib/zimam/logrotate.state` | The logrotate state of the audit log and the panel's log. |
| `/var/lib/zimam/logrotate-<name>.state` | The logrotate state of one site's logs. |
| `/var/lib/zimam/backups/` | Backup state (root only): `destinations.json`, `plans.json`, and for each plan `<plan>/runs/<backup id>.json` (root only). |
| `/var/lib/zimam/restore-spool/` | A backup part held while a restore checks its hash, before anything is written (root only). |
| `/var/lib/zimam/panel-restore.json` | The last panel restore: its backup, time, outcome and the database it kept (root only). It says `pending` while the database is being swapped; if the agent finds it so when it starts or in maintenance, it puts the database from before back. |
| `/usr/local/lib/zimam/composer/composer-<version>.phar` | The pinned Composer. |
| `/usr/local/lib/zimam/rclone/rclone-<version>` | The pinned rclone, downloaded on first backup use. |

### Logs

| Path | What it is |
| --- | --- |
| `/var/log/zimam/audit.log` | The audit log: one JSON line for each audited call or refusal. |
| `/var/log/zimam/jobs/<id>.log` | A job's log. |
| `/var/log/zimam/backups/<plan>/<backup id>.log` | A backup run's log. |
| `/var/log/zimam/sites/<name>/` | A site's `access.log` and `error.log`, and `auth-failures.log`, the wrong passwords on its password protection, for fail2ban. |

### Web server, PHP and certificates

| Path | What it is |
| --- | --- |
| `/etc/nginx/zimam/tls.conf` | The TLS settings every HTTPS site includes. |
| `/etc/nginx/zimam/<name>/` | A site's `security.conf` and `htpasswd`. |
| `/etc/nginx/sites-available/zimam-<name>.conf` | A site's Nginx configuration, linked from `/etc/nginx/sites-enabled/`. |
| `/etc/nginx/sites-available/zimam-panel.conf` | The panel's Nginx configuration, linked from `sites-enabled`. |
| `/etc/nginx/sites-available/zimam-default.conf` | The default server, which answers names no site serves, linked from `sites-enabled`. |
| `/etc/nginx/conf.d/zimam-auth-log.conf` | What the sites' `auth-failures.log` files hold. |
| `/etc/nginx/conf.d/zimam-realip.conf` | Nginx's real-IP settings. It exists only while Cloudflare mode is on. |
| `/var/www/zimam-acme/` | The web root for Let's Encrypt HTTP-01 challenges. |
| `/etc/letsencrypt/live/zimam-panel/` and `/etc/letsencrypt/live/zimam-<name>/` | Certbot's certificate for the panel and for each site. |
| `/etc/php/<v>/fpm/pool.d/zimam-<name>.conf` | A site's PHP-FPM pool. |
| `/etc/php/<v>/fpm/pool.d/zimam-panel.conf` | The panel's PHP-FPM pool. |
| `/etc/php/<v>/fpm/pool.d/00-zimam-global.conf` | PHP-FPM's global settings. |
| `/etc/php/<v>/fpm/conf.d/99-zimam.ini` | Zimam's PHP baseline settings. |
| `/run/php/zimam-<name>-<v>.sock` | A site's PHP-FPM socket. |
| `/etc/apt/keyrings/zimam-sury.gpg`, `/etc/apt/sources.list.d/zimam-sury.sources`, `/etc/apt/preferences.d/zimam-sury.pref` | The PHP package repository (sury). |
| `/etc/apt/keyrings/zimam-nodesource.gpg`, `/etc/apt/sources.list.d/zimam-nodesource.sources`, `/etc/apt/preferences.d/zimam-nodesource.pref` | The Node.js package repository (NodeSource). |

### Services and system settings

| Path | What it is |
| --- | --- |
| `/etc/systemd/system/zimam-*` | Zimam's systemd units: `zimam-panel-queue.service`, `zimam-panel-scheduler.service` and `.timer`, `zimam-maintenance.service` and `.timer`, `zimam-agent.service`, each plan's `zimam-backup-<plan>.service` and `.timer`, and each site's worker units `zimam-worker-<name>_<id>@.service` and its group target `zimam-site-<name>.target` (with its `.target.wants` directory). |
| `/etc/systemd/system/zimam-agent.socket` | The agent's socket unit, written by the installer. It listens on `/run/zimam/agent.sock`. |
| `/etc/systemd/journald.conf.d/50-zimam.conf` | Zimam's journal limits. |
| `/etc/systemd/system/<service>.service.d/50-zimam.conf` | Keeps a site's programs off MySQL's and Valkey's ports. `<service>` is `zimam-` (all of Zimam's own services), `cron`, `user@` and `php<version>-fpm`. |
| `/etc/systemd/system/valkey-server.service.d/50-zimam.conf` | Zimam's drop-in for the Valkey unit. |
| `/etc/mysql/mysql.conf.d/zz-zimam.cnf` | Zimam's MySQL drop-in. |
| `/etc/ssh/sshd_config.d/10-zimam.conf` | Zimam's SSH settings. |
| `/etc/fail2ban/jail.d/zimam.local` | Zimam's fail2ban jails. |
| `/etc/fail2ban/filter.d/zimam-panel.conf` | The filter for the panel's login jail. |
| `/etc/fail2ban/filter.d/zimam-site-auth.conf` | The filter for the sites' password protection jail. |
| `/etc/apt/apt.conf.d/21zimam-auto-upgrades` | Automatic OS updates. |
| `/etc/apt/apt.conf.d/52zimam-unattended-reboot` | Automatic reboot after updates. |
| `/etc/needrestart/conf.d/50-zimam.conf` | Zimam's needrestart settings. |
| `/etc/cron.allow` and `/etc/at.allow` | Both hold `root` and any names you add, never a site user, so site users can't use `crontab` or `at`. |

### The panel

| Path | What it is |
| --- | --- |
| `/home/zimam/` | The panel user's home. |
| `/home/zimam/panel/releases/` | Panel releases. |
| `/home/zimam/panel/current` | The running panel release. |
| `/home/zimam/panel/shared/` | Files that stay across panel releases. |
| `/home/zimam/panel/shared/database.sqlite` | The panel's database. |
| `/home/zimam/panel/shared/storage/oauth-private.key` and `oauth-public.key` | The key pair that signs [AI tools'](../guide/ai-access.md) access tokens (zimam only). Made the first time you turn AI access on. |
| `/home/zimam/panel/shared/restore/` | A panel restore's work folder (zimam only): `<backup id>/` holds the downloaded copy while it is checked, and `before-<time>.sqlite` is the database from before the last restore, which **Undo restore** puts back. A restore that fails keeps the database it took out of use there too, under the same kind of name, so nothing that was live is lost. A restore that succeeds clears everything but its own kept database. |

## Per site

A site's home is `/home/s_<name>/`. Only the site's own user and the agent's helper open files there; root never does.

| Path | What it is |
| --- | --- |
| `/home/s_<name>/site/` | The site's files. |
| `/home/s_<name>/site/releases/` | The deployed releases. |
| `/home/s_<name>/site/current` | The release being served. |
| `/home/s_<name>/site/shared/` | Files that stay across deploys: `.env` and `storage`, which each release links to. |
| `/home/s_<name>/site/repo.git` | The site's bare Git repository, fetched as the site user. |
| `/home/s_<name>/.ssh/` | The site's deploy key `zimam_deploy` (a new key waits as `zimam_deploy.new` until it replaces it) and its own `known_hosts`. A site that uses the GitHub connection needs no key: one from before is deleted after the first deploy through the connection that succeeds. |
| `/home/s_<name>/.zimam/workers/` and `/home/s_<name>/.zimam/cron/` | The scripts for the site's workers and cron jobs. The Laravel scheduler's script is `cron/scheduler.sh`. |
| `/home/s_<name>/.zimam/site.env.sh` | Holds the site's PHP version for its workers and cron jobs. Switching PHP rewrites this file, and the site's workers restart onto it. |
| `/home/s_<name>/tmp/` | The site's temporary files. |
| `/home/s_<name>/logs/php-error.log` | The site's PHP error log. |
| `/var/log/zimam/sites/<name>/access.log`, `error.log` and `auth-failures.log` | The site's Nginx logs. |
| `/var/lib/zimam/sites/<name>.json` | The site's state file. |
| `/etc/nginx/sites-available/zimam-<name>.conf` | The site's Nginx configuration. |
| `/etc/nginx/zimam/<name>/security.conf` and `htpasswd` | The site's security settings and basic-auth users. |
| `/etc/php/<v>/fpm/pool.d/zimam-<name>.conf` | The site's PHP-FPM pool. |
| `/etc/cron.d/zimam-<name>` | The site's cron jobs. |
| `/etc/zimam/logrotate.d/site-<name>.conf` | The site's log rotation rules. |

Last checked against v1.1.2.
