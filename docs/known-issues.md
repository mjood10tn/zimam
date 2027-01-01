# Known issues

This page lists what you may meet, what you see when you do, and what to do about it. It covers limits and rough edges, not every bug. To report one, see [Report a problem](#report-a-problem).

Accepted security trade-offs, such as sites sharing one Valkey, are on the [security model](security/model.md#accepted-risks) page.

## Open issues

Faults and missing parts that a later release may fix.

### Install and upgrades

**An upgrade from v0.7.x can show as failed although it worked.**
The panel of the old release may record the upgrade as failed if it asks for the job's status while the agent restarts. Wait a few minutes, then run `sudo cat /var/lib/zimam/release.json`. If `installed` names the release you upgraded to and there is no `pending`, the upgrade worked. If `pending` is there, it is still running or was interrupted, so don't start another one yet. Upgrades from v0.8.0 on don't have this problem.

### Databases and cache

**`php artisan cache:clear` fails when a site caches in Valkey.**
Each site's Valkey user is denied `FLUSHDB`. Use `config:clear`, `route:clear`, `view:clear`, `event:clear` or `optimize` instead. See [Cache](guide/cache.md).

**MySQL binary logging is off.**
You have no point-in-time recovery and no replication unless you turn binary logging on yourself. Zimam's own backups are full dumps. See [Databases](guide/databases.md).

**The panel can't uninstall MySQL or Valkey.**
Once installed, they stay. Removing them is manual, over SSH.

### The GitHub connection

**A push during a move can deploy twice, or not at all.**
When you move a site between a deploy key and the GitHub connection, a push that reaches GitHub at that moment can arrive at both webhooks. It then deploys twice, or neither takes it. Check the **Deployments** list after the move, and press **Deploy now** if the last push is missing. To avoid it, move while nobody pushes.

**A push right after you install the app again may be ignored.**
Until the panel has read the new installation from GitHub, a push from it is answered **Ignored: the event is from an installation the panel doesn’t use.** Open the **GitHub** page, then redeliver the push on GitHub or press **Deploy now**.

**"Waiting for approval on GitHub" shows for every organization app that was never installed.**
GitHub doesn't tell Zimam whether an approval was asked for. If you closed the installation page, nobody has a request to approve: press **Continue on GitHub**. A personal account shows **Not finished**. An app that was installed before shows **Not connected any more**.

**Connecting a lost account again leaves its old app on GitHub.**
**Connect again** makes a new app. Delete the old one on GitHub: in the account's or organization's settings, under **Developer settings**, then **GitHub Apps**, open it and choose **Advanced**.

**A wrong server clock shows as a refused key.**
GitHub checks the time in what the panel signs. With a clock that is off, the account shows **Key refused**. Run `timedatectl` over SSH, set the time, then press **Check again**.

**After you rename an account, an AI tool may give a new site a deploy key.**
The panel finds the account by the name it last read. Open the **GitHub** page after a rename, so it reads the new one. A site that got a key can be [moved](guide/github.md#move-a-live-site-from-a-deploy-key).

### WebSockets

**Laravel Reverb starts but isn't supported.**
Zimam has no WebSocket proxy yet.

### Updates of PHP and Node.js

**Automatic security updates don't cover PHP or Node.js.**
They install Ubuntu's security updates only, and so does **Security updates only**. PHP from sury and Node.js from NodeSource come in with **All updates**: open **Server security**, press **Install updates now** and choose **All updates**. That runs `apt-get upgrade` over every package source on the server. Node.js also has **Update** on its own page. The PHP page has no update button.

### Backups

**A restored view, trigger, routine or event that uses another database doesn't work.**
A restore runs as the target database's definer account, which has rights on that database only. A view of another database makes the restore fail. A trigger, routine or event like that is restored and fails when it runs, and such a trigger makes every write to its table fail. Drop it, or create it again as the site's MySQL user. The same applies to an object that names its own database when you restore it under another name. See [Backups](guide/backups.md#restore).

**`schema:dump` fails on a restored routine.**
Laravel's `php artisan schema:dump` runs `mysqldump --routines` as the site's MySQL user, which can't read the code of a routine a restore made. Drop the routine and create it again as the site's user. See [Backups](guide/backups.md#restore).

**The panel can't be restored from some backups made before v1.1.1.**
Zimam checks the panel's part of a backup against the record this server kept of that run. Before v1.1.1, it deleted those records after **Keep logs for** (14 days by default), and they don't come back. Such a run still shows **Restore the panel**, but the restore is refused with "This server no longer has its record of backup ...". Restore a newer backup. From v1.1.1, the record stays as long as the backup and its plan. The sites' files and databases in an old backup can still be restored. See [Backups](guide/backups.md#restore-the-panel).

**A panel backup is restored only on the server that made it.**
The panel's database holds values sealed with the panel's own key, which no backup contains. A backup from another install, or from a server you rebuilt, is refused. To start over on a new server, install Zimam there and set up your sites again. See [Backups](guide/backups.md#restore-the-panel) and [Recovery](guide/recovery.md#restore-the-panels-database-by-hand).

## Limits by design

These work as intended, mostly to keep the server safe. They are listed because they can surprise you.

### Deleting a site

**Deleting a site needs MySQL and Valkey running when the site uses them.**
A site with databases or a MySQL user needs MySQL. A site with a Valkey user needs Valkey. Zimam checks before it changes anything and refuses if one is stopped. Start it, then delete the site again.

### Queue workers

**A worker shows "failed, systemd stopped restarting it".**
systemd stops restarting a process that starts more than 10 times in 10 minutes. A clean exit counts as a start. A custom command that ends faster than about once a minute reaches the limit. Fix the command, then press **Restart** on the worker. See [Queue workers](guide/workers.md).

### Server security and updates

**In a container, a site can take MySQL's or Valkey's port while the server is down.**
Zimam keeps a site's programs off ports 3306 and 6379 with systemd's `SocketBindDeny`. systemd can't enforce that where the kernel is shared, as in an LXC or OpenVZ container. Use a virtual or dedicated server. See [Server security](guide/server-security.md#mysqls-and-valkeys-ports).

**An update of MySQL from your own cron job fails, and MySQL stays stopped.**
Cron can't use port 3306, so that no site can take it, and MySQL's package needs that port during an update. Updates from the panel and Ubuntu's automatic ones aren't affected. Remove the cron job and use those. To repair a stopped MySQL, run `sudo dpkg --configure -a` over SSH, then `sudo systemctl start mysql`. See [Server security](guide/server-security.md#mysqls-and-valkeys-ports).

**The SSH form doesn't show settings from a `Match` block or from `ssh.socket`.**
It shows the settings `sshd` uses for every connection. A setting that applies only to some users or addresses, or a port you set only in your own `ssh.socket` drop-in, isn't in the form. Instead, the form names the files that hold such settings: `/etc/ssh/sshd_config` and the `.conf` files in `/etc/ssh/sshd_config.d/` with a `Match` line, and the `.conf` files in `/etc/systemd/system/ssh.socket.d/` with a `ListenStream` port. It doesn't look in any other file, such as one that your own `Include` line adds. Check those files yourself before you change SSH. See [Server security](guide/server-security.md).

**The SSH form can't move a port set with `ListenAddress`.**
If your own `sshd` configuration has a line such as `ListenAddress 203.0.113.10:2222`, the form shows 2222. Zimam writes only `Port`, which that line overrides. If `sshd` wouldn't listen on a port you enter, Zimam refuses the change and puts the old settings back. You can still save the other settings with port 2222. To move the port, allow the new one under **Firewall** first. Then change it in that line, run `sudo systemctl daemon-reload`, and restart SSH with `sudo systemctl restart ssh.socket` (`ssh.service` if your server doesn't use the socket). Keep your session open until a new SSH connection works. See [Server security](guide/server-security.md#what-to-do-when-it-fails).

**A UFW rule of your own can keep 80 and 443 open to everyone.**
Zimam doesn't remove a rule such as `Nginx Full` or `80,443/tcp`. While one is there, **Open 80 and 443 only to Cloudflare** can't be turned on, and the job names the rule. If you add one later, a plain `80/tcp` or `443/tcp` rule included, or had one when you upgraded, the switch still shows on, and the security check **Cloudflare ranges up to date** warns and names the rule. Remove it yourself. See [Cloudflare](guide/cloudflare.md#limits-and-defaults).

**With automatic reboot on, installing security updates can schedule a reboot.**
**Install updates now** with **Security updates only** runs Ubuntu's unattended upgrades, which follow the automatic reboot setting. The install dialog says so while the setting is on, and the Updates section shows the reboot as scheduled. **Cancel reboot** cancels it.

**Only root can use `crontab` and `at` until you add a name.**
A non-root login on the server, such as `ubuntu`, can't use them at first. To allow it, add the name to `/etc/cron.allow` or `/etc/at.allow`, for example `sudo sh -c 'echo ubuntu >> /etc/cron.allow'`. The name stays when the installer runs again, a repair runs or Zimam upgrades. A name with a dot or a capital letter is removed. For a task of the server's own, use root's crontab (`sudo crontab -e`). For a site's work, use a site cron job, which runs as the site's user. See [The scheduler](guide/scheduler.md).

### Backup retention

**A plan with a part that keeps failing deletes no old backups.**
Zimam deletes old backups only after a run that saved every part. Until then they add up on the destination. The text under the run's status names the part that failed: fix it, or take it out of the plan. See [Backups](guide/backups.md#retention).

## Limits of testing

**Backups were tested only against test servers.**
The tests ran against an S3-compatible server and an OpenSSH server that belong to Zimam's test setup. Zimam has not been run against a real provider's S3 service, such as AWS S3 or Backblaze B2, so a provider's quirks may show up. Before you rely on a backup plan, add the destination, press **Test**, run a backup, and restore it into a new database or a scratch folder.

**One provider is tested.**
The end-to-end suite runs on Hetzner Cloud servers, amd64 and arm64. The upgrade and rollback scenario runs there on amd64 only. Backups, automatic patches and the end-to-end test of AI access run only in a container, not on a Hetzner server. Other providers may work. See [Providers](reference/providers.md).

## Report a problem

- A bug or a missing feature: open an issue on [GitHub](https://github.com/mjood10tn/zimam/issues/new/choose).
- A question or an idea: use [Discussions](https://github.com/mjood10tn/zimam/discussions).
- A security problem: don't open a public issue. Follow the [security policy](../SECURITY.md).

Last checked against v1.1.3.
