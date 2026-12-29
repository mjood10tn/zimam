# Logs

## What it does

Zimam lets you read your server's logs in the panel, without SSH. You can follow a log live and search it. It also rotates and prunes logs for you, so they don't fill the disk.

There are three kinds of logs:

- **Site logs.** Each site's Nginx and PHP logs, plus its cron output, its queue workers and, for a Laravel site, its Laravel log.
- **Server logs.** The system journal, kernel, SSH, Nginx, PHP-FPM, Certbot, APT, unattended upgrades and Zimam's own agent and jobs.
- **Audit log.** One line for every change the agent makes, every call that carries a secret and every rejected call. Passwords are redacted.

The panel never sends a path to the agent. It names a source from a fixed list, and the agent finds the file.

## Panel steps

### Read a server log

1. Open **Logs**.
2. Pick a source in **Log**:
   - **System journal**, **Kernel**, **SSH**, **Nginx service**, **PHP x.y-FPM** (one per installed PHP version), **Zimam agent and jobs**, **Panel queue and scheduler**;
   - **Nginx global error log**, **Certbot**, **APT history**, **Unattended upgrades**, **Zimam audit log**;
   - **Panel (Laravel) log**.
3. The log opens at its newest line and shows the last 200 lines or entries. For more, scroll up to its first line and press **Load older**.
4. Turn on **Follow live** to watch new lines arrive. It checks every 3 seconds and keeps the last 2,000 lines on screen.
5. Type in **Search (plain text)** to find lines. The search ignores case and is not a regular expression.
6. For a journal source, **Priority** keeps entries of that level and the more severe ones, from **0 Emergency** to **7 Everything (debug)**.
7. For a file source, **File** switches between **Current** and an older archive.

Follow works on the current file with no search only.

### Read a site's logs

1. Open **Sites**, then the site, then its **Logs** tab.
2. Pick a source: **Nginx access log**, **Nginx error log**, **PHP error log**, **Cron log**, and for a PHP or Laravel site **Queue workers journal**. A Laravel site also has **Laravel log**.

The viewer works as described above. A cron log that doesn't exist yet reads as empty. It appears after a cron job runs.

### Set how long logs are kept

1. Open **Settings**, then the **Logs** section.
2. Set **Keep logs for** (days), **Keep the audit log for** (days) and **Logs per site, at most** (GiB).
3. Press **Save log settings**.

See [Settings](../reference/settings.md).

## What Zimam changes on the server

### Where the logs are

| Log | Where |
| --- | --- |
| Site Nginx logs | `/var/log/zimam/sites/<site>/access.log` and `error.log`, owned by root. |
| Wrong passwords on a protected site | `/var/log/zimam/sites/<site>/auth-failures.log`, owned by root: the time and the address of each, for fail2ban. The panel doesn't show it. |
| Site PHP errors | `logs/php-error.log` in the site's home. |
| Site cron output | `logs/cron.log` in the site's home. |
| Laravel log | `site/shared/storage/logs/laravel.log` in the site's home. |
| Nginx global errors | `/var/log/nginx/error.log` |
| Certbot | `/var/log/letsencrypt/letsencrypt.log` |
| APT history | `/var/log/apt/history.log` |
| Unattended upgrades | `/var/log/unattended-upgrades/unattended-upgrades.log` |
| Audit log | `/var/log/zimam/audit.log` |
| Job logs | `/var/log/zimam/jobs/<job id>.log` |
| Panel log | `/home/zimam/panel/shared/storage/logs/` |

Root never opens a file inside a site's home. A helper that runs as the site user reads those logs.

The journal sources read these units: `ssh.service` and `ssh.socket`; `nginx.service`; `php<version>-fpm.service`; `zimam-agent.service` and the `zimam-job-*` units; `zimam-panel-queue.service` and `zimam-panel-scheduler.service`. The workers' journal reads the site's worker units.

### Rotation and pruning

- Zimam writes the rules in `/etc/zimam/logrotate.conf` and `/etc/zimam/logrotate.d/`, one file per site, plus `zimam-own.conf` for the audit log and the panel's log. It tests the rules with `logrotate -d` before they stay. The test of a site's rules leaves out the log folders in the site's home, so nothing a site does there can block a new site or a change of these settings.
- Each rule rotates daily, or sooner when a file passes the rotation size (see Limits and defaults). Rotated files are compressed and named with a date. A rotated file is deleted after the retention period.
- Nginx is reloaded after a site's logs rotate, so it writes to the new files.
- The journal gets a drop-in, `/etc/systemd/journald.conf.d/50-zimam.conf`, with `SystemMaxFileSize=200M` and `MaxRetentionSec` set to your retention in days. Zimam restarts journald when you save.
- The maintenance run (every 15 minutes) starts logrotate for each rules file, and enforces the rest:
  - It deletes site log archives older than the retention. logrotate alone would never age out the archives of an idle site.
  - It enforces the per-site cap. It deletes the oldest archives first, while the site's logs (Nginx plus its own) pass the cap. Nginx's archives for the site go only when they alone pass the cap. Only archives are deleted, never a live log.
  - It deletes job logs, job records, backup run logs and the server's finished backup run records older than the retention. The record and log of a run that saved the panel's database stay as long as the backup and its plan, because a [panel restore](backups.md#restore-the-panel) needs the record.
- If the maintenance run can't work in a site's home, because the site's user closed its `logs/` folder or its helper takes longer than 15 seconds, it writes the reason to its journal and goes on. Nginx's logs for that site and the other sites are still handled, and the run doesn't fail.

## Limits and defaults

| Setting | Default | Allowed |
| --- | --- | --- |
| **Keep logs for** | 14 days | 1 to 365 days |
| **Keep the audit log for** | 365 days | 1 to 3650 days |
| **Logs per site, at most** | 5 GiB | 1 to 100 GiB |

- The retention for logs covers sites' logs, the journal, the panel's log, job logs, backup runs that saved nothing and the logs of backup runs that didn't save the panel's database. A backup run that saved something stays in the Runs table while its backup exists. See [Backups](backups.md#retention). The audit log has its own retention.
- Rotation size: 200 MB per file.
- A read returns 200 lines by default, and 1,000 at most.
- A line longer than 16 KiB is cut and marked.
- One read returns less than 1 MiB. Long lines can make a page hold fewer than you asked for; **Load older** goes on from there. A journal message over 4 KiB, or an entry too long to read, is shown as `[entry too long to show]`.
- A search text is at most 200 characters, with no control characters.
- A search stops at 2,000 matches, after 10 seconds or when its matches fill one read, and says why. A search in the panel's own log reads the whole file. A line longer than 16 KiB is cut, so text past the cut isn't found. The search keeps the newest matches, at most 2,000 and 1 MiB of text, and says the list is cut when it drops older ones. A journal search looks through the newest 20,000 entries.
- The agent holds at most 64 connections at once.

## What to do when it fails

**"Nothing logged here."** The log may be empty, or rotated. Pick **File** and an archive.

**A search says it stopped at 2,000 matches, after 10 seconds or because the matches filled the answer.** Narrow the search, or pick an archive. In the panel's own log, a search that finds more than 2,000 matches, or more than 1 MiB of matching text, shows the newest ones.

**An archive is damaged or cut off.** The page shows the lines up to that point.

**A log file is missing.** A site's cron log appears only after a cron job runs. The Laravel log appears after Laravel writes to it.

**Saving the log settings fails.** The page says that the log settings are still being applied while another save runs. Wait, then try again. If logrotate rejects the rules, the old rules and settings stay. The job's log under **Jobs** has logrotate's message.

**One site's own logs don't rotate, or its old archives stay.** Run `journalctl -u zimam-maintenance.service` over SSH. It names the site and the reason. Repair the site's `logs/` folder as the site's user: for `Permission denied`, set its mode back to 750; for `not a directory`, delete the file that took its place and create the folder again.

**The disk fills with logs anyway.** Lower **Keep logs for** or **Logs per site, at most**. The cap counts archives, not live logs. A very busy site can fill a live log between rotations. The maintenance run starts logrotate every 15 minutes, so a file that passes the rotation size rotates within that time.

**The agent can't be reached.** The log pages need the agent, except the panel's own log. See [The panel says it can't reach the agent](troubleshooting.md#the-panel-says-it-cant-reach-the-agent).

Last checked against v1.1.1.
