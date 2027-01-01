# Limits

Every limit below is checked by the agent or the panel, and each row names the constant or the file that sets it. Values come from the code at v1.1.2. For the exact rules on each command's parameters, see [Agent commands](commands.md).

## Requests

The panel talks to the agent over a Unix socket.

| Limit | Value | Where it is set |
| --- | --- | --- |
| Size of one request line | 1 MiB | `maxLine`, `agent/internal/server/conn.go` |
| Time to read a request | 10 seconds | `RequestTimeout`, `agent/cmd/zimam-agent/serve.go` |
| Time for a command that answers directly | 30 seconds | `DirectTimeout`, `agent/cmd/zimam-agent/serve.go` |
| Time to write a reply | 10 seconds | `writeTimeout`, `agent/internal/server/conn.go` |
| Connections served at once | 64 | `maxConns`, `agent/internal/server/conn.go` |
| Job log streams at once | 16 | `maxStreams`, `agent/internal/server/conn.go` |
| Time `site.list` spends reading a site's scripts | 5 seconds a site, 15 seconds for the whole list | `siteReadBudget`, `listReadBudget`, `agent/internal/commands/site_list.go` |
| Worker and cron commands in one `site.list` answer | 512 KiB as JSON for all sites; a command that doesn't fit is listed empty | `commandRoom`, `agent/internal/commands/site_list.go` |
| Programs of one site that wait for a file system that doesn't answer | 4, then no more are started for that site | `maxStuck`, `agent/internal/helper/client.go` |

A caller over the connection or stream limit gets a `busy` error at once. A request with an unknown field, a repeated key or an invalid value is refused.

## Jobs

Each job runs in its own systemd unit with a memory limit and a run-time limit. A job that goes over the memory limit is killed, because swap is off for the unit (`MemorySwapMax=0`). A backup run is the exception: if a program that reads a part runs out of memory, only that part fails and the run goes on. A job that goes over the run-time limit is stopped and recorded as a timeout. `zimam.upgrade` and `zimam.rollback` end their steps 2 minutes before their limit. `site.php`, and a `site.domains` that adds a name, end theirs 1 minute before. That leaves time to undo the change. The table is `limits` in `agent/internal/jobs/limits.go`.

| Command | Memory (`MemoryMax`) | Run time (`RuntimeMaxSec`, seconds) |
| --- | --- | --- |
| `php.install` | 1G | 900 |
| `php.uninstall` | 1G | 900 |
| `site.provision` | 512M | 300 |
| `site.php` | 512M | 300 |
| `site.security` | 512M | 300 |
| `site.destroy` | 512M | 300 |
| `cert.issue` | 512M | 300 |
| `security.check` | 512M | 600 |
| `php.default` | 256M | 120 |
| `logs.policy` | 256M | 120 |
| `site.repo` | 512M | 600 |
| `site.deploy` | 2G | 1800 |
| `site.rollback` | 512M | 300 |
| `site.env.write` | 256M | 120 |
| `mysql.install` | 1G | 900 |
| `db.create` | 256M | 120 |
| `db.drop` | 256M | 300 |
| `db.user` | 256M | 120 |
| `valkey.install` | 512M | 900 |
| `cache.user` | 256M | 120 |
| `site.workers` | 256M | 300 |
| `site.workers.restart` | 128M | 300 |
| `site.cron` | 128M | 120 |
| `node.install` | 1G | 900 |
| `node.uninstall` | 512M | 600 |
| `backup.destination` | 256M | 300 |
| `backup.destination.delete` | 128M | 120 |
| `backup.destination.test` | 256M | 300 |
| `backup.plan` | 128M | 120 |
| `backup.plan.delete` | 128M | 120 |
| `backup.run` | 1G | 21600 |
| `backup.restore` | 1G | 21600 |
| `firewall.rules` | 256M | 120 |
| `ssh.settings` | 256M | 120 |
| `fail2ban.config` | 512M | 600 |
| `fail2ban.unban` | 128M | 60 |
| `cloudflare.mode` | 256M | 300 |
| `updates.auto` | 512M | 600 |
| `updates.install` | 2G | 3600 |
| `system.reboot` | 64M | 60 |
| `system.reboot.cancel` | 64M | 60 |
| `zimam.upgrade` | 1G | 1800, and up to 150 seconds to end when stopped (`TimeoutStopSec`) |
| `zimam.rollback` | 1G | 900, and up to 150 seconds to end when stopped (`TimeoutStopSec`) |
| `zimam.refresh_updates` | 128M | 120 |
| `zimam.auto_patch` | 64M | 60 |
| `zimam.channel` | 128M | 120 |
| `site.domains` | 512M | 300 |
| `panel.restore` | 512M | 1800, and up to 240 seconds to end when stopped (`TimeoutStopSec`) |

## Sites and deploys

| Limit | Value | Where it is set |
| --- | --- | --- |
| Site name | 2 to 24 characters: lowercase letters, digits and hyphens; starts with a letter; does not end with a hyphen | `siteNameRe`, `agent/contract/validate.go` |
| Reserved site names | `zimam`, `panel`, `default`, `acme` | `reservedSiteNames`, `agent/contract/validate.go` |
| Extra domains per site | 20 | `MaxSiteAliases`, `agent/contract/site.go` |
| Domain | At most 253 characters, at least two labels | `Domain.Validate`, `agent/contract/validate.go` |
| PHP versions | 8.2, 8.3, 8.4, 8.5 | `PHPAllowlist`, `agent/contract/php.go` |
| Deploy script and `.env` file | 64 KiB each, UTF-8, no NUL | `MaxTextFileBytes`, `agent/contract/deploy.go` |
| Releases kept per site | 1 to 20, 5 until a deploy says otherwise | `minKeepReleases`, `maxKeepReleases`, `DefaultKeepReleases`, `agent/contract/deploy.go` |
| One release's export | 1 GiB unpacked, 200,000 files, and a 1 GiB archive from Git | `extractLimits`, `maxArchiveBytes`, `agent/internal/deploy/pipeline.go` |
| Access token of one deploy | 4,096 printable ASCII characters | `maxAccessTokenBytes`, `agent/contract/deploy.go` |
| Time to revoke that token at GitHub | 10 seconds, also after the job's own time is over | `revokeTimeout`, `agent/internal/deploy/https.go` |
| Repositories listed for one GitHub account | 2,000; the list on the tab shows 50 at a time | `Repositories::MAX_REPOSITORIES`, `panel/app/Github/Repositories.php`; `GithubRepositoryPicker::SHOWN`, `panel/app/Livewire/GithubRepositoryPicker.php` |
| Branches listed for one repository | 1,000 | `Repositories::MAX_BRANCHES` |
| Time the panel keeps a list of repositories | 5 minutes | `Repositories::CACHE_SECONDS` |
| Time to load one whole list | 25 seconds | `Repositories::LOAD_SECONDS` |
| One call of the panel to GitHub | 5 seconds to connect, 10 seconds in all | `panel/app/Github/GithubApi.php` |
| Connecting a GitHub account | 1 hour from **Continue to GitHub** until GitHub sends you back with the app. Installing the app can wait | `ManifestFlow::VALID_SECONDS`, `panel/app/Github/ManifestFlow.php` |
| Time a deploy waits for GitHub or a busy server | 35 minutes | `SubmitAgentJob::DEPLOY_GIVE_UP_MINUTES`, `panel/app/Jobs/SubmitAgentJob.php` |
| Body of one hook request, the GitHub App's included | 1 MiB | `LimitHookBody::MAX_BYTES`, `panel/app/Http/Middleware/LimitHookBody.php` |
| Time to remove a failed release | 5 minutes | `cleanupTimeout`, `agent/internal/deploy/pipeline.go` |
| Deploys a hook may start for one site | 6 a minute, all hooks together; deploys by an AI tool count towards it | `HookGate::PER_SITE_PER_MINUTE`, `panel/app/Http/Controllers/Hooks/HookGate.php` |
| Authenticated hook requests for one site | 60 a minute | `HookGate::AUTHENTICATED_PER_MINUTE` |
| Authenticated requests from one connected GitHub account | 600 a minute. Only a push to a site's repository and branch, with auto-deploy on, also counts towards that site's limits | `HookGate::CONNECTION_PER_MINUTE` |
| New tries to read the state of a GitHub connection after GitHub reported a change to it, while GitHub doesn't answer | 3: after 30 seconds, 2 minutes and 10 minutes, or later when GitHub asks for more time | `CheckGithubConnection::BACKOFF`, `panel/app/Jobs/CheckGithubConnection.php` |
| Time after which such a check starts on no further repository | 50 seconds. The rest are checked at their site's next deploy | `CheckGithubConnection::LAST_START_SECONDS` |
| Failed hook requests from one address for one site name or GitHub App | 30 a minute | `HookGate::FAILURES_PER_MINUTE` |
| Failed hook requests from one address | 120 a minute | `HookGate::ADDRESS_FAILURES_PER_MINUTE` |

A hook over a limit gets HTTP 429. The two limits for failed requests hold back only requests with a wrong signature or token.

## Workers and cron jobs

| Limit | Value | Where it is set |
| --- | --- | --- |
| Workers per site | 10 | `maxWorkers`, `agent/contract/workers.go` |
| Processes per worker | 1 to 10 | `maxWorkerProcesses`, `agent/contract/workers.go` |
| Queues per worker | 10 | `maxWorkerQueues`, `agent/contract/workers.go` |
| Memory per worker process | 64 to 4096 MB, 512 by default | `minWorkerMemoryMB`, `maxWorkerMemoryMB`, `DefaultWorkerMemoryMB`, `agent/contract/workers.go` |
| A custom worker's command | 4096 bytes, one line | `maxOwnerCommandBytes`, `agent/contract/workers.go` |
| Queue worker `tries` | 1 to 100 | `agent/contract/workers.go` |
| Queue worker `timeout` | 0 to 86400 seconds | `agent/contract/workers.go` |
| Queue worker `sleep` | 0 to 60 seconds | `agent/contract/workers.go` |
| Queue worker `max_time` | 0, or 60 to 86400 seconds | `minMaxTime`, `agent/contract/workers.go` |
| Queue worker `backoff` | 0 to 3600 seconds | `agent/contract/workers.go` |
| Cron jobs per site | 50 | `maxCronJobs`, `agent/contract/cron.go` |
| Length of a cron schedule | 200 characters | `maxCronScheduleLength`, `agent/contract/cronschedule.go` |

## Logs

| Limit | Value | Where it is set |
| --- | --- | --- |
| Lines or entries per read | 1 to 1000, 200 by default | `MaxLogLimit`, `DefaultLogLimit`, `agent/contract/logs.go` |
| Size of one read or search reply | 960 KiB of lines or entries, encoded | `maxReplyBytes`, `agent/internal/logs/files.go` |
| A journal message over 4 KiB, or an entry over 256 KiB | Shown as `[entry too long to show]` | `maxEntryBytes`, `agent/internal/logs/journal.go` |
| Matches one search returns | 2000 | `MaxSearchMatches`, `agent/internal/logs/files.go` |
| Time for one search | 10 seconds | `searchTimeout`, `agent/internal/logs/files.go` |
| A line longer than 16 KiB | Cut and marked | `maxLineBytes`, `agent/internal/logs/files.go` |
| Data read from one compressed archive | 2 GiB after decompression | `maxGzipBytes`, `agent/internal/logs/files.go` |
| Log retention | 1 to 365 days, 14 by default | `RetentionDays`, `DefaultLogRetentionDays`, `agent/contract/validate.go`, `agent/internal/config/config.go` |
| Audit log retention | 1 to 3650 days, 365 by default | `AuditRetentionDays`, `DefaultAuditRetentionDays` |
| Size of one site's logs | 1 to 100 GiB, 5 GiB by default | `minSiteCapBytes`, `maxSiteCapBytes`, `DefaultSiteLogCapBytes` |
| Time maintenance may take to list and delete old logs in one site's home | 15 seconds | `siteCapBudget`, `agent/internal/maintenance/cap.go` |
| Time for logrotate over one rules file | 3 minutes | `perFileBudget`, `agent/internal/maintenance/rotate.go` |
| Size of one logrotate state file; a larger one starts again empty | 4 MiB | `maxRotationState`, `agent/internal/maintenance/rotate.go` |

## Backups

| Limit | Value | Where it is set |
| --- | --- | --- |
| Backups kept (`keep_last`) | 1 to 365 | `maxRetention`, `agent/contract/backup.go` |
| Daily, weekly and monthly backups kept | 0 to 365 each | `maxRetention`, `agent/contract/backup.go` |
| Sites in one plan | 50 | `maxPlanSites`, `agent/contract/backup.go` |
| Databases in one plan | 100 | `maxPlanDatabases`, `agent/contract/backup.go` |
| Path inside a destination | 128 characters | `maxBackupPathLength`, `agent/contract/backup.go` |
| Skipped links a restore lists | 100, each name cut to 1 KiB; the job's log has them all in full | `MaxSkippedLinks`, `agent/contract/backup.go`, `maxLinkName`, `agent/internal/backup/restore.go` |
| Runs or backups the agent sends the panel in one answer | 768 KiB as JSON. The panel asks for the runs that are left; a plan's oldest backups are left out of its list | `replyRoom`, `agent/internal/backup/records.go` |
| A backup or restore run | 21600 seconds (6 hours), 1 GiB of memory | `limits`, `agent/internal/jobs/limits.go` |
| One part of a backup run | At least half of an equal share of the run's time, and more when other parts need less. The run's last 3 minutes are kept for finishing the backup | `partLimit`, `endReserve`, `agent/internal/backup/run.go` |

## Server security

| Limit | Value | Where it is set |
| --- | --- | --- |
| Time to confirm a firewall change | 120 seconds | `Window`, `agent/internal/firewall/rules.go` |
| Time to confirm an SSH change | 300 seconds | `Window`, `agent/internal/sshd/settings.go` |
| SSH ports | 1 to 4, not 80 or 443 | `maxSSHPorts`, `agent/contract/ssh.go` |
| Entries in an IP list (panel allowlist, fail2ban ignore list) | 100 | `IpEntry::MAX_ENTRIES`, `panel/app/Support/IpEntry.php` |
| fail2ban retries | 1 to 50 | `Fail2banJail::MAX_RETRY`, `panel/app/Models/Fail2banJail.php` |
| fail2ban find time | 60 to 86400 seconds | `Fail2banJail::FIND_TIME` |
| fail2ban ban time | 60 to 2592000 seconds | `Fail2banJail::BAN_TIME` |
| Ports a site's programs can't listen on | 3306 and 6379 (MySQL's and Valkey's) | `agent/internal/templates/files/systemd/site-ports.conf.tmpl` |
| fail2ban bans listed | the newest 500 of each jail | `maxBans`, `agent/internal/fail2ban/fail2ban.go` |

## AI access

These apply to [AI access](../guide/ai-access.md).

| Limit | Value | Where it is set |
| --- | --- | --- |
| Requests of one tool | 60 a minute | `ThrottleAiConnection::PER_MINUTE`, `panel/app/Http/Middleware/Ai/ThrottleAiConnection.php` |
| Calls of one tool that change something | 10 a minute | `ZimamTool::WRITES_PER_MINUTE`, `panel/app/Mcp/Tools/ZimamTool.php` |
| Calls running at once, all tools together | 2; a slot whose process died is freed after 120 seconds | `ThrottleAiConnection::SLOTS`, `ThrottleAiConnection::SLOT_SECONDS` |
| Deploys of one site by a tool | 6 a minute, counted together with the deploy hooks | `HookGate::PER_SITE_PER_MINUTE`, `panel/app/Http/Controllers/Hooks/HookGate.php` |
| Requests with a bad token or code from one address | 60 a minute | `BadTokens::PER_MINUTE`, `panel/app/Mcp/OAuth/BadTokens.php` |
| New app registrations from one address | 10 an hour | `ai-register` limiter, `panel/app/Providers/AppServiceProvider.php` |
| A registration that isn't approved | Its id stops working after 24 hours | `Passport::statelessClientsExpireIn`, `panel/app/Providers/AppServiceProvider.php` |
| Return addresses of one app | 1 to 5, each at most 255 characters | `RegisterController::MAX_ADDRESSES`, `ReturnAddress::MAX_LENGTH` |
| A tool's name | 64 characters | `RegisterController::MAX_NAME_LENGTH`, `panel/app/Http/Controllers/Ai/RegisterController.php` |
| Access token | 1 hour | `Passport::tokensExpireIn`, `AppServiceProvider` |
| Refresh token | 90 days from its last use | `Passport::refreshTokensExpireIn`, `AppServiceProvider` |
| Request body | 256 KiB | `LimitAiBody::MAX_BYTES`, `panel/app/Http/Middleware/Ai/LimitAiBody.php` |
| Connected tools | 20 | `AiAccess::MAX_TOOLS`, `panel/app/Mcp/AiAccess.php` |
| Open approval requests of one tool | 10, each open for 1 hour | `Approvals::MAX_WAITING`, `Approvals::HOURS`, `panel/app/Mcp/Approvals.php` |
| Backups a tool starts | One an hour for each plan; any run of the plan that left a backup counts, also a scheduled one or yours | `RunBackup::ranWithinTheHour`, `panel/app/Mcp/Tools/RunBackup.php` |
| Backup plans after which a tool adds none | 20 | `CreateBackupPlan::MAX_PLANS`, `panel/app/Mcp/Tools/CreateBackupPlan.php` |
| `connect_database` and `connect_cache` | 15 seconds | `ConnectService::SECONDS`, `panel/app/Actions/ConnectService.php` |
| `list_github_repositories` | 100 repositories a page, at most 2,000 for each GitHub account. Lists come from the panel's copy, at most 5 minutes old. After 10 seconds it asks GitHub about no further account. Accounts are asked in random order and listed by name | `ListGithubRepositories::PER_PAGE`, `LOAD_SECONDS`, `panel/app/Mcp/Tools/ListGithubRepositories.php`; `Repositories::MAX_REPOSITORIES`, `panel/app/Github/Repositories.php` |
| One log answer | 200 lines or 64 KiB; a line 4 KiB | `LogText::MAX_LINES`, `MAX_BYTES`, `LINE_BYTES`, `panel/app/Mcp/LogText.php` |
| Lines a search goes through, in a log that can hold tokens | At most the newest 2,000; long lines mean fewer | `ReadLog::WINDOW_LINES`, `ReadLog::WINDOWS`, `panel/app/Mcp/Tools/ReadLog.php` |

Over the limit on requests, on calls at once, on bad tokens or on registrations, the answer is HTTP 429. A body over the limit gets 413. Over the limit on calls that change something, deploys, backups, backup plans or open requests, the tool answers with its own error.

## Sign-in

| Limit | Value | Where it is set |
| --- | --- | --- |
| Login and 2FA attempts | 5 a minute for each email and IP address | `rateLimit(5)`, `panel/app/Filament/Pages/Auth/Login.php` |
| Wrong password confirmations | 5 a minute | `ConfirmsPassword::MAX_ATTEMPTS`, `panel/app/Filament/Actions/ConfirmsPassword.php` |

Last checked against v1.1.2.
