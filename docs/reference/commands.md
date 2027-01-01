# Agent commands

The panel talks to the agent only through the commands on this page. This page is generated from the agent's command registry and the JSON Schemas in `contract/schema/`. Do not edit it by hand; CI fails when it drifts.

Every command's parameters are strict: an unknown field, a duplicate key or a value outside its limits is refused. Kinds: a `read` command answers directly, a `job` command runs in its own systemd unit, and a `direct` command changes state but still answers directly. Commands marked audited write an entry to the audit log.

This page lists the schema rules. The agent also applies checks a schema cannot express, so a value that fits the rules here can still be refused.

"Or null" means the agent accepts null. "Secret" means the agent removes the value from the audit log.

## Command list

### `agent.version`

Kind: read. Audited: no.

Params: none.

### `backup.destination`

Kind: job. Audited: yes.

Params:

- `encryption_password` (string, secret): pattern `^[A-Za-z0-9_-]{43}$`
- `encryption_salt` (string, secret): pattern `^[A-Za-z0-9_-]{43}$`
- `id` (string, required): pattern `^[a-z][a-z0-9-]{0,22}[a-z0-9]$`
- `s3` (object or null)
- `s3.access_key_id` (string, required, secret): pattern `^[A-Za-z0-9/+=_.-]{1,256}$`
- `s3.bucket` (string, required): pattern `^[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]$`, not matching `\.\.|\.-|-\.|^[0-9]+\.[0-9]+\.[0-9]+\.[0-9]+$`
- `s3.endpoint` (string, required): pattern `^https://([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+([a-z]{1,63}|xn--[a-z0-9-]{0,58}[a-z0-9])(:([1-9][0-9]{0,3}|[1-5][0-9]{4}|6[0-4][0-9]{3}|65[0-4][0-9]{2}|655[0-2][0-9]|6553[0-5]))?$`, max length 267
- `s3.prefix` (string): pattern `^([a-z0-9_-]+(/[a-z0-9_-]+)*)?$`, max length 128
- `s3.region` (string, required): pattern `^[a-z0-9-]{1,32}$`
- `s3.secret_access_key` (string, required, secret): pattern `^[A-Za-z0-9/+=_.-]{1,256}$`
- `sftp` (object or null)
- `sftp.host` (string, required): pattern `^(([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+([a-z]{1,63}|xn--[a-z0-9-]{0,58}[a-z0-9])|[0-9a-f.:]+)$`, max length 253
- `sftp.host_key_fingerprint` (string): pattern `^SHA256:[A-Za-z0-9+/]{43}$`
- `sftp.path` (string): pattern `^([a-z0-9_-]+(/[a-z0-9_-]+)*)?$`, max length 128
- `sftp.port` (integer, required): minimum 1, maximum 65535
- `sftp.user` (string, required): pattern `^[a-z_][a-z0-9_-]{0,31}$`
- `type` (string, required): one of `s3`, `sftp`

### `backup.destination.delete`

Kind: job. Audited: yes.

Params:

- `id` (string, required): pattern `^[a-z][a-z0-9-]{0,22}[a-z0-9]$`

### `backup.destination.keys`

Kind: read. Audited: yes.

Params:

- `id` (string, required): pattern `^[a-z][a-z0-9-]{0,22}[a-z0-9]$`

### `backup.destination.test`

Kind: job. Audited: yes.

Params:

- `id` (string, required): pattern `^[a-z][a-z0-9-]{0,22}[a-z0-9]$`

### `backup.list`

Kind: read. Audited: no.

Params:

- `plan` (string, required): pattern `^[a-z][a-z0-9-]{0,22}[a-z0-9]$`

### `backup.plan`

Kind: job. Audited: yes.

Params:

- `databases` (array of string): each item pattern `^[a-z][a-z0-9_]{0,63}$`, each item not `mysql`, `sys`, `information_schema`, `performance_schema`, `zimam`
- `destination` (string, required): pattern `^[a-z][a-z0-9-]{0,22}[a-z0-9]$`
- `id` (string, required): pattern `^[a-z][a-z0-9-]{0,22}[a-z0-9]$`
- `panel` (boolean)
- `retention` (object, required)
- `retention.keep_daily` (integer): minimum 0, maximum 365
- `retention.keep_last` (integer, required): minimum 1, maximum 365
- `retention.keep_monthly` (integer): minimum 0, maximum 365
- `retention.keep_weekly` (integer): minimum 0, maximum 365
- `schedule` (string, required): pattern `^(hourly|daily ([01][0-9]|2[0-3]):[0-5][0-9]|weekly (mon|tue|wed|thu|fri|sat|sun) ([01][0-9]|2[0-3]):[0-5][0-9])$`
- `sites` (array of string): each item pattern `^[a-z][a-z0-9-]{0,22}[a-z0-9]$`, each item not `zimam`, `panel`, `default`, `acme`

### `backup.plan.delete`

Kind: job. Audited: yes.

Params:

- `plan` (string, required): pattern `^[a-z][a-z0-9-]{0,22}[a-z0-9]$`

### `backup.plans`

Kind: read. Audited: no.

Params: none.

### `backup.restore`

Kind: job. Audited: yes.

Params:

- `backup` (string, required): pattern `^[0-9]{8}T[0-9]{6}Z$`
- `database` (string): pattern `^[a-z][a-z0-9_]{0,63}$`, not `mysql`, `sys`, `information_schema`, `performance_schema`, `zimam`
- `overwrite` (boolean)
- `part` (string, required): pattern `^(panel|db-[a-z][a-z0-9_]{0,63}|files-[a-z][a-z0-9-]{0,22}[a-z0-9])$`, not `db-mysql`, `db-sys`, `db-information_schema`, `db-performance_schema`, `db-zimam`, `files-zimam`, `files-panel`, `files-default`, `files-acme`
- `plan` (string, required): pattern `^[a-z][a-z0-9-]{0,22}[a-z0-9]$`
- `site` (string, required): pattern `^[a-z][a-z0-9-]{0,22}[a-z0-9]$`, not `zimam`, `panel`, `default`, `acme`

### `backup.run`

Kind: job. Audited: yes.

Params:

- `plan` (string, required): pattern `^[a-z][a-z0-9-]{0,22}[a-z0-9]$`

### `backup.runs`

Kind: read. Audited: no.

Params:

- `plan` (string): pattern `^[a-z][a-z0-9-]{0,22}[a-z0-9]$`
- `since` (string): pattern `^[0-9]{8}T[0-9]{6}Z$`

### `cache.user`

Kind: job. Audited: yes.

Params:

- `password` (string, required, secret): pattern `^[A-Za-z0-9_-]{24,64}$`
- `site` (string, required): pattern `^[a-z][a-z0-9-]{0,22}[a-z0-9]$`, not `zimam`, `panel`, `default`, `acme`

### `cert.issue`

Kind: job. Audited: yes.

Params:

- `name` (string, required): pattern `^[a-z][a-z0-9-]{0,22}[a-z0-9]$`, not `zimam`, `panel`, `default`, `acme`

### `change.confirm`

Kind: direct. Audited: yes.

Params:

- `change` (string, required): pattern `^[0-9A-HJKMNP-TV-Z]{26}$`

### `change.revert`

Kind: direct. Audited: yes.

Params:

- `change` (string, required): pattern `^[0-9A-HJKMNP-TV-Z]{26}$`

### `cloudflare.mode`

Kind: job. Audited: yes.

Params:

- `enabled` (boolean, required)
- `restrict_origin` (boolean, required)

### `db.create`

Kind: job. Audited: yes.

Params:

- `database` (string, required): pattern `^[a-z][a-z0-9_]{0,63}$`, not `mysql`, `sys`, `information_schema`, `performance_schema`, `zimam`
- `site` (string, required): pattern `^[a-z][a-z0-9-]{0,22}[a-z0-9]$`, not `zimam`, `panel`, `default`, `acme`

### `db.drop`

Kind: job. Audited: yes.

Params:

- `database` (string, required): pattern `^[a-z][a-z0-9_]{0,63}$`, not `mysql`, `sys`, `information_schema`, `performance_schema`, `zimam`
- `site` (string, required): pattern `^[a-z][a-z0-9-]{0,22}[a-z0-9]$`, not `zimam`, `panel`, `default`, `acme`

### `db.list`

Kind: read. Audited: no.

Params:

- `site` (string): pattern `^[a-z][a-z0-9-]{0,22}[a-z0-9]$`, not `zimam`, `panel`, `default`, `acme`

### `db.user`

Kind: job. Audited: yes.

Params:

- `password` (string, required, secret): pattern `^[A-Za-z0-9_-]{24,64}$`
- `site` (string, required): pattern `^[a-z][a-z0-9-]{0,22}[a-z0-9]$`, not `zimam`, `panel`, `default`, `acme`

### `fail2ban.config`

Kind: job. Audited: yes.

Params:

- `ignore` (array of string, required): max items 100, each item pattern `^[0-9A-Fa-f.:]+(/[0-9]{1,3})?$`
- `jails` (array of object, required)
- `jails[].ban_time` (integer, required): minimum 60, maximum 2592000
- `jails[].enabled` (boolean, required)
- `jails[].find_time` (integer, required): minimum 60, maximum 86400
- `jails[].max_retry` (integer, required): minimum 1, maximum 50
- `jails[].name` (string, required): one of `sshd`, `zimam-panel`, `zimam-site-auth`

### `fail2ban.status`

Kind: read. Audited: no.

Params: none.

### `fail2ban.unban`

Kind: job. Audited: yes.

Params:

- `address` (string, required): pattern `^[0-9a-f.:]+$`
- `jail` (string, required): one of `sshd`, `zimam-panel`, `zimam-site-auth`

### `firewall.rules`

Kind: job. Audited: yes.

Params:

- `rules` (array of object, required)
- `rules[].action` (string, required): one of `allow`, `deny`, `limit`
- `rules[].from` (array of string, required): max items 100, each item pattern `^[0-9A-Fa-f.:]+(/[0-9]{1,3})?$`
- `rules[].id` (string, required): pattern `^[a-z][a-z0-9-]{0,22}[a-z0-9]$`
- `rules[].port_from` (integer, required): minimum 1, maximum 65535
- `rules[].port_to` (integer, required): minimum 1, maximum 65535
- `rules[].proto` (string, required): one of `tcp`, `udp`

### `firewall.status`

Kind: read. Audited: no.

Params: none.

### `job.cancel`

Kind: direct. Audited: yes.

Params:

- `job` (string, required): pattern `^[0-9A-HJKMNP-TV-Z]{26}$`

### `job.follow`

Kind: read. Audited: no.

Params:

- `from_offset` (integer, required): minimum 0
- `job` (string, required): pattern `^[0-9A-HJKMNP-TV-Z]{26}$`

### `job.status`

Kind: read. Audited: no.

Params:

- `job` (string, required): pattern `^[0-9A-HJKMNP-TV-Z]{26}$`

### `logs.list`

Kind: read. Audited: no.

Params:

- `name` (string): pattern `^[a-z][a-z0-9-]{0,22}[a-z0-9]$`, not `zimam`, `panel`, `default`, `acme`
- `source` (string, required): one of `site.nginx-access`, `site.nginx-error`, `site.php-error`, `site.laravel`, `site.workers`, `site.cron`, `journal.system`, `journal.kernel`, `journal.ssh`, `journal.nginx`, `journal.zimam-agent`, `journal.zimam-panel`, `file.nginx-error`, `file.certbot`, `file.apt-history`, `file.unattended-upgrades`, `file.zimam-audit`, `journal.php-8.2`, `journal.php-8.3`, `journal.php-8.4`, `journal.php-8.5`

### `logs.policy`

Kind: job. Audited: yes.

Params:

- `audit_retention_days` (integer, required): minimum 1, maximum 3650
- `retention_days` (integer, required): minimum 1, maximum 365
- `site_cap_bytes` (integer, required): minimum 1073741824, maximum 107374182400

### `logs.read`

Kind: read. Audited: no.

Params:

- `archive` (string): pattern `^[a-z0-9-]+\.log-[0-9]{8}-[0-9]+\.gz$`
- `cursor` (string): pattern `^[A-Za-z0-9=;_-]{1,512}$`
- `direction` (string, required): one of `back`, `forward`
- `limit` (integer): minimum 0, maximum 1000
- `name` (string): pattern `^[a-z][a-z0-9-]{0,22}[a-z0-9]$`, not `zimam`, `panel`, `default`, `acme`
- `offset` (integer or null): minimum 0
- `priority` (integer or null): minimum 0, maximum 7
- `search` (string): pattern `^[^\x00-\x1f\x7f-\x9f]*$`, max length 200
- `source` (string, required): one of `site.nginx-access`, `site.nginx-error`, `site.php-error`, `site.laravel`, `site.workers`, `site.cron`, `journal.system`, `journal.kernel`, `journal.ssh`, `journal.nginx`, `journal.zimam-agent`, `journal.zimam-panel`, `file.nginx-error`, `file.certbot`, `file.apt-history`, `file.unattended-upgrades`, `file.zimam-audit`, `journal.php-8.2`, `journal.php-8.3`, `journal.php-8.4`, `journal.php-8.5`

### `mysql.install`

Kind: job. Audited: yes.

Params: none.

### `node.install`

Kind: job. Audited: yes.

Params:

- `major` (string): one of `24`, `26`

### `node.uninstall`

Kind: job. Audited: yes.

Params: none.

### `panel.restore`

Kind: job. Audited: yes.

Params:

- `backup` (string): pattern `^[0-9]{8}T[0-9]{6}Z$`
- `plan` (string): pattern `^[a-z][a-z0-9-]{0,22}[a-z0-9]$`
- `undo` (boolean)

### `php.default`

Kind: job. Audited: yes.

Params:

- `version` (string, required): one of `8.2`, `8.3`, `8.4`, `8.5`

### `php.install`

Kind: job. Audited: yes.

Params:

- `version` (string, required): one of `8.2`, `8.3`, `8.4`, `8.5`

### `php.uninstall`

Kind: job. Audited: yes.

Params:

- `version` (string, required): one of `8.2`, `8.3`, `8.4`, `8.5`

### `security.check`

Kind: job. Audited: yes.

Params:

- `name` (string): pattern `^[a-z][a-z0-9-]{0,22}[a-z0-9]$`, not `zimam`, `panel`, `default`, `acme`
- `scope` (string, required): one of `server`, `site`

### `site.cron`

Kind: job. Audited: yes.

Params:

- `jobs` (array of object, required): max items 50
- `jobs[].command` (string, required): pattern `^[^\x00\r\n]+$`, max length 4096
- `jobs[].enabled` (boolean, required)
- `jobs[].id` (string, required): pattern `^[a-z][a-z0-9-]{0,15}$`, not `scheduler`
- `jobs[].schedule` (string, required): pattern `^(@(hourly|daily|weekly|monthly|yearly)|[0-9A-Za-z*/,-]+( [0-9A-Za-z*/,-]+){4})$`, max length 200
- `name` (string, required): pattern `^[a-z][a-z0-9-]{0,22}[a-z0-9]$`, not `zimam`, `panel`, `default`, `acme`
- `scheduler` (boolean, required)

### `site.deploy`

Kind: job. Audited: yes.

Params:

- `access` (object or null)
- `access.repository` (string, required): pattern `^[A-Za-z0-9][A-Za-z0-9-]{0,38}/[A-Za-z0-9._-]{1,100}$`, not matching `\.[gG][iI][tT]$|/\.\.?$`
- `access.repository_id` (integer, required): minimum 1
- `access.token` (string, required, secret): pattern `^[!-~]+$`, max length 4096
- `commit` (string or null): pattern `^[0-9a-f]{40}$`
- `composer` (boolean, required)
- `keep_releases` (integer or null): minimum 1, maximum 20
- `name` (string, required): pattern `^[a-z][a-z0-9-]{0,22}[a-z0-9]$`, not `zimam`, `panel`, `default`, `acme`
- `script` (string): pattern `^[^\x00]*$`, max length 65536
- `trigger` (string, required): one of `manual`, `webhook`, `url`

### `site.destroy`

Kind: job. Audited: yes.

Params:

- `drop_databases` (boolean)
- `name` (string, required): pattern `^[a-z][a-z0-9-]{0,22}[a-z0-9]$`, not `zimam`, `panel`, `default`, `acme`

### `site.domains`

Kind: job. Audited: yes.

Params:

- `aliases` (array of string, required): max items 20, each item pattern `^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+([a-z]{1,63}|xn--[a-z0-9-]{0,58}[a-z0-9])$`, each item max length 253
- `name` (string, required): pattern `^[a-z][a-z0-9-]{0,22}[a-z0-9]$`, not `zimam`, `panel`, `default`, `acme`
- `redirect` (boolean, required)

### `site.env.read`

Kind: read. Audited: yes.

Params:

- `name` (string, required): pattern `^[a-z][a-z0-9-]{0,22}[a-z0-9]$`, not `zimam`, `panel`, `default`, `acme`

### `site.env.write`

Kind: job. Audited: yes.

Params:

- `content` (string, required, secret): pattern `^[^\x00]*$`, max length 65536
- `name` (string, required): pattern `^[a-z][a-z0-9-]{0,22}[a-z0-9]$`, not `zimam`, `panel`, `default`, `acme`

### `site.list`

Kind: read. Audited: no.

Params: none.

### `site.php`

Kind: job. Audited: yes.

Params:

- `name` (string, required): pattern `^[a-z][a-z0-9-]{0,22}[a-z0-9]$`, not `zimam`, `panel`, `default`, `acme`
- `php_version` (string, required): one of `8.2`, `8.3`, `8.4`, `8.5`

### `site.provision`

Kind: job. Audited: yes.

Params:

- `aliases` (array of string): max items 20, each item pattern `^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+([a-z]{1,63}|xn--[a-z0-9-]{0,58}[a-z0-9])$`, each item max length 253
- `domain` (string, required): pattern `^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+([a-z]{1,63}|xn--[a-z0-9-]{0,58}[a-z0-9])$`, max length 253
- `name` (string, required): pattern `^[a-z][a-z0-9-]{0,22}[a-z0-9]$`, not `zimam`, `panel`, `default`, `acme`
- `php_version` (string): one of `8.2`, `8.3`, `8.4`, `8.5`
- `redirect_aliases` (boolean)
- `type` (string, required): one of `static`, `php`, `laravel`

### `site.releases`

Kind: read. Audited: no.

Params:

- `name` (string, required): pattern `^[a-z][a-z0-9-]{0,22}[a-z0-9]$`, not `zimam`, `panel`, `default`, `acme`

### `site.repo`

Kind: job. Audited: yes.

Params:

- `branch` (string, required): pattern `^[A-Za-z0-9._/-]{1,200}$`, not matching `^[-/]|\.\.|//|(^|/)\.|[/.]$|\.lock(/|$)`
- `github` (object or null)
- `github.account_id` (integer, required): minimum 1
- `github.repository_id` (integer, required): minimum 1
- `name` (string, required): pattern `^[a-z][a-z0-9-]{0,22}[a-z0-9]$`, not `zimam`, `panel`, `default`, `acme`
- `repository` (string, required): pattern `^[A-Za-z0-9][A-Za-z0-9-]{0,38}/[A-Za-z0-9._-]{1,100}$`, not matching `\.[gG][iI][tT]$|/\.\.?$`
- `rotate_key` (boolean)

### `site.rollback`

Kind: job. Audited: yes.

Params:

- `name` (string, required): pattern `^[a-z][a-z0-9-]{0,22}[a-z0-9]$`, not `zimam`, `panel`, `default`, `acme`
- `release` (string, required): pattern `^[0-9]{14}-[0-9a-f]{7}$`

### `site.security`

Kind: job. Audited: yes.

Params:

- `block_risky_functions` (boolean, required)
- `force_https` (boolean, required)
- `headers_preset` (boolean, required)
- `hsts` (object, required)
- `hsts.include_subdomains` (boolean, required)
- `hsts.max_age` (integer or null, required): one of `86400`, `2592000`, `31536000`
- `ip_allow` (array of string, required): max items 100, each item pattern `^[0-9A-Fa-f.:]+(/[0-9]{1,3})?$`
- `ip_deny` (array of string, required): max items 100, each item pattern `^[0-9A-Fa-f.:]+(/[0-9]{1,3})?$`
- `name` (string, required): pattern `^[a-z][a-z0-9-]{0,22}[a-z0-9]$`, not `zimam`, `panel`, `default`, `acme`
- `password_protection` (object, required)
- `password_protection.enabled` (boolean, required)
- `password_protection.users` (array of object, required): max items 20
- `password_protection.users[].password_hash` (string, required, secret): pattern `^\$2y\$1[0-4]\$[./A-Za-z0-9]{53}$`
- `password_protection.users[].username` (string, required): pattern `^[A-Za-z0-9._-]{1,32}$`
- `restrict_to_site_folder` (boolean, required)

### `site.workers`

Kind: job. Audited: yes.

Params:

- `name` (string, required): pattern `^[a-z][a-z0-9-]{0,22}[a-z0-9]$`, not `zimam`, `panel`, `default`, `acme`
- `workers` (array of object, required): max items 10
- `workers[].backoff` (integer or null): minimum 0, maximum 3600
- `workers[].command` (string): pattern `^[^\x00\r\n]+$`, max length 4096
- `workers[].connection` (string): pattern `^[a-z0-9_-]{1,32}$`
- `workers[].id` (string, required): pattern `^[a-z][a-z0-9-]{0,15}$`
- `workers[].kind` (string, required): one of `laravel-queue`, `custom`
- `workers[].max_time` (integer or null): `0`, or integer minimum 60, maximum 86400
- `workers[].memory_mb` (integer): minimum 64, maximum 4096
- `workers[].processes` (integer, required): minimum 1, maximum 10
- `workers[].queues` (array of string): max items 10, each item pattern `^[A-Za-z0-9_.:-]{1,64}$`
- `workers[].sleep` (integer or null): minimum 0, maximum 60
- `workers[].timeout` (integer or null): minimum 0, maximum 86400
- `workers[].tries` (integer or null): minimum 1, maximum 100

### `site.workers.restart`

Kind: job. Audited: yes.

Params:

- `name` (string, required): pattern `^[a-z][a-z0-9-]{0,22}[a-z0-9]$`, not `zimam`, `panel`, `default`, `acme`
- `worker` (string): pattern `^[a-z][a-z0-9-]{0,15}$`

### `site.workers.status`

Kind: read. Audited: no.

Params:

- `name` (string, required): pattern `^[a-z][a-z0-9-]{0,22}[a-z0-9]$`, not `zimam`, `panel`, `default`, `acme`

### `ssh.settings`

Kind: job. Audited: yes.

Params:

- `login_grace_seconds` (integer, required): minimum 10, maximum 600
- `max_auth_tries` (integer, required): minimum 1, maximum 10
- `password_auth` (boolean, required)
- `ports` (array of integer, required): each item minimum 1, each item maximum 65535
- `root_login` (string, required): one of `no`, `prohibit-password`

### `ssh.status`

Kind: read. Audited: no.

Params: none.

### `system.metrics`

Kind: read. Audited: no.

Params: none.

### `system.reboot`

Kind: job. Audited: yes.

Params:

- `at` (string, required): pattern `^(now|([01][0-9]|2[0-3]):[0-5][0-9])$`

### `system.reboot.cancel`

Kind: job. Audited: yes.

Params: none.

### `system.status`

Kind: read. Audited: no.

Params: none.

### `updates.auto`

Kind: job. Audited: yes.

Params:

- `auto_reboot` (boolean, required)
- `enabled` (boolean, required)
- `reboot_time` (string): pattern `^([01][0-9]|2[0-3]):[0-5][0-9]$`

### `updates.install`

Kind: job. Audited: yes.

Params:

- `scope` (string, required): one of `security`, `all`

### `valkey.install`

Kind: job. Audited: yes.

Params: none.

### `zimam.auto_patch`

Kind: job. Audited: yes.

Params:

- `enabled` (boolean, required)
- `window_hours` (integer, required): minimum 1, maximum 12
- `window_start` (string, required): pattern `^([01][0-9]|2[0-3]):[0-5][0-9]$`

### `zimam.channel`

Kind: job. Audited: yes.

Params:

- `channel` (string, required): one of `stable`, `pre-release`

### `zimam.refresh_updates`

Kind: job. Audited: yes.

Params: none.

### `zimam.rollback`

Kind: job. Audited: yes.

Params: none.

### `zimam.updates`

Kind: read. Audited: no.

Params: none.

### `zimam.upgrade`

Kind: job. Audited: yes.

Params:

- `version` (string, required): pattern `^(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)(?:-((?:0|[1-9]\d*|\d*[a-zA-Z-][0-9a-zA-Z-]*)(?:\.(?:0|[1-9]\d*|\d*[a-zA-Z-][0-9a-zA-Z-]*))*))?(?:\+([0-9a-zA-Z-]+(?:\.[0-9a-zA-Z-]+)*))?$`, max length 64

Last checked against v1.1.3.
