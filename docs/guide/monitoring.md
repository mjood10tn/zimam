# Monitoring

## What it does

Zimam shows you how the server is doing and tells you when something needs attention.

- The **Dashboard** lists the warnings now in force, your sites, what ran and what runs next.
- The **Monitoring** page shows live figures, the state of the services Zimam watches, and charts of the last hour, 24 hours or 7 days.
- Notification channels can send each warning to you. See [Notifications](notifications.md).

The agent reads the figures from the server.

## Panel steps

### Dashboard

Open **Dashboard**. The headline counts warnings and critical problems. Beside it are meters for CPU, memory and the root disk, and any other disk that is too full. The mark on a meter is the point where its warning starts.

Each warning has a title, what to do under **Details** and, for some, an action button:

- **Reboot required**: **Schedule reboot**.
- Security updates pending: **Install updates now**.
- **Zimam <version> is available**: **Open Updates**.
- A certificate that ends soon, or has ended: **Open site**.
- A site that failed to set up: **Open site**.
- A disk that is too full: **Open Logs**.
- A worker that keeps restarting: **Open site**.
- Memory and service warnings (see [Warnings](#warnings)).

Critical problems come first, with their details open. Below the warnings:

- **Sites** lists up to 20 sites with their domain, PHP version, certificate and last deploy.
- **Time line** shows the last jobs that ended, the jobs running now, and what runs next: backups, the daily security checks and the next certificate to end.
- **Services** is one line while every watched service runs. It opens by itself when one doesn't.
- **Server** shows the agent's version, Nginx, PHP, MySQL and Valkey versions, the panel's domain, reboot state and pending updates.

When the agent doesn't answer, the **Dashboard** keeps the last reading and says how old it is.

### Monitoring

Open **Monitoring**.

- The headline says how many readings need attention. Below it are meters for CPU (with the load over 1, 5 and 15 minutes), memory, swap and each disk (with the percent of inodes used), then the network traffic per second. The mark on a meter is the point where its warning starts. The meters refresh every 5 seconds. If the agent stops answering, they show the last reading and say so.
- The warnings that these readings raise follow, each with what to do under **Details**.
- **Services** shows each watched unit as Active, Inactive, Failed, Starting, Stopping or Reloading. Units that aren't active come first.
- Five charts follow: CPU busy, load, memory and swap used, network, and disk used. **Last hour**, **Last 24 hours** and **Last 7 days** set the range of all five. They update every 60 seconds. The panel remembers the range until you sign out.

The times on this page use the time zone you chose under **Settings**. See [Settings](../reference/settings.md).

## What Zimam changes on the server

Nothing. Monitoring only reads.

- The agent reads `/proc` for CPU, memory, load and network, and the mounted filesystems for disks. It asks systemd for the state of each watched unit.
- The panel's scheduler, run by the timer `zimam-panel-scheduler.timer`, stores one sample every minute in the panel's own database. A daily job deletes samples older than 7 days. If the agent doesn't answer, no sample is stored, so a chart shows a gap, not zeros.
- Disks: Zimam lists real filesystems and leaves out kernel and memory-backed ones, `squashfs` (snap images, which are always 100% full) and FUSE mounts (`fuse` and `fuse.*`, which any user can make). Disks on `fuseblk` are listed.
- Watched services:
  - `nginx.service`;
  - `php<version>-fpm.service` for each PHP version that has a Zimam pool;
  - `mysql.service` and `valkey-server.service` once installed;
  - `fail2ban.service` once installed;
  - `zimam-agent.socket`, `zimam-panel-queue.service`, `zimam-panel-scheduler.timer`, `zimam-maintenance.timer` and `certbot.timer`;
  - `ssh.socket` or `ssh.service`, whichever is enabled.

## Limits and defaults

### Warnings

| Warning | When it starts |
| --- | --- |
| Disk | A mount is more than 85% full. |
| Memory | Less than 10% of memory is available. |
| Service | A watched unit isn't active. **Failed** is critical. Any other state is a warning. |
| Worker keeps restarting | A queue worker that last failed restarted more than 5 times in 10 minutes. This is a warning. |
| Worker has stopped | systemd gave up restarting a failed worker. This is critical. |
| Certificate | An issued certificate ends within 14 days (warning) or has ended (critical). |
| Reboot required | Installed updates need a reboot. |
| Security updates | One or more security updates are pending. |
| Zimam update | A newer release is out. |

The pending update counts come from the package lists. They are as fresh as apt's last daily run, and the agent recounts at most once an hour.

### Other numbers

- Live figures: every 5 seconds.
- Samples: one per minute, kept 7 days.
- Charts: the hour and the day plot every sample. The week plots 10-minute averages.
- The maintenance run, every 15 minutes, recounts the pending updates when the last count is more than an hour old.

## What to do when it fails

**"No reading from the agent yet."** or the banner **The panel can't reach the agent.** The panel and the agent are separate programs. Your sites keep running. See [The panel says it can't reach the agent](troubleshooting.md#the-panel-says-it-cant-reach-the-agent).

**A chart has gaps.** The agent didn't answer for those minutes, or the panel's database was restored: the samples are in it, so those made after the backup are gone. See the agent steps above.

**Disk is more than 85% full.** Free some space. Old releases, backups and logs are the usual causes. Logs rotate on their own, and the **Settings** page caps logs per site. See [Logs](logs.md).

**Memory is low.** The server may start swapping or stopping processes. Check what uses memory over SSH with `top`, or move to a larger server.

**A service shows as failed.** Run `sudo systemctl status <unit>` over SSH. Then read its log under **Logs**. See [Logs](logs.md).

**A worker keeps restarting or has stopped.** Read the site's **Queue workers journal** under **Logs**, fix the cause, then restart it from the site's **Workers** tab. See [Queue workers](workers.md).

Last checked against v0.9.2.
