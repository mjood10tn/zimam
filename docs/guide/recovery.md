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
- If the revert fails, the record stays, and the next maintenance run (every 15 minutes) tries again.
- The command takes exactly one argument. A wrong id prints `usage: zimam-agent change revert <id>` and exits with 2.

### Repair an install

```bash
sudo zimam-agent bootstrap --repair
```

This runs every install step again from the server's saved settings (`/etc/zimam/agent.json`). A step that is already done is skipped. It takes no other flags. It prints no setup link.

If a step fails, the command stops and prints a hint. Fix what it says, then run the command again. It resumes where it stopped. Examples of hints:

- The panel certificate step: DNS for the panel's domain doesn't point at this server, or port 80 isn't reachable from the internet.
- The Nginx step: Nginx rejected the configuration, so the previous files were put back. Run `nginx -t` to see why.
- The units step: systemd rejected Zimam's units. Run `systemd-analyze verify /etc/systemd/system/zimam-*` to see why.

### Roll back to the previous release

```bash
sudo zimam-agent rollback
```

It goes back one step, to the release the last upgrade replaced, and only within the same minor release. It takes no arguments. On success it prints `Zimam <version> is installed (was <version>).` See [Upgrades](upgrades.md) for the rules.

### Clear a panel restore that didn't finish

While `/var/lib/zimam/panel-restore.json` says `"outcome": "pending"`, a restore of the panel's database was cut short. The agent puts the database from before back when it starts and in maintenance. Until then it refuses upgrades, rollbacks and other panel restores with "A panel restore didn't finish". If that message stays, fix it by hand:

1. Read the record: `sudo cat /var/lib/zimam/panel-restore.json`. `kept` is the database from before the restore, `source` the one it was putting in place, and `aside` the databases moved aside.
2. See which files exist: `sudo ls -l /home/zimam/panel/shared/database.sqlite* /home/zimam/panel/shared/restore/`. The live database is `database.sqlite`. The others are in `restore/`. Choose the file that must go live.
3. Edit the record and set `"outcome": "failed"`. Do this before you touch any file: the agent moves files only for a pending record, when it starts and in maintenance, so it then leaves them to you. Also stop maintenance until you are done: `sudo systemctl stop zimam-maintenance.timer`.
4. Stop the panel's queue and scheduler, and take the panel down. The PHP version is the `panel_php` value in `/etc/zimam/agent.json`:

   ```bash
   sudo systemctl stop zimam-panel-scheduler.timer zimam-panel-scheduler.service zimam-panel-queue.service
   cd / && sudo -u zimam /usr/bin/php<panel_php> /home/zimam/panel/current/artisan down
   ```

5. Move the live database aside, with its `-wal` and `-shm` files, under a new name in `restore/`. This step is required: never move a file onto `database.sqlite`, and never leave its `-wal` or `-shm` behind, because SQLite would apply them to the new file and damage it. `mv -n` refuses to replace a file:

   ```bash
   cd /home/zimam/panel/shared
   n=before-$(date -u +%Y%m%dT%H%M%SZ).sqlite
   for f in database.sqlite database.sqlite-wal database.sqlite-shm; do
     [ -e "$f" ] && sudo -u zimam mv -n "$f" "restore/$n${f#database.sqlite}"
   done
   ls database.sqlite*
   ```

   `ls` must find no file. If one is still there, a file with the new name existed: wait one second and run the loop again.
6. Move the chosen file in place, with its `-wal` and `-shm` files if it has any, and check its mode and owner:

   ```bash
   sudo -u zimam mv -n restore/<chosen> database.sqlite
   sudo -u zimam chmod 0600 database.sqlite
   ls -l database.sqlite
   ```

   `ls -l` must show `-rw------- zimam zimam`. For a `restore/<chosen>-wal` or `-shm` file, move it to `database.sqlite-wal` or `database.sqlite-shm` the same way.
7. Bring the panel up, start its queue and scheduler, reload its PHP, and start maintenance again:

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

Resetting access sets a new email and password, signs out every session, removes the old 2FA secret and recovery codes, and asks for two-factor authentication again.

For a guarded change that is still waiting, the panel shows a dialog with **Keep** and **Revert now**. If you can reach the panel, use that instead of the command. See [Server security](server-security.md).

## What Zimam changes on the server

- **Setup link.** A new one-time token in the panel's database. Every unused token is replaced. Only a link to the panel's own domain is printed. With `--clear-ip-allowlist`, the panel's allowlist is emptied first.
- **Audit log.** Every command on this page except the manual `artisan` run records an entry in `/var/log/zimam/audit.log` as `cli:root`. `bootstrap --repair` records one for each step it runs, and none for a step that is already done. A setup-link entry names the flag and the outcome, never the link.
- **Revert.** The old UFW rules files, the old SSH drop-in or the old web rules go back, and the record in `/var/lib/zimam/changes` is deleted.
- **Repair.** The steps, in order, are: the agent config, directories, automatic updates, the sury repository, PHP, Nginx, the panel release, the release record, the panel's site, the panel's certificate, Zimam's systemd units, the log policy and the site templates. On a repair of a finished install, the automatic updates step does nothing (it applies to new installs only), and the setup link is skipped. A first install that failed before the panel was installed counts as a new install when you run it again, so the step turns automatic updates on. It also re-renders any site whose template is older than the last security fix. A site whose new files fail their test keeps its old files: the repair still succeeds, and the step's audit entry says `error:internal` and names the site. An upgrade runs this command with the new agent. The panel's domain comes from the settings and can't change.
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

Last checked against v0.8.2.
