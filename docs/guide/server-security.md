# Server security

## What it does

The **Server security** page holds the settings that decide who can reach your server:

- the firewall (UFW);
- SSH;
- fail2ban;
- Cloudflare mode (see [Cloudflare](cloudflare.md));
- operating system updates and reboots.

A change that could cut off your own access is a guarded change. Zimam applies it, then counts down. If you don't press **Keep** in time, the server puts the old settings back by itself. Firewall rules and SSH settings are guarded, and so is Cloudflare's origin restriction.

The **Security checks** page is separate. It runs checks on the server and on each site and shows what fails. See [Security checks](#security-checks).

Every change here asks for your password, except **Save automatic updates**, **Cancel reboot**, **Unban** and **Unban another address**.

## Panel steps

### Firewall

1. Open **Server security**, then the **Firewall** section.
2. Press **Add rule**. Fill in:
   - **Name**: your label for the rule.
   - **Action**: **Allow**, **Deny** or **Rate-limit**.
   - **Protocol**: `tcp` or `udp`.
   - **Port**, and **Up to port** if the rule covers a range.
   - **From**: one address or CIDR prefix per line. Leave it empty for anywhere.
3. Press **Apply rules** and confirm with your password.
4. A window titled **Keep the new firewall rules?** opens with a countdown (**Reverts by itself in**). Press **Keep** to keep the rules, or **Revert now** to undo them.

You can also use **Edit** and **Delete** on a rule. A delete is a guarded change too.

The table marks rules Zimam keeps for itself as **Kept by Zimam**. You can't edit them. Rules that Zimam didn't make appear under **Rules Zimam didn't make**. Zimam lists them and doesn't change them, with one exception: a plain rule that allows `80/tcp` or `443/tcp` from anywhere is replaced when you open these ports only to Cloudflare.

UFW uses the first rule that matches. Zimam puts a new deny rule first and adds new allow and limit rules at the end. So a rule of your own that covers the same port can come first and leave a Zimam allow or limit rule without effect. If you already made the same rule yourself, Zimam takes it over: it stays where it is and keeps its logging, but its comment becomes Zimam's. So a deny rule that Zimam takes over can also stay behind an earlier rule that lets the port in. Zimam refuses a new rule that one earlier rule leaves without effect: see [What to do when it fails](#what-to-do-when-it-fails). To see the order, run `sudo ufw status numbered` over SSH.

If UFW is off, the page says so, and no rule is in force. The installer turns UFW on unless you used `--skip-firewall`.

### SSH

1. Open the **SSH** section. It shows the settings `sshd` uses now, whichever file set them. The save applies every value the form shows.
   - If the server allows root login in a way Zimam doesn't offer, such as `yes`, **Root login** is empty and you must choose a setting. If you sign in as root with a password, make sure your key works first.
   - If Zimam can't read the settings, or an SSH change still waits for **Keep**, the section says so and shows the ones you last kept, or built-in defaults. Set every field to what your server really uses before you save, above all **Ports** and **Allow password login**.
   - If the section names files that hold SSH settings this form doesn't show, read those files before you save. They have a `Match` block, which applies only to some connections, or a port of your own for `ssh.socket`. See [Known issues](../known-issues.md#server-security-and-updates).
2. Change any of:
   - **Allow password login**: off means keys only. Make sure your key works first.
   - **Root login**: **Not allowed** or **With a key only**. `yes` is never offered.
   - **Ports**: up to 4, separated by commas.
   - **Tries per connection**.
   - **Seconds to sign in**.
3. Press **Save SSH settings** and confirm with your password.
4. Open a new SSH connection with the new settings. Press **Keep** only when it works. Zimam can't test an SSH login for you.

If you change the ports, connect on a new port before you press **Keep**. The firewall opens the new ports first. It closes the old ones only after you keep the change.

### fail2ban

1. Open the **fail2ban** section.
2. If fail2ban isn't installed, press **Install fail2ban**. Zimam installs it from Ubuntu's own archive and starts the jails.
3. For each jail, set **On**, **Failures before a ban**, **Within minutes** and **Ban for minutes**. The jails are:
   - **SSH** (`sshd`);
   - **Panel sign-in** (`zimam-panel`);
   - **Sites’ password protection** (`zimam-site-auth`).
4. Put your own address in **Never ban**, one address or CIDR prefix per line. The page shows your current address.
5. Press **Save fail2ban settings**.

The **Banned now** list shows the newest banned addresses of each jail, and how many there are in all when it doesn't show every one. Press **Unban** on a row to lift a ban. For an address that isn't in the list, press **Unban another address**, choose the jail and enter the address.

What each jail does:

- **SSH** bans an address on every TCP port except 80 and 443. So a ban holds for every port SSH listens on, also while a port change waits for **Keep**, and the panel stays open to lift it.
- **Panel sign-in** counts wrong passwords, wrong 2FA codes and bad setup links.
- **Sites’ password protection** counts wrong names and passwords on sites with password protection on. A visit without a password doesn't count, and neither does a 401 answer from the site's own app. The jail also runs while no site has password protection. Zimam adds a new site's log when it creates the site and drops a destroyed site's log, without restarting fail2ban or lifting any ban. Its regular maintenance run adds any log that was missed.

In [Cloudflare mode](cloudflare.md), no jail bans Cloudflare's own addresses.

### Panel IP allowlist

You can limit who can open the panel under **Settings**, in **Allow the panel only from these addresses**: one address or CIDR range per line. An empty list allows every address, and two-factor sign-in still applies. Changing the list asks for your password. A [panel restore](backups.md#restore-the-panel) brings back the list of the backup's day.

Zimam's own checks open the panel from the server itself. From 0.8.1, `GET /up` from the server itself always passes the list, so upgrades and `zimam-agent panel setup-link` work with any list. Rolling back to 0.8.0 still needs `127.0.0.1` in the list, because 0.8.0 checks through it. Hooks (`/hooks/...`) are open to every address. So are the addresses AI apps call, while [AI access](ai-access.md) is on. If the list locks you out, see [Recovery](recovery.md#get-a-new-setup-link).

### Updates

The **Updates** section is for operating system packages. Zimam's own upgrades are on a separate page. See [Upgrades](upgrades.md).

- **Install security updates automatically**: Ubuntu's own unattended upgrades, from its security archive only.
- **Reboot automatically when an update needs it**, with **Reboot at** (HH:MM in the server's time zone). Press **Save automatic updates**.
- **Install updates now**: choose **Security updates only** or **All updates**. A log follows the run, and **Past installs** keeps the result.
- **Reboot now**, **Schedule reboot** and **Cancel reboot**.

### Security checks

Open **Security checks** and press **Run checks now**. The checks also run every day at 03:30 UTC. The page opens with how many checks fail or warn. Those checks come first, each with what it found and a button to the page that fixes it, such as **Open the firewall rules** or **Open site**. Below them, **Sites** shows each site's HTTPS state, certificate expiry, protections and how many of its checks pass. **Server** folds away the server checks that pass.

The server checks are:

| Check | What it looks at |
| --- | --- |
| Firewall active | UFW is on. It lists Zimam's rules, other rules and the listening TCP ports. |
| SSH password login off | `sshd -T` says `passwordauthentication no`. |
| SSH root login restricted | `permitrootlogin` is `no`, `prohibit-password` or `without-password`. |
| fail2ban running | Warns when fail2ban is installed but not running. |
| Automatic security updates on | The setting is on and `apt-daily-upgrade.timer` is active. |
| Cloudflare ranges up to date | Only in Cloudflare mode. Warns after 14 days. While ports 80 and 443 are restricted to Cloudflare, it also warns when another UFW rule keeps them open to everyone, or when Zimam's rules for them don't match the ranges. |
| No security updates pending | Counted from the package lists. |
| No reboot required | Warns when installed updates need a reboot. |
| Stock www pools removed | No installed PHP version still has the stock `www` pool. |
| Agent socket permissions | See below. |

The agent socket check fails with a message such as `zimam-agent has members besides zimam: alice.` The group `zimam-agent` must hold only the user `zimam`. The socket must be `root:zimam-agent` with mode `0660`.

The site checks are dotfiles blocked, config matches Zimam's template, no world-writable files, PHP version supported, PHP runs as the site user, home folder permissions, certificate valid and HTTP redirects to HTTPS. A certificate warns 14 days before it ends. A PHP version warns 90 days before its security support ends.

## What Zimam changes on the server

### Firewall

- Rules go into UFW. Each rule Zimam makes carries the comment `zimam:<name>`, which is how Zimam finds its own rules.
- Zimam keeps one rule per SSH port, named `ssh-<port>`, and the rules `http` and `https`. The panel can't set, remove or narrow these.
- Every `ufw` call runs as a dry run first. A rule that UFW refuses changes nothing.
- Before a change, Zimam saves UFW's files `/etc/ufw/user.rules` and `/etc/ufw/user6.rules`. A revert puts them back and reloads UFW.

### Guarded changes

- A pending change is a file `/var/lib/zimam/changes/<id>.json`, owned by root with mode `0600`.
- Zimam starts a transient systemd timer, `zimam-revert-<id>`. When it fires, it runs `zimam-agent change revert <id>`. If the revert fails, the timer runs it again a minute later, and goes on until it works.
- Only one change can wait at a time. A second one is refused until you keep or revert the first.
- A reboot drops transient timers. The agent reverts overdue changes when it starts, and the maintenance run (every 15 minutes) reverts them too. If such a revert fails, a new timer tries again every minute.
- **Keep** deletes the record and stops the timer. After an SSH change it also closes the firewall on the ports SSH left. If only that last part fails, the change is still kept, and the panel says so and names the error. Save the SSH settings again and keep them to try it once more.

### MySQL's and Valkey's ports

- A site's programs can't listen on ports 3306 and 6379. Otherwise one could take a port while MySQL or Valkey is down, and receive the passwords meant for the server.
- The drop-in `50-zimam.conf` sets this for PHP-FPM, workers, cron jobs, deploys and each user's own systemd services. It applies whether or not MySQL and Valkey are installed. To run your own server on one of these ports, start it as a system service of its own.
- Jobs that install or update packages may use port 3306, because MySQL's package starts MySQL during an update. Port 6379 stays closed to them too.
- Don't update packages from a cron job of your own. The rule covers all of cron, so an update of MySQL would fail there and leave MySQL stopped. Use **Install security updates automatically**, the **Updates** section above, or a systemd timer. See [Known issues](../known-issues.md#server-security-and-updates).

### SSH

- Zimam writes `/etc/ssh/sshd_config.d/10-zimam.conf`, which sorts before Ubuntu's own drop-ins. It tests the result with `sshd -t`, and checks that `sshd` would listen on the ports you entered, before it reloads SSH.
- If `ssh.socket` is active (Ubuntu's default) and the ports changed, Zimam reloads systemd and restarts `ssh.socket`. Open sessions survive. Otherwise it reloads `ssh.service` if it is running. If it isn't, `sshd` reads the new settings when it starts.
- A revert puts the old file and the old firewall rules back.

### fail2ban

- Zimam installs the `fail2ban` package on first use. It writes `/etc/fail2ban/jail.d/zimam.local`, `/etc/fail2ban/filter.d/zimam-panel.conf` and `/etc/fail2ban/filter.d/zimam-site-auth.conf`, and nothing else.
- Addresses `127.0.0.1/8` and `::1` are always in the never-ban list, with your own entries and, while Cloudflare mode is on, Cloudflare's ranges.
- The SSH jail reads what `ssh.service` writes to the system journal.
- The panel writes a line to the system journal for each failed sign-in, 2FA code or setup link. The panel jail reads those lines, and only the ones that the user `zimam` wrote.
- For each wrong name or password on a protected site, Nginx writes one line to `/var/log/zimam/sites/<name>/auth-failures.log`. The line holds the time and the visitor's address, and nothing that the visitor sent. The site jail reads only those files. `/etc/nginx/conf.d/zimam-auth-log.conf` holds the format.
- Zimam tests the new files before they stay. The test restarts the jails and checks that the enabled ones of these three run and the others don't. Jails of your own in other files don't matter. Bans stay, except on an address that is now in the never-ban list.
- An upgrade, a repair and the maintenance run (every 15 minutes) bring these files up to date and keep your settings. Anything else you add to them by hand doesn't stay, so put it in a file of your own in `/etc/fail2ban/jail.d/`. If `zimam.local` was edited by hand and Zimam can't read every setting back from it, they leave the files as they are and the jails that run now stay. Press **Save fail2ban settings** once to write the files again. See [Upgrades](upgrades.md).

### Updates

- Automatic security updates use two files: `/etc/apt/apt.conf.d/21zimam-auto-upgrades` and `/etc/apt/apt.conf.d/52zimam-unattended-reboot`. Zimam installs `unattended-upgrades` if it is missing, and enables the timers `apt-daily.timer` and `apt-daily-upgrade.timer`.
- Zimam reads the settings back with `apt-config dump`. If another apt file overrides them, the change fails and the old files return.
- **Install updates now** runs `unattended-upgrade` for security updates, or `apt-get upgrade` for all updates. If Ubuntu is already installing security updates, it waits up to 5 minutes for them. It never runs `dist-upgrade`, so nothing is removed. A changed config file keeps your version.
- needrestart restarts the services that need it after an upgrade. `/etc/needrestart/conf.d/50-zimam.conf` keeps it away from Zimam's own units, which are those whose names start with `zimam-`.
- **Reboot now** starts a timer `zimam-reboot` that reboots 15 seconds later. **Schedule reboot** runs `shutdown -r HH:MM`.
- New installs get automatic security updates turned on. A server installed before keeps the choice its owner made.

## Limits and defaults

| Setting | Limit or default |
| --- | --- |
| Firewall rules | At most 100 rules, at most 20 sources per rule, at most 200 sources in all. |
| Rule name | 2 to 24 lowercase letters, digits or hyphens, starting with a letter, not ending with a hyphen. Names starting with `ssh-`, and `http` and `https`, are kept by Zimam. |
| Rule action and protocol | `allow`, `deny` or `limit`. `tcp` or `udp`. |
| Ports | 1 to 65535. A port range must not run backwards. |
| Lockout rule | The TCP deny and rate-limit rules together can't cover every IPv4 address, or every IPv6 address, for an SSH port, 80 or 443. The same goes for your panel rules together with deny rules that Zimam didn't make. If those deny rules already close SSH to most addresses, a change can't remove the last rule that still lets someone in over IPv4, or over IPv6. SSH also can't move to a port that a UFW deny rule already closes to every address. |
| Firewall window | 120 seconds to press **Keep**. |
| SSH window | 300 seconds to press **Keep**. |
| SSH ports | 1 to 4 different ports. Not 80 or 443. |
| Tries per connection | 1 to 10. |
| Seconds to sign in | 10 to 600. |
| SSH defaults shown | Password login on, root login with a key only, port 22, 6 tries, 120 seconds. Only when Zimam can't read `sshd`'s settings and you haven't kept your own. |
| fail2ban failures | 1 to 50. |
| fail2ban find time | 60 to 86400 seconds (1 to 1440 minutes). |
| fail2ban ban time | 60 to 2592000 seconds (1 to 43200 minutes). |
| fail2ban never-ban list | Up to 100 entries. |
| fail2ban bans shown | The newest 500 of each jail. |
| fail2ban defaults | SSH and panel sign-in: on, 5 failures within 10 minutes, ban for 60 minutes. Sites' password protection: off, 10 failures within 10 minutes, ban for 10 minutes. |
| Reboot time | HH:MM, 00:00 to 23:59. A scheduled reboot happens the next time that clock time comes round, so within 24 hours. |
| Update install time limit | 3600 seconds. |

Entries in a list can be an address or a CIDR prefix. A prefix must not have host bits set. Zimam suggests the right prefix when it refuses one. See [Limits](../reference/limits.md) and [Settings](../reference/settings.md) for the rest.

## What to do when it fails

**You can't open the panel after a change.** Wait for the countdown to end. The server puts the old settings back. A firewall or SSH change reverts by itself. Over SSH you can revert a waiting change at once: see [Undo a change that is waiting](recovery.md#undo-a-change-that-is-waiting).

**"Another change is waiting for confirmation. Keep it or let it revert first."** Open the page again. The countdown window reopens until the change is kept or reverted.

**A firewall change is refused.** The message names the rule. Zimam refuses:

- rules that would together block an SSH port, 80 or 443 for every address, on their own or with deny rules that Zimam didn't make: change your rules in the panel
- a rule that overlaps another one in the panel (same protocol, ports and source): change or delete one of them
- a rule that would replace a rule Zimam didn't make, one with the same protocol, port and source but another action, in IPv4 or IPv6
- a new rule that would have no effect, because one rule that comes before it covers all its ports and addresses. That can be a rule Zimam didn't make, one from a UFW app profile such as `Postfix`, or another rule in the panel:
  - an allow rule after a deny or reject. A new deny rule in the panel always goes first, so an allow rule for one address has no effect beside a deny rule for every address on the same port. You don't need that deny rule: UFW refuses connections that no rule allows, unless you changed its default.
  - a rate limit after a rule that isn't a rate limit
  - a deny rule, if you already made the same one yourself after an allow or rate limit: Zimam would take yours over, but can't move it

If the rule would replace yours or would have no effect, remove the rule Zimam didn't make, which the message names: run `sudo ufw status numbered` over SSH, then `sudo ufw delete <number>`. Delete its `(v6)` entry too, and list the numbers again after each delete. Zimam doesn't notice several rules that only together leave a new rule without effect. Rules that were already saved in the panel stay, also when one of them has no effect.

**SSH settings are refused or revert.** A new port is refused if UFW's deny or reject rules close it to every address, or to every address except some that an earlier rule allows. The message names the rule to remove, and the form shows it at once. Zimam tests the file with `sshd -t` and puts the old one back if the test fails. A new port that another program already holds also makes the change fail and revert. A port is also refused if a `ListenAddress` line in your own `sshd` configuration keeps SSH on another one: change it there first, as [Known issues](../known-issues.md#server-security-and-updates) describes.

**fail2ban fails to save.** Zimam checks that its filters match a failed sign-in and that the enabled jails run, and the disabled ones don't. If either fails, the old files return and the old jails run.

**You banned yourself.** An SSH ban leaves the panel open, so press **Unban** there. For the other jails, use another address, or run `sudo fail2ban-client set <jail> unbanip <address>` over SSH. Then add your address to **Never ban**.

**An update install fails.** Open the job from **Jobs** and read its log. Zimam waits up to 5 minutes for another program that is installing packages, and up to 2 minutes for one that is refreshing the package lists. If the log says "Could not get lock /var/lib/apt/lists/lock", wait for that program to finish and try again. If the log says "another security update is still running after 5m0s", wait for that update to finish and press **Install updates now** again.

**A check fails.** The finding says what is wrong. For `zimam-agent has members besides zimam: alice.`, remove the extra member from the group. A fix from the panel (the link next to the check) opens the right section.

Last checked against v1.1.3.
