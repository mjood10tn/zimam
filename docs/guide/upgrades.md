# Upgrades

## What it does

Zimam upgrades itself to a newer signed release without you reinstalling the server. Your sites keep serving while it works.

You can upgrade in four ways:

- from the panel's **Updates** page;
- automatically, for patch releases only, inside a window you set;
- over SSH with `zimam-agent upgrade <version>`;
- by running the installer again.

The Updates page, automatic patches and `zimam-agent upgrade` check the release against every rule in [Rules the agent enforces](#rules-the-agent-enforces) before they install anything. An installer re-run checks less, and later: see [Re-run the installer](#re-run-the-installer).

This page is about Zimam's own upgrades. For Ubuntu's packages, see [Server security](server-security.md).

## Panel steps

### Check for a new release

1. Open **Updates**. It shows **Zimam <version> is installed.**, and either **No newer release is out.** or the list under **Available releases**, each with **Release notes**. Before the first check it says **Not checked yet.**
2. Press **Check now** to look for new releases at once. The server also checks once a day.
3. If the last check failed, the page shows **The last check failed:** and the reason. The list you see is then the last one that was verified.

When a newer release is out, the **Dashboard** shows the warning **Zimam <version> is available** with the button **Open Updates**.

### Upgrade

1. Read the release notes.
2. Press **Upgrade**, pick the **Version** and confirm with your password. Only releases newer than the installed one are offered.
3. The page shows **Moving to <version>**. The agent and the panel restart. The page says **The panel is restarting. This page reloads when it answers again.**
4. At the end it shows **Zimam <version> is installed**. If a check after the swap failed, it shows **The move to <version> failed; the previous version is back**.

Only one upgrade or rollback runs at a time. None starts while a [panel restore](backups.md#restore-the-panel) runs, or after one that didn't finish.

### Roll back

Under **Previous release**, the page names the release the last upgrade kept. **Roll back to <version>** appears there only when a rollback is possible. It needs your password. It takes the server back to the release the last upgrade replaced. See [Roll back one step](#roll-back-one-step).

### Automatic patch updates

Under **Automatic patch updates**:

1. Turn on **Apply patch releases automatically**.
2. Set **Window starts at** (HH:MM, in the server's time zone) and **Window length** (hours).
3. Press **Save**.

Once a day, inside the window, the server upgrades itself to the newest patch of the installed minor release, such as 0.7.1 to 0.7.2. It never moves to a new minor release by itself. The setting is off by default.

### Choose the release channel

From v1.0.0, the page says under **Release channel** which releases this server is offered. A server is offered stable releases only, until you choose otherwise.

1. Press **Change channel**.
2. Pick **Stable releases** or **Pre-releases too**, and press **Save**. The server checks that channel at once.

A pre-release, such as 1.0.0-rc.1, is a release candidate for testing. It can have bugs, so don't use it on a server that matters. See [Pre-releases](../reference/policy.md#pre-releases).

- An upgrade only moves forward. If you go back to stable releases while a pre-release is installed, the server stays on it until a newer stable release is out.
- Automatic patches never move a stable release to a pre-release. With **Pre-releases too** and a release candidate installed, they do install the next candidate of the same release.
- v0.9.2 and older can't choose a channel, and are never offered a pre-release. To test one, [re-run the installer](#re-run-the-installer) with `--version 1.0.0-rc.1`.

### History

**History** lists the last 10 upgrades and rollbacks with the version change, how it started (**from the panel**, **automatic patch** or **outside the panel**) and the result (**Running**, **Done** or **Failed**).

**outside the panel** is an upgrade or a rollback you ran over SSH with `zimam-agent upgrade` or `zimam-agent rollback`, or an upgrade you made by running the installer again.

- **Over SSH**, from v1.1.2: the panel lists each run within about five minutes of its end, also one that failed, with the reason. A run that was cut short, for example because the SSH connection dropped, is listed as failed once the agent has checked it, at the latest in its next maintenance run. A run refused for its version, such as a release that is already installed, is listed as failed. A run refused because of an unfinished panel restore isn't listed, and neither is a rollback when no earlier release is kept. The server keeps its last 10 runs for the panel.
- **With the installer**, or over SSH from a release older than v1.1.2: the panel lists the upgrade about half an hour later, once it can no longer be swapped back, and the time shown is when it was listed. It isn't listed if it failed, if another upgrade or a rollback follows before the panel lists it, or if the newest row, other than a failed run over SSH, already names the same release.

A [channel](notifications.md#events) with **Automatic patches** ticked is told when an automatic patch goes in.

After you [restore the panel](backups.md#restore-the-panel) from a backup made before the last upgrade, that upgrade is listed again. An automatic patch is still listed as **automatic patch**, and the channel can be told a second time. Any other upgrade is listed as **outside the panel**.

## What Zimam changes on the server

### One upgrade, step by step

An upgrade does what an installer repair run does, without SSH. The steps are:

1. **verify.** Checks that the server isn't in the middle of another upgrade and that no panel restore is unfinished, and applies the rules under [Rules the agent enforces](#rules-the-agent-enforces).
2. **download.** Downloads the release's files into `/var/lib/zimam/downloads/<version>`.
3. **stage-panel.** Unpacks the new panel next to the live one, in `/home/zimam/panel/releases/<version>`, and runs its database migrations. A migration that runs too long is stopped before anything is swapped.
4. **stage-agent.** Puts the new agent beside the running one as `/usr/local/sbin/zimam-agent.new` and keeps a copy of the running agent in `/usr/local/lib/zimam/agent/`.
5. **swap.** Writes the swap into `/var/lib/zimam/release.json` first, then replaces the agent binary, repoints `/home/zimam/panel/current` to the new release, and restarts the agent and the panel.
6. **repair.** Runs the new agent's `zimam-agent bootstrap --repair`. Units, templates and the log policy converge to the new release.
7. **health.** The new agent must answer `agent.version` with the new version, the panel must answer `GET /up` with 200 over HTTPS (or HTTP before it has a certificate), and a maintenance run must succeed. A problem in a site's own log folders is only logged there, so it doesn't fail the run. The health check asks `GET /up` from the server itself, and the panel's IP allowlist lets that one request through, so an allowlist without `127.0.0.1` does not fail it.
8. **record.** The new release becomes the installed one. The old one is kept, with its agent binary, and no older one. You can roll back to it only if it is from the same minor release. If an older binary can't be deleted, the upgrade still succeeds and its log names the file.

A failure in verify, download or stage-panel changes nothing that is live. A failure from stage-agent on swaps the agent and the panel back to the installed release and restarts it. That includes a `release.json` that can't be written in the record step, for example because the disk is full. It also includes an upgrade that is stopped or runs out of time: the steps end two minutes before the job's limit, which leaves time to swap back, and a stopped job gets 150 seconds to do it.

If the server crashes during the swap, or the swap back fails too, `release.json` still says a swap was pending. The agent puts the installed release back when it starts, and when the maintenance run starts.

The state files are:

| File | Holds |
| --- | --- |
| `/var/lib/zimam/release.json` | The installed release, the one kept for a rollback, and the floor. |
| `/var/lib/zimam/channel.json` | The last verified release channel, when it was fetched, and the last failure. |
| `/var/lib/zimam/auto-patch.json` | The window of the last automatic patch, and its result. |

`/etc/zimam/agent.json` holds the release channel as `channel`, only while the server is offered pre-releases.

### Automatic patches

The maintenance run (every 15 minutes) does this:

- It settles the last automatic patch. If that patch failed, Zimam turns automatic patches off and logs why.
- Inside the window, once per window, it refreshes the channel and starts an upgrade to the newest patch of the installed minor. The upgrade runs as a normal `zimam.upgrade` job, audited as `cli:root`.
- Outside the window, it refreshes the channel once a day.

A window may run past midnight. A busy server or a failed channel refresh leaves the window unused, so the next run inside it tries again.

### `zimam-agent upgrade`

Run it as root:

```bash
sudo zimam-agent upgrade 1.1.3
```

It takes one argument, a version such as `1.1.3` with no `v`. It prints its progress to standard error and, when it finishes, `Zimam <version> is installed (was <version>).` It is audited as `cli:root`. See [Command line](../reference/cli.md).

### Roll back one step

Roll back from the panel (**Roll back to <version>**) or over SSH:

```bash
sudo zimam-agent rollback
```

A rollback takes the agent and the panel back to the release the last upgrade replaced. It uses the kept agent binary and the kept panel release, then runs that release's `bootstrap --repair` and the same health check.

- **One step only.** After a rollback, the kept copies are deleted, so there is nothing to roll back to.
- **Within a minor release only.** The panel's database stays as it is. A kept release from an older minor can't run on the migrated database, so the rollback isn't offered. The page then says the release is kept but from an older minor release.
- A rollback is refused while an upgrade was interrupted or a panel restore is unfinished, when no earlier release is kept, and when the kept agent or panel release is missing.
- The floor stays where it was. A rollback is the one way to go below it. After it, the next upgrade may go to the floor release or newer.
- A failure after the swap puts the newer release back, also when the rollback is stopped or runs out of time.
- While v0.9.1 or older runs again after a rollback or a failed upgrade, a site that you create or whose settings you change has no log for fail2ban to read. Wrong passwords on that site's password protection then don't count towards a ban. The next upgrade puts that right.

### Re-run the installer

You can run the install command again, with the same `--panel-domain` as before. See [Run the installer](install.md#run-the-installer). It repairs what is missing and installs the release it downloads, which is the latest unless you name one with `--version <x.y.z>`.

From v0.8.0, before it installs any package, the installer checks the manifest's signature and expiry, the agent's SHA-256 and the floor, and prints the release it verified. It checks the floor again right before it replaces the agent. The installer of v0.7.2 and older makes these checks right before it replaces the agent, after its packages, and prints no such line. It does not check the signed channel, and it accepts the version that is already installed, so a repair works. It checks `min_upgrade_from` later, in the `panel-release` step, after the agent binary has been replaced.

- The installer never moves a server to an older release than the newest one it has run. It stops and says why.
- It keeps your sites and settings. The panel's domain can't change.
- From v0.9.1, it waits while a [panel restore](backups.md#restore-the-panel) runs, before it replaces the agent. From v1.1.2, it refuses to run after one that didn't finish: it checks before it changes anything, and again right before it replaces the agent. The agent puts the previous database back by itself within minutes. Run the installer again then. If it keeps refusing, see [Clear a panel restore that didn't finish](recovery.md#clear-a-panel-restore-that-didnt-finish).
- When it installs a newer release, it doesn't keep a copy of the old agent, so you can't roll back after it. Use the **Updates** page or `zimam-agent upgrade` if you want that option.

### v0.6 servers

Releases up to v0.6.0 have no Updates page, no `upgrade` subcommand and no release record, so they can't upgrade themselves. To move a v0.6 server to the latest release, run the latest installer again, with the same `--panel-domain`. See [Run the installer](install.md#run-the-installer).

A server from before v0.7.0 has no `release.json`. The installer starts a record for it with the release it installs, so there is no `min_upgrade_from` to compare with. Later upgrades work from the panel.

The upgrade re-renders every site's config files, because the site templates changed for security in v0.7.0:

- PHP only runs for files that exist and end in `.php`.
- PHP-FPM pool sockets are owned by root. A site's own cron jobs and workers can no longer talk FastCGI to the pool. Use the PHP CLI instead.
- HSTS and the password-protection login are served over HTTPS only. A password-protected site with a certificate also redirects HTTP to HTTPS.
- A site's `security.conf` is `0640` with owner `root` and group `www-data`.

A site whose new files fail their test keeps its old files and tries again at the next repair. So does a site with a job that is still running, such as a long deploy: the upgrade does the other sites first, tries that one once more, and then goes on. The audit entry of the `site-templates` step then starts with `error:internal` and names the site, although the upgrade itself succeeds. To finish it, run `sudo zimam-agent bootstrap --repair` when the job is done.

v0.9.2 re-renders every site's config files again: each site gets a log of its own for wrong passwords, which fail2ban reads. The repair also brings fail2ban's jails up to date and keeps your settings. If the new jails fail their test, the old ones are put back and run, and the upgrade goes on. The audit entry of the `fail2ban` step then starts with `error:internal`, and the maintenance run (every 15 minutes) tries again. Until it succeeds, the old jails do the counting, and wrong passwords on a site that you create meanwhile are not counted. The old jails also stay if `zimam.local` was edited by hand and can't be read back: then [save the fail2ban settings](server-security.md#fail2ban) once.

From v0.9.2, the repair also restarts a PHP version's PHP-FPM once if one of its site sockets still belongs to a site's user, because a reload doesn't change that. PHP requests that are running at that moment on that version fail.

### v1.1.0

v1.1.0 adds tables and columns to the panel's database and changes nothing in site files. There is no rollback from 1.1 to 1.0, because a rollback stays [within a minor release](#roll-back-one-step).

If you changed a backup plan's destination before this upgrade, the panel shows the new one, but the plan still sends to the old one until you save it again:

1. Restore what you need from the plan's backups. The ones made so far stay at the old destination, and the panel can't restore them while the plan uses the new one. After a while it stops listing them. To restore one later, see [Change a plan's destination](backups.md#change-a-plans-destination).
2. Open **Backups** and, under **Plans**, press **Edit** on that plan. Enter your **Current password** and press **Save plan**. You don't need to change a field.
3. Press **Run now**, and check that the backup is at the new destination.

### v1.1.1

v1.1.1 is a security release. It updates Livewire, a library the panel is built on, and changes nothing in the panel's database or in site files.

- **Don't roll back to 1.1.0.** The rollback is offered, but it brings the old Livewire back.
- **A 1.0 server doesn't get it by itself.** Automatic patches stay within the installed minor release, so upgrade a 1.0 server by hand.
- **Automatic patches** is a new event for [notifications](notifications.md#events). Tick it on the channels that should tell you when Zimam has updated itself.
- Backup records that an older release already deleted don't come back, so the panel can't be restored from those backups. See [Backups](backups.md#restore-the-panel).

### v1.1.2

v1.1.2 only fixes faults. It changes nothing in the panel's database or in site files, and you can roll back to 1.1.1.

- The upgrade to it is still run by the old agent, so one you start over SSH is listed about half an hour later, as before.
- A rollback over SSH to 1.1.1 is listed only once the server is on v1.1.2 or later again, because 1.1.1 doesn't know about these runs.

### v1.1.3

v1.1.3 only fixes faults, most of them in the firewall. It changes nothing in the panel's database or in site files, and you can roll back to 1.1.2.

- With **Open 80 and 443 only to Cloudflare** on, your own plain UFW rule for `80/tcp` or `443/tcp` is no longer removed when Cloudflare's ranges change. The security check **Cloudflare ranges up to date** warns of it, because it keeps the port open to everyone. See [Cloudflare](cloudflare.md#limits-and-defaults).
- A new firewall rule that an earlier UFW rule leaves without effect is refused. Rules already saved stay. See [Server security](server-security.md#what-to-do-when-it-fails).

### v1.2.0

v1.2.0 adds the [GitHub connection](github.md). It adds tables and columns to the panel's database. Your existing sites keep their deploy key and webhook, and nothing changes for them until you [move one](github.md#move-a-live-site-from-a-deploy-key).

- There is no rollback from 1.2 to 1.1, because a rollback stays [within a minor release](#roll-back-one-step).
- Automatic patches don't take a 1.1 server to 1.2: upgrade it by hand.
- If a deploy or connect says **Finish the Zimam upgrade first.**, the agent is still older than the panel. Check the **Updates** page.

## Limits and defaults

| Setting | Value |
| --- | --- |
| Automatic patches | Off by default. |
| Window start | 03:00 (HH:MM, 00:00 to 23:59) in the server's time zone. |
| Window length | 2 hours by default, 1 to 12 hours. |
| Patches per window | At most one, and one a day. |
| Release check | Once a day, or when you press **Check now**. |
| Release channel | Stable releases only. |
| Upgrade job time limit | 1800 seconds (30 minutes). |
| Rollback job time limit | 900 seconds (15 minutes). |
| Panel migrations | Stopped after 15 minutes. |
| Health check wait | 90 seconds. |
| Panel tarball | At most 256 MiB. |
| Manifest, channel and signature | At most 1 MiB each. |
| Rollback | One step, within the minor release. |
| History on the page | The last 10 upgrades and rollbacks. |

### Rules the agent enforces

The Updates page, automatic patches and `zimam-agent upgrade` apply all of these. An installer re-run applies only some (see [Re-run the installer](#re-run-the-installer)).

- The release must be newer than the installed one. An upgrade only moves forward.
- The release must be listed in the signed release channel, and its manifest must be signed by a release key the agent carries. Every file must match its SHA-256 in the signed manifest. See [Verify the install](../security/verify-install.md) and [Release signing keys](../security/keys.md).
- The release must not be older than the floor, the newest release the server has run.
- No [panel restore](backups.md#restore-the-panel) may be unfinished. While one is running, `zimam-agent upgrade` waits for it, and so does `zimam-agent rollback`.
- The installed release must meet the manifest's `min_upgrade_from`, the oldest release that may upgrade straight to it. If it doesn't, the upgrade is refused with `release <version> needs <version> or newer installed first; this server runs <version>`. Upgrade in steps then, first to a release that meets the minimum. The release notes say what a release needs.
- The panel must answer `GET /up` from the server itself. Its IP allowlist lets that request through, so you don't need to add `127.0.0.1`.
- A development build of the agent carries no release keys and can't verify a release.

## What to do when it fails

**The page shows "The move to <version> failed; the previous version is back".** The server is back on the old release. Open the job under **Jobs** and read its log. The error names the step that failed, such as `upgrade step health: ...`. After an upgrade from v0.7.x, the page can show this although the upgrade worked. Wait a few minutes, then run `sudo cat /var/lib/zimam/release.json`. If `installed` names the release you upgraded to and there is no `pending`, the upgrade worked. If `pending` is there, it is still running or was interrupted, so don't start another one yet.

**"release <version> is already installed" or "is older than the installed".** Pick a newer release.

**"release <version> isn't in the signed channel".** Check the version number. The upgrade downloads the newest channel itself, so this release isn't in it. Pick a version that the **Updates** page offers.

**"release <version> is a pre-release, and this server follows stable releases".** Choose **Pre-releases too** first. See [Choose the release channel](#choose-the-release-channel).

**"an earlier upgrade to <version> was interrupted".** The agent puts the installed release back on its next start. Wait for it, or restart the agent, then try again.

**"A panel restore didn't finish; the agent puts the previous database back first."** An upgrade, a rollback, the installer and `zimam-agent bootstrap` all refuse to run then. The agent puts the database back when it starts and in its maintenance runs. Try again in a few minutes. If the message stays, see [Clear a panel restore that didn't finish](recovery.md#clear-a-panel-restore-that-didnt-finish).

**The signature of the channel isn't valid.** If the release key rotated, the message tells you to upgrade first to the release that introduced the new key: `sudo zimam-agent upgrade <version>`. Its release notes name it.

**An automatic patch failed.** Zimam undid it and turned automatic patches off. Fix the cause, then turn them on again.

**A rollback to 0.8.0 fails at the health step and the panel has an IP allowlist.** Release 0.8.0 checks the panel from `127.0.0.1` through the allowlist. Before you roll back to 0.8.0, add `127.0.0.1` under **Settings**, then roll back. Upgrades to 0.8.1 or later and rollbacks to 0.8.1 or later don't need it. See [Server security](server-security.md#panel-ip-allowlist).

**After a rollback to 0.8.1, a database you drop leaves its restore account behind.** From 0.8.2, a database restore keeps a locked MySQL account named `zimam_d_` and 24 hex digits while the database holds restored views, triggers, routines or events. Restored objects keep working after the rollback, but 0.8.1 does not know that account. If you drop such a database, the account stays, and creating a database with the same name is refused because of a grant that is not Zimam's. Drop the account as MySQL's root (`DROP USER`), or upgrade to 0.8.2 again and create a database with that name: 0.8.2 drops the account first. Deleting a site under 0.8.1 leaves these accounts behind too.

**Something looks wrong after an upgrade.** Run `sudo zimam-agent bootstrap --repair` to bring the server back in line with its settings. See [Recovery](recovery.md). If the problem started with the new release, roll back.

**You can't reach the panel after an upgrade.** Over SSH, run `sudo zimam-agent rollback`, or `sudo zimam-agent bootstrap --repair`. See [Recovery](recovery.md) and [Troubleshooting](troubleshooting.md).

Last checked against v1.1.3.
