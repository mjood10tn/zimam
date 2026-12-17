# Known issues

Zimam is in a public beta. This page lists what you may meet, what you see when you do, and what to do about it. It covers limits and rough edges, not every bug. To report one, see [Report a problem](#report-a-problem).

Accepted security trade-offs, such as sites sharing one Valkey, are on the [security model](security/model.md#accepted-risks) page.

## Open issues

### Install and upgrades

**An upgrade fails and rolls back after you set an IP allowlist.**
The panel's IP allowlist also covers the health check, and the check runs from `127.0.0.1`. If the list leaves that address out, every upgrade fails its health check and is undone. A failed automatic patch then turns automatic patches off. `zimam-agent panel setup-link --clear-ip-allowlist` also fails. Keep `127.0.0.1` in the allowlist. If you are already locked out, [Recovery](guide/recovery.md) has a direct command that clears the list.

**`--php` with a version Zimam doesn't support fails late.**
The installer only checks that the value looks like a version number. A version outside 8.2 to 8.5 fails after the packages and the agent are installed. Run the installer again with a supported version.

**The upgrade from v0.7.x to v0.8.0 can show as failed although it worked.**
The panel of the old release may record the upgrade as failed if it asks for the job's status while the agent restarts. Wait a few minutes, then run `sudo cat /var/lib/zimam/release.json`. If `installed` says 0.8.0 and there is no `pending`, the upgrade worked. If `pending` is there, it is still running or was interrupted, so don't start another one yet. Upgrades from v0.8.0 on don't have this problem.

**An upgrade you start over SSH isn't in the panel's history.**
**History** on the Updates page lists upgrades started from the panel and automatic patches only. After `zimam-agent upgrade`, check the result with `zimam-agent version`, or open **Logs** and read the **Zimam audit log**, where the upgrade is written as `cli:root`. See [Upgrades](guide/upgrades.md).

**A successful automatic patch sends no notification.**
Only a failed one does. Look at **History** on the Updates page, or at the installed version, to see that patches are going in.

### Sites and deploys

**A deploy is refused because the release has no `public/` folder.**
Zimam serves every site from the `public/` folder of its repository. There is no setting for another folder. Put the files to serve in `public/`, or have the deploy script build it. The site keeps serving the release it had. The check runs after Composer and the deploy script, so whatever they already did stays, such as the database migrations of a Laravel site. See [Deploys](guide/deploys.md).

**Deleting a site needs MySQL and Valkey running when the site uses them.**
A site with databases or a MySQL user needs MySQL. A site with a Valkey user needs Valkey. Zimam checks before it changes anything and refuses if one is stopped. Start it, then delete the site again.

### Databases and cache

**`php artisan cache:clear` fails when a site caches in Valkey.**
Each site's Valkey user is denied `FLUSHDB`. Use `config:clear`, `route:clear`, `view:clear`, `event:clear` or `optimize` instead. See [Cache](guide/cache.md).

**MySQL binary logging is off.**
You have no point-in-time recovery and no replication unless you turn binary logging on yourself. Zimam's own backups are full dumps. See [Databases](guide/databases.md).

**The panel can't uninstall MySQL or Valkey.**
Once installed, they stay. Removing them is manual, over SSH.

### Queue workers and cron jobs

**A worker shows "failed, systemd stopped restarting it".**
systemd stops restarting a process that starts more than 10 times in 10 minutes. A clean exit counts as a start. A custom command that ends faster than about once a minute reaches the limit. Fix the command, then press **Restart** on the worker. See [Queue workers](guide/workers.md).

**Laravel Reverb starts but isn't supported.**
Zimam has no WebSocket proxy yet.

### Server security and updates

**The SSH form doesn't show settings from a `Match` block or from `ssh.socket`.**
It shows the settings `sshd` uses for every connection. A setting that applies only to some users or addresses, or a port you set only in your own `ssh.socket` drop-in, isn't in the form. Check those files yourself before you change SSH. See [Server security](guide/server-security.md).

**The SSH form can't move a port set with `ListenAddress`.**
If your own `sshd` configuration has a line such as `ListenAddress 203.0.113.10:2222`, the form shows 2222. Zimam writes only `Port`, so `sshd` stays on 2222 when you enter another port. If you keep that change, Zimam can also close its firewall rule for 2222, and new SSH connections fail. Change the port in that line yourself, and press **Keep** only after a new SSH connection works.

**With automatic reboot on, installing security updates can schedule a reboot.**
**Install updates now** with **Security updates only** runs Ubuntu's unattended upgrades, which follow the automatic reboot setting. The Updates section shows the reboot as scheduled. **Cancel reboot** cancels it.

**Automatic security updates don't cover PHP or Node.js.**
They install Ubuntu's security updates only, and so does **Security updates only**. PHP from sury and Node.js from NodeSource come in with **All updates**: open **Server security**, press **Install updates now** and choose **All updates**. That runs `apt-get upgrade` over every package source on the server. Node.js also has **Update** on its own page. The PHP page has no update button.

**Only root can use `crontab` and `at`.**
A non-root login on the server, such as `ubuntu`, can't use them. A name you add to `/etc/cron.allow` or `/etc/at.allow` by hand is lost the next time the installer runs, a repair runs or Zimam upgrades. For a task of the server's own, use root's crontab (`sudo crontab -e`). For a site's work, use a site cron job, which runs as the site's user. See [The scheduler](guide/scheduler.md).

### Backups

**A database backup with views, triggers, stored routines or events doesn't restore.**
The restore fails. A restore into a new database leaves nothing behind. A restore over an existing database may leave it partly replaced, so restore into a new name first. See [Backups](guide/backups.md).

**A backup destination can't be edited, and replacing it loses its keys.**
You can't change a destination's settings or pin a new SFTP host key. The only way is to delete the destination and add it again. That removes its encryption keys, and the panel can't restore the old backups afterwards. First store the keys with **Show keys again**, and for a changed SFTP host key, confirm that the new key is genuine. The steps are under [Delete a destination](guide/backups.md#delete-a-destination).

**A backup older than the log retention can't be restored from the panel.**
The **Runs** table drops runs older than **Keep logs for** under **Settings**, 14 days by default, and **Restore** is only on a run's row. The backup itself stays on the destination. Raise **Keep logs for** to cover the oldest backup you keep. See [Backups](guide/backups.md#retention).

**The panel's own database can't be restored from the panel.**
A plan can include the panel's own database, and the backup is made. The panel has no restore for it. Recovering it is manual, over SSH.

### Notifications

**An email channel keeps showing "Last send failed".**
After one failed email, the message stays in **State** even when later emails arrive. Press **Send test** on the channel to clear it.

**A notification channel's token or webhook URL can't be changed.**
Delete the channel and add it again. See [Notifications](guide/notifications.md).

## Beta limits

**Backups were tested only against test servers.**
The tests ran against an S3-compatible server and an OpenSSH server that belong to Zimam's test setup. Zimam has not been run against a real provider's S3 service, such as AWS S3 or Backblaze B2, so a provider's quirks may show up. Before you rely on a backup plan, add the destination, press **Test**, run a backup, and restore it into a new database or a scratch folder.

**One provider is tested.**
The end-to-end suite runs on Hetzner Cloud servers, amd64 and arm64. The upgrade and rollback scenario runs there on amd64 only. Backups and automatic patches are tested only in a container, not on a Hetzner server. Other providers may work. See [Providers](reference/providers.md).

## Report a problem

- A bug or a missing feature: open an issue on [GitHub](https://github.com/mjood10tn/zimam/issues/new/choose).
- A question or an idea: use [Discussions](https://github.com/mjood10tn/zimam/discussions).
- A security problem: don't open a public issue. Follow the [security policy](../SECURITY.md).

Last checked against v0.8.0.
