# Troubleshooting

## What it does

This page helps you find out what went wrong and where to look. Start with the symptom. Each section says which log or page tells you more.

Most actions in Zimam are jobs. The panel sends a job to the agent, the agent runs it in its own systemd unit, and the result comes back to the panel. A job that fails says why. A config file that fails its test is never left in place: Zimam puts the previous files back.

For problems that stop you from signing in, see [Recovery](recovery.md).

## Panel steps

### Read a failed job

1. Open **Jobs**. The top says how many jobs run now and how many failed in the last 7 days. Each row shows the **Job** with its command under it, **Subject**, **Status**, **Submitted** and **Finished**. **Status** and **Job** above the table filter the list.
2. Open the job. **Error** says what went wrong. **Log** shows what the agent did, and updates every 2 seconds while the job runs.
3. A job's status is **Waiting**, **Queued**, **Running**, **Succeeded**, **Failed** or **Cancelled**.
4. For a job that hasn't started, **Cancel job** changes nothing on the server. For a running job, it stops the agent where it is. For most jobs, what it already changed stays, and running the same action again continues from there. An upgrade, a rollback, a panel restore, an added extra domain, and a PHP switch before the site runs on the new version are undone instead. A backup run deletes what it uploaded.

### Read the logs

Open **Logs**. These sources help most:

- **Zimam agent and jobs** (the agent's journal);
- **Panel (Laravel) log**;
- **Zimam audit log** (every change, as one JSON line each);
- **Nginx global error log**, and a site's own **Nginx error log** and **PHP error log**.

See [Logs](logs.md).

### Run the security checks

Open **Security checks** and press **Run checks now**. A check that fails says what is wrong. See [Server security](server-security.md).

## What Zimam changes on the server

Nothing by itself. These are the places that hold the facts when you look:

| What | Where |
| --- | --- |
| Agent settings | `/etc/zimam/agent.json` |
| Agent state: sites, jobs, release record, pending changes | `/var/lib/zimam/` |
| Audit log | `/var/log/zimam/audit.log` |
| Job logs | `/var/log/zimam/jobs/<job id>.log` |
| Site logs | `/var/log/zimam/sites/<site>/` |
| The agent's socket | `/run/zimam/agent.sock` |
| Each job's systemd unit | `zimam-job-<job id>` |
| The panel | `/home/zimam/panel/current` |

The config files Zimam renders carry a comment `Managed by Zimam` that says changes are overwritten. Change them through the panel, not by hand. The check **Config matches Zimam's template** fails when someone changed a site's files.

## Limits and defaults

Each job runs in a systemd unit with a memory limit and a time limit. A job that passes either is stopped. Swap is off for jobs, so one over its memory limit is killed rather than slowed. A backup run is the exception: if a program that reads a part runs out of memory, only that part fails and the run goes on.

| Job | Time limit |
| --- | --- |
| Create, change or delete a site, issue a certificate | 300 seconds |
| Deploy | 1800 seconds (30 minutes) |
| Install PHP, MySQL, Valkey or Node.js | 900 seconds |
| Run security checks | 600 seconds |
| Install OS updates | 3600 seconds |
| Run or restore a backup | 21600 seconds (6 hours) |
| Upgrade Zimam | 1800 seconds |
| Rollback | 900 seconds |
| Restore the panel | 1800 seconds |
| Firewall or SSH change | 120 seconds |
| Cloudflare change | 300 seconds |

For all of them, see [Limits](../reference/limits.md).

When the agent is busy, the panel retries a job for up to 15 minutes (35 for a deploy). After that it gives up with `Gave up after <minutes> minutes: another job kept the server or this site busy.` Cancel and try again later.

Other limits you may meet:

- Login is throttled to 5 attempts, counted per email address and IP address.
- After 5 wrong passwords in a password confirmation, every try is refused for the rest of the minute.
- The agent holds at most 64 connections at once.

## What to do when it fails

### The panel says it can't reach the agent

The banner reads **The panel can't reach the agent.** Your sites keep running. The panel shows what the agent last reported and pauses actions. Over SSH:

```bash
sudo systemctl status zimam-agent.socket
sudo journalctl -u zimam-agent.service -n 100
```

If the units are wrong, `sudo zimam-agent bootstrap --repair` checks them and writes them again. See [Recovery](recovery.md).

### A job is stuck, or the result is unknown

The message "The panel stopped checking this job, so its result is unknown. Check the server over SSH." means the panel gave up following the job. Look at the job's log in `/var/log/zimam/jobs/`, or at **Zimam agent and jobs** under **Logs**.

A job that an [AI tool](ai-access.md) started can say "The agent didn’t answer when this was sent, so it isn’t known whether it ran." Check the site before you try again.

### "... programs that read files as s_<site> wait for a file system that doesn't answer"

Something is mounted in the site's home, such as a remote folder over `sshfs`, and its server doesn't answer. A program that reads it can't be stopped until it does, so Zimam starts no more programs that read this site's files. Other sites are not affected. Over SSH, find the mount and unmount it:

```bash
findmnt -l | grep /home/s_<site>
sudo umount -f <folder>
```

Use `-f`, which also ends the reads that wait. If the message stays, end the program that serves the mount, such as `sshfs`.

### You can't sign in

- **Wrong password too often.** Login is throttled. Wait, then try again. Repeated failed sign-ins can ban your address in fail2ban's **Panel sign-in** jail. See [Server security](server-security.md).
- **Lost your password or 2FA device, or the IP allowlist blocks you.** See [Get a new setup link](recovery.md#get-a-new-setup-link).

### A change reverted by itself

For a firewall, SSH or Cloudflare change you didn't keep, the panel says it was not kept in time and that the server put the previous settings back. Make the change again and press **Keep** before the countdown ends. The windows are in [Server security](server-security.md#limits-and-defaults). To revert a waiting change over SSH, see [Undo a change that is waiting](recovery.md#undo-a-change-that-is-waiting).

### Jobs after or during a panel restore

While a [panel restore](backups.md#restore-the-panel) runs, every other job is refused as busy. After it, a job that was waiting or running when the backup was made shows **Failed** with "Lost in the panel restore; check the server's state". If an upgrade or rollback is refused with "A panel restore didn't finish", and the message stays, see [Clear a panel restore that didn't finish](recovery.md#clear-a-panel-restore-that-didnt-finish).

### A site doesn't load

1. Open **Sites**, open the site and check its status.
2. Read the site's **Nginx error log** and **PHP error log** under its **Logs** tab.
3. Check **Monitoring**. Nginx or the site's `php<version>-fpm` service may not be active.
4. Open **Security checks**. If **Config matches Zimam's template** doesn't pass for the site, it is in the list at the top.
5. If you set an IP allow list or password protection, a request from outside the list is refused on purpose.

### GitHub connection

These are for sites and accounts that use the [GitHub connection](github.md). A failed deploy leaves the live release as it was.

| What you see | What it means and what to do |
| --- | --- |
| **A GitHub account can only be connected over HTTPS.** | Give the panel a certificate and open it over `https`. |
| **This connection attempt has expired. Start again.** | Creating the app took over an hour, or you came back in another session. Start again. Delete any app GitHub made for it. |
| **GitHub created the app, but Zimam couldn’t finish.** | Delete that app on GitHub, then start again. |
| **Waiting for GitHub.** under a deploy | GitHub doesn't answer. The deploy tries again by itself for up to 35 minutes. |
| **GitHub asked Zimam to wait until …** | A GitHub rate limit. The deploy goes on after that time. |
| **Gave up after 35 minutes: at the last try, GitHub didn’t answer or asked for more time.** | Deploy again when GitHub works. If the message says an earlier try may have run, check the live release first. |
| **GitHub didn’t answer, so nothing was changed.** | Connecting a repository didn't happen. Try again in a few minutes. |
| **Zimam can’t read … any more.** | The repository was removed from the app, deleted or transferred. Allow it on GitHub, or choose another. |
| **The GitHub connection for … is suspended.** | Unsuspend the app on GitHub. |
| **The GitHub account … isn’t connected.** or **isn’t connected any more.** | Connect the account again on the **GitHub** page, or [go back to a deploy key](github.md#go-back-to-a-deploy-key). |
| **GitHub refuses the key of the connection for …** | Check the server's clock. If it is right, disconnect and connect again. |
| **GitHub refused access to the repository. Deploy again.** | GitHub refused the token during the fetch. Deploy again. If it repeats, check the account's state on the **GitHub** page. |
| **The access token is gone. Deploy again.** | The token was lost before the job started, for example by a restart. Deploy again. |
| **Finish the Zimam upgrade first.** | The agent is older than 1.2.0. Finish the [upgrade](upgrades.md). |
| **This repository has no commits yet.** | Push a commit, then **Refresh the list**. |
| **… (Zimam can’t use this name)** | The repository or branch name has characters Zimam doesn't take. Rename it on GitHub. See [the rules](deploys.md#limits-and-defaults). |
| A line in the job log: `GitHub didn't revoke the access token …` | The deploy goes on. The token ends by itself within the hour. |
| A line in the job log: `Deleting the site's old deploy key failed …` | The next successful deploy tries again. |
| **… is disconnected here only** | GitHub couldn't be told. Uninstall and delete the app on GitHub. |

### A certificate fails

See [Certificates](certificates.md), or [Cloudflare](cloudflare.md) if the origin restriction is on.

### The disk is full

See [Monitoring](monitoring.md) and [Logs](logs.md).

### An upgrade failed

See [Upgrades](upgrades.md#what-to-do-when-it-fails).

### An install step failed

See [Install Zimam](install.md#what-to-do-when-it-fails).

### Time looks wrong

The panel shows times in the zone you chose under **Settings**. Cron jobs, the update window and scheduled reboots use the server's own time zone. See [Settings](../reference/settings.md).

## Ask for help

If you are stuck, ask on [GitHub Discussions](https://github.com/mjood10tn/zimam/discussions). For a bug, open an issue at [GitHub Issues](https://github.com/mjood10tn/zimam/issues). Include:

- your Zimam version, from `sudo zimam-agent version`;
- what you did, and what you expected;
- the job's error and log, or the lines from **Zimam agent and jobs**.

Remove passwords, tokens, keys and setup links from anything you paste. Don't report a security problem in a public issue. Follow the [security policy](../../SECURITY.md), or use the [private report form](https://github.com/mjood10tn/zimam/security/advisories/new).

Last checked against v1.1.0.
