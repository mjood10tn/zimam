# Recovery

## What it does

This page is for when you can't get in or something went wrong. Everything here runs over SSH, as root, with the `zimam-agent` command. The panel can't help you, because the problem is often the panel itself.

The four tools are:

| You need to | Run |
| --- | --- |
| Get back into the panel (lost password, lost 2FA device, locked out by the IP allowlist) | `zimam-agent panel setup-link` |
| Undo a firewall, SSH or Cloudflare change that is still waiting | `zimam-agent change revert <id>` |
| Bring a broken install back in line with its settings | `zimam-agent bootstrap --repair` |
| Go back to the release before the last upgrade | `zimam-agent rollback` |

See [Command line](../reference/cli.md) for every subcommand and flag.

## Steps

You run these steps on the server over SSH, not in the panel. You only use the panel again once you are back in (see [After you are back in](#after-you-are-back-in)).

### Get a new setup link

```bash
sudo zimam-agent panel setup-link
```

It prints a link on the first line, then a line that starts with `Panel IP allowlist:`, which shows the addresses the panel accepts (or `empty`). Open the link in your browser within 60 minutes. A link works once. A new link replaces every unused one.

If the panel has an admin already, the link resets that admin: new email and password, every session ended, 2FA removed. With no admin yet, the link creates it.

If the IP allowlist locked you out, empty it at the same time:

```bash
sudo zimam-agent panel setup-link --clear-ip-allowlist
```

This sets the allowlist to empty before it issues the link. Then everyone can reach the panel again, and two-factor sign-in still applies.

**HTTPS must work first.** The command checks that the panel answers over HTTPS before it makes a link, because a link to a panel that doesn't answer wouldn't open. The check needs:

- the panel's certificate to exist (`/etc/letsencrypt/live/zimam-panel/cert.pem`);
- Nginx to serve that certificate, valid now and for the panel's domain;
- the panel to answer `GET /up` with 200. The check connects from the server itself, and the panel's IP allowlist lets `GET /up` from that address through. A panel on 0.8.0 does not: see below.

If it fails, the command prints `the panel doesn't answer over HTTPS, so a setup link wouldn't open` and the reason, and exits with 1. The allowlist is not cleared then. If the reason says the panel has no certificate yet, run `zimam-agent bootstrap --repair`.

**Locked out by an allowlist, on a panel running 0.8.0.** Release 0.8.0 applies the allowlist to its own check from `127.0.0.1`, so the command above can't pass it. From 0.8.1 on it can, and you don't need this. On 0.8.0, run the panel's own command instead. It skips the HTTPS check. The PHP version is the `panel_php` value in `/etc/zimam/agent.json`:

```bash
sudo grep panel_php /etc/zimam/agent.json
cd / && sudo env HOME=/home/zimam setsid -w /usr/sbin/runuser -u zimam -- /usr/bin/php<panel_php> /home/zimam/panel/current/artisan zimam:setup-link --clear-ip-allowlist </dev/null | cat -v
```

`setsid`, `</dev/null` and `cat -v` keep the panel's code away from your terminal.

For `"panel_php": "8.4"` the PHP program is `/usr/bin/php8.4`. The output is the link and the `Panel IP allowlist:` line. This run writes no audit entry. If the server runs 0.8.0, include `127.0.0.1` when you add your addresses again.

A setup link that is wrong, expired or used answers 404 and counts as a failed sign-in for the fail2ban jail **Panel sign-in**. Don't try a bad link again and again.

### Undo a change that is waiting

A firewall, SSH or Cloudflare change that you didn't keep reverts by itself when its time runs out (the windows are in [Server security](server-security.md#limits-and-defaults)). This command reverts it at once:

```bash
sudo zimam-agent change revert <id>
```

The id is the file name in `/var/lib/zimam/changes`:

```bash
ls /var/lib/zimam/changes
```

Each file is `<id>.json`. The id is a 26-character ULID. The same command is what the revert timer runs when you don't press **Keep** in time.

- It puts the previous settings back: the old UFW rules files, the old SSH drop-in, or the old web rules.
- If the id has no record any more (the change was already kept or reverted), there is nothing to do. The command prints `No change <id> is waiting: it was kept, or already reverted.` and exits with 0.
- If the revert fails, the record stays and the server tries again every minute until it works. The maintenance run (every 15 minutes) tries too.
- The command takes exactly one argument. A wrong id prints `usage: zimam-agent change revert <id>` and exits with 2.

### Repair an install

```bash
sudo zimam-agent bootstrap --repair
```

This runs every install step again from the server's saved settings (`/etc/zimam/agent.json`). A step that is already done is skipped. It takes no other flags. It prints no setup link.

If a step fails, the command stops and prints a hint. Fix what it says, then run the command again. It resumes where it stopped. If it says "A panel restore didn't finish", it changed nothing: see [Clear a panel restore that didn't finish](#clear-a-panel-restore-that-didnt-finish). Examples of hints:

- The panel certificate step: DNS for the panel's domain doesn't point at this server, or port 80 isn't reachable from the internet.
- The Nginx step: Nginx rejected the configuration, so the previous files were put back. Run `nginx -t` to see why.
- The units step: systemd rejected Zimam's units. Run `systemd-analyze verify /etc/systemd/system/zimam-*.{service,timer}` to see why.

### Roll back to the previous release

```bash
sudo zimam-agent rollback
```

It goes back one step, to the release the last upgrade replaced, and only within the same minor release. It takes no arguments. On success it prints `Zimam <version> is installed (was <version>).` See [Upgrades](upgrades.md) for the rules.

### Restore the panel's database by hand

Use the panel's own **Restore the panel** when the panel opens: see [Backups](backups.md#restore-the-panel). It checks the copy, keeps the old database, takes sites and services from the server and puts everything back if a step fails. Do it by hand only when the panel doesn't open, and only on the server that made the backup. By hand, the panel is not brought in line with the server.

**Why another install's database won't open.** The panel seals some values in its database, such as the admin's authenticator secret, notification channels and repository tokens, with its own key (`APP_KEY` in `/home/zimam/panel/shared/.env`). No backup holds that key or the file. A database from another install, or from a server you rebuilt, can't be opened with this panel's key, so Zimam refuses it and there is no way around that. The same goes for a backup made before 2FA was set up: nothing in it proves it came from this panel. On a new server, install Zimam and set up your sites again.

**Never copy the live database file alone.** The panel keeps the database in WAL mode, so recent writes can sit in `database.sqlite-wal`, and a copy of `database.sqlite` alone misses them. To keep a copy of the live database, make a consistent one with the panel's own command (the target must not exist yet): `cd / && sudo -u zimam /usr/bin/php<panel_php> /home/zimam/panel/current/artisan zimam:snapshot-db /home/zimam/panel/shared/restore/<new name>.sqlite`. To move the database, move the three files together. The steps below do that.

1. Find the backup. The run records are in `/var/lib/zimam/backups/<plan>/runs/` and `/var/lib/zimam/backups/plans.json` names each plan's destination. Take the newest `<backup>` whose record lists a `panel` part. If its manifest isn't on the destination, its files were deleted: take the one before it. Open a root shell with `sudo -i`, then:

   ```bash
   cat /var/lib/zimam/backups/<plan>/runs/<backup>.json
   RCLONE="/usr/local/lib/zimam/rclone/rclone-1.76.0 --config /etc/zimam/backup/rclone.conf"
   $RCLONE cat <destination>:<plan>/<backup>/manifest.json
   ```

   The run record lists each part's `bytes` and `sha256` as this server uploaded it. The manifest on the destination names the `agent_version` that made the backup. Don't go on if `agent_version` is newer than `zimam-agent version`: upgrade first. The rclone file's version is in [Paths](../reference/paths.md); use the one you have.
2. Download the part and check it against the run record. The part is compressed, and rclone decrypts it with the destination's keys, which this server holds:

   ```bash
   install -d -m 0700 /root/panel-restore && cd /root/panel-restore
   $RCLONE cat <destination>:<plan>/<backup>/panel.tar.gz > panel.tar.gz
   sha256sum panel.tar.gz
   tar -tzf panel.tar.gz
   ```

   The hash must equal the `sha256` of the `panel` part in the run record. Don't compare it with the manifest: someone who can write to the destination can change both the part and the manifest. If the hash differs, stop. The archive lists folders and one `.sqlite` file, and nothing else. If it lists more, stop.
3. Put the database in the panel's restore folder, as `by-hand.sqlite`, owned by zimam:

   ```bash
   install -d -o zimam -g zimam -m 0700 /home/zimam/panel/shared/restore
   tar -xzf panel.tar.gz --wildcards '*.sqlite' -O > by-hand.sqlite
   install -o zimam -g zimam -m 0600 by-hand.sqlite /home/zimam/panel/shared/restore/by-hand.sqlite
   rm -r /root/panel-restore
   ```
4. Check that this panel can open it, then bring it up to this release's tables and empty its queue, cache and sessions. The PHP version is the `panel_php` value in `/etc/zimam/agent.json`:

   ```bash
   cd / && sudo -u zimam /usr/bin/php<panel_php> /home/zimam/panel/current/artisan zimam:check-restore /home/zimam/panel/shared/restore/by-hand.sqlite
   cd / && sudo -u zimam /usr/bin/php<panel_php> /home/zimam/panel/current/artisan zimam:prepare-restore /home/zimam/panel/shared/restore/by-hand.sqlite
   ```

   The first prints `Accepted.` or a line that names the refusal: `zimam.panel_restore.foreign` (another install's database, or one that isn't the panel's), `.no_2fa`, `.no_admin` or `.corrupt`. Don't go on after a refusal. The second prints `Prepared.`. It may leave `by-hand.sqlite-wal` and `by-hand.sqlite-shm` beside the file.
5. Swap it in. Follow steps 4 to 8 of [Clear a panel restore that didn't finish](#clear-a-panel-restore-that-didnt-finish), with `restore/by-hand.sqlite` as the chosen file. Step 5 there moves the live database aside, with its `-wal` and `-shm` files, as `restore/before-<time>.sqlite`: that is your copy of the database from before. Step 6 moves `by-hand.sqlite`, and any `-wal` or `-shm` beside it, in its place. Skip steps 1 to 3 there: they are for a restore that is pending, and none is. The maintenance timer that step 8 starts is already running, so that start changes nothing.
6. Log in with the password and the 2FA code you had at the time of the backup. If you can't, run `sudo zimam-agent panel setup-link`.

The panel now shows the sites, databases and services of the backup's day. The server did not change, and the panel doesn't read it. Each site's webhook secret, deploy URL and password users are the backup's too, and so are the connected GitHub accounts: if you replaced or removed one after the backup, do it again. When the panel works again and the **Backups** page lists that backup, press **Restore the panel** on it once more: the panel then takes everything from the server, and **Undo restore** works.

### Clear a panel restore that didn't finish

While `/var/lib/zimam/panel-restore.json` says `"outcome": "pending"`, a restore of the panel's database was cut short. The agent puts the database from before back when it starts and in maintenance. Until then it refuses upgrades, rollbacks and `zimam-agent bootstrap`, also with `--repair`, with "A panel restore didn't finish", and other panel restores with "The last panel restore was cut short". If the message stays, fix it by hand:

1. Read the record: `sudo cat /var/lib/zimam/panel-restore.json`. `kept` is the database from before the restore, `source` the one it was putting in place, and `aside` the databases moved aside.
2. See which files exist: `sudo ls -l /home/zimam/panel/shared/database.sqlite* /home/zimam/panel/shared/restore/`. The live database is `database.sqlite`. The others are in `restore/`. Choose the file that must go live.
3. Edit the record and set `"outcome": "failed"`. Do this before you touch any file: the agent moves files only for a pending record, when it starts and in maintenance, so it then leaves them to you. Also stop maintenance until you are done: `sudo systemctl stop zimam-maintenance.timer`.
4. Stop the panel's queue and scheduler, take the panel down, and let the requests still running finish. The PHP version is the `panel_php` value in `/etc/zimam/agent.json`:

   ```bash
   sudo systemctl stop zimam-panel-scheduler.timer zimam-panel-scheduler.service zimam-panel-queue.service
   cd / && sudo -u zimam /usr/bin/php<panel_php> /home/zimam/panel/current/artisan down
   sudo systemctl reload php<panel_php>-fpm
   sleep 15
   ```

   The reload gives each request that is still running up to 10 seconds, then stops it. A request still running when you move the database could write into the old file and delete the new one's `-wal` file.

5. Move the live database aside, with its `-wal` and `-shm` files, under a new name in `restore/`. This step is required: never move a file onto `database.sqlite`, and never leave its `-wal` or `-shm` behind, because SQLite would apply them to the new file and damage it. `mv -n` refuses to replace a file:

   ```bash
   cd /home/zimam/panel/shared
   n=before-$(date -u +%Y%m%dT%H%M%SZ).sqlite
   for f in database.sqlite database.sqlite-wal database.sqlite-shm; do
     [ -e "$f" ] && sudo -u zimam mv -n "$f" "restore/$n${f#database.sqlite}"
   done
   ls database.sqlite*
   ```

   `ls` must find no file. If one is still there, a file with the new name existed: wait one second and run the whole block again, which sets `$n` to a new name.
6. Move the chosen file in place, with its `-wal` and `-shm` files if it has any, and check its mode and owner:

   ```bash
   sudo -u zimam mv -n restore/<chosen> database.sqlite
   sudo -u zimam chmod 0600 database.sqlite
   ls -l database.sqlite
   ```

   `ls -l` must show `-rw------- zimam zimam`. For a `restore/<chosen>-wal` or `-shm` file, move it to `database.sqlite-wal` or `database.sqlite-shm` the same way.
7. While the panel is still down, disconnect the [AI tools](ai-access.md). Do this if AI access was ever turned on: without it, a tool that you disconnected later than the chosen database is connected again. It does no harm otherwise, except that it can ask you to check a site's code once. In the same shell as step 5, so that `$n` still holds that name:

   ```bash
   cd / && sudo -u zimam /usr/bin/php<panel_php> /home/zimam/panel/current/artisan zimam:after-restore --by-hand --kept=$n
   ```

   It prints `Every AI tool is disconnected.` Don't go on to step 8 until you see that line. It also turns **Connect private repositories without asking** off. AI access itself stays on or off as in the chosen database. The connected GitHub accounts also stay as in the chosen database: if you disconnected one later than that, disconnect it again on the **GitHub** page. The command also marks, for you to check, code that an AI tool may have chosen, by comparing with the database from step 5. If that file can't be read or step 5 found no database to move, it marks every site's repository.

   If it prints `The kept file is not valid.`, `$n` is empty, for example in a new shell, and nothing was disconnected. Find the name from step 5, the newest `before-<time>.sqlite`, with `sudo ls /home/zimam/panel/shared/restore/`. Set it again with `n=before-<time>.sqlite` and run the command again. If it prints anything else, the line says what failed: fix that and run the command again.
8. Bring the panel up, start its queue and scheduler, reload its PHP, and start maintenance again:

   ```bash
   cd / && sudo -u zimam /usr/bin/php<panel_php> /home/zimam/panel/current/artisan up
   sudo systemctl start zimam-panel-scheduler.timer zimam-panel-queue.service
   sudo systemctl reload php<panel_php>-fpm
   sudo systemctl start zimam-maintenance.timer
   ```

The files you moved aside stay in `restore/` until the next panel restore succeeds, which removes them.

### After you are back in

1. Open the link `sudo zimam-agent panel setup-link` printed.
2. On **Reset access**, set a new email and a new password (at least 12 characters), then press **Reset access**.
3. Set up two-factor authentication again when the panel asks.
4. If you cleared the allowlist, add your addresses again under **Settings**. If the server runs 0.8.0, include `127.0.0.1`.

Resetting access sets a new email and password, signs out every session, removes the old 2FA secret and recovery codes, and asks for two-factor authentication again. It also disconnects every [AI tool](ai-access.md) and ends their open requests. Only printing a setup link changes none of this.

For a guarded change that is still waiting, the panel shows a dialog with **Keep** and **Revert now**. If you can reach the panel, use that instead of the command. See [Server security](server-security.md).

## What Zimam changes on the server

- **Setup link.** A new one-time token in the panel's database. Every unused token is replaced. Only a link to the panel's own domain is printed. With `--clear-ip-allowlist`, the panel's allowlist is emptied first.
- **Audit log.** Every command on this page except the manual `artisan` runs records an entry in `/var/log/zimam/audit.log` as `cli:root`. `bootstrap --repair` records one for each step it runs, and none for a step that is already done. A setup-link entry names the flag and the outcome, never the link.
- **Revert.** The old UFW rules files, the old SSH drop-in or the old web rules go back, and the record in `/var/lib/zimam/changes` is deleted.
- **Repair.** The steps, in order, are: the agent config, directories, automatic updates, the sury repository, PHP, Nginx, the panel release, the release record, the panel's site, the panel's certificate, Zimam's systemd units, the log policy, the site templates, the owner of the PHP-FPM sockets and fail2ban's jails. On a repair of a finished install, the automatic updates step does nothing (it applies to new installs only), and the setup link is skipped. A first install that failed before the panel was installed counts as a new install when you run it again, so the step turns automatic updates on. It also re-renders any site whose template is older than the last security fix. A site whose new files fail their test, or whose job is still running, keeps its old files: the repair still succeeds, and the step's audit entry says `error:internal` and names the site. If a site's PHP-FPM socket still belongs to the site's user, that PHP version's PHP-FPM is restarted once. The fail2ban step brings the jails up to date and keeps your settings. If the new jails fail their test, the old ones stay, the repair still succeeds, and the step's audit entry says `error:internal`. A repair also brings the systemd units of your backup plans up to date. An upgrade runs this command with the new agent. The panel's domain comes from the settings and can't change.
- **Rollback.** The kept agent binary and the kept panel release come back, then that release's repair and health check run. See [Upgrades](upgrades.md).

## Limits and defaults

- A setup link is valid for 60 minutes.
- Resetting access needs a password of at least 12 characters.
- Every command here needs root. Without it, `upgrade`, `rollback` and `bootstrap` print `must run as root`.
- `bootstrap --repair` takes no other flag.
- `change revert` takes one argument, a ULID.
- `panel setup-link` takes only `--clear-ip-allowlist`.

## What to do when it fails

**You can't open the panel at all.** If the panel's own web page doesn't answer, run `sudo zimam-agent bootstrap --repair`. To check the agent and the panel's services, see [Troubleshooting](troubleshooting.md#the-panel-says-it-cant-reach-the-agent).

**`panel setup-link` says the panel doesn't answer over HTTPS.** Read the reason after the message. Run `sudo zimam-agent bootstrap --repair` first. If the panel's certificate step fails, check that the panel's domain points at this server and that port 80 is open. If the panel runs 0.8.0 and has an IP allowlist without `127.0.0.1`, use the manual command under [Get a new setup link](#get-a-new-setup-link).

**The setup link opens a 404.** It has expired, was used already, or a newer link replaced it. Run the command again.

**The setup link opens, but the panel says "An admin account already exists. Reload this page to reset its access instead."** Reload the page. The link then resets the admin.

**You locked yourself out with the firewall or SSH.** Wait for the countdown to end, or run `sudo zimam-agent change revert <id>`.

**An upgrade went wrong.** Run `sudo zimam-agent rollback`. If rollback isn't possible, you can't install an older release, because a server never moves below the newest release it has run. Run `sudo zimam-agent bootstrap --repair`, or upgrade to a newer release. See [Upgrades](upgrades.md).

**`zimam-agent` says "unknown subcommand".** Check the spelling against the list in [Command line](../reference/cli.md).

Last checked against v1.1.2.
