# Install Zimam

## What it does

The installer turns a clean Ubuntu 26.04 server into a working Zimam server. You run one command as root. It checks the server, downloads the agent and checks its signature, installs Nginx, Certbot and UFW, creates the `zimam` user, sets up PHP and the panel with its own HTTPS certificate, and prints a one-time setup link.

To check the installer and the release before you run anything, use the [verify-first install](../security/verify-install.md).

### Before you start

You need:

- **A clean server.** Ubuntu 26.04 only, on amd64 or arm64. The installer runs as root.
- **At least 2 GiB of RAM, and 4 GiB or more is better.** The check reads `MemTotal`, which leaves out what the kernel reserves, so a 2 GiB server reports about 1.9 GiB. The installer stops below 1800 MiB and warns below 3600 MiB.
- **15 GiB free on `/`.**
- **A domain for the panel**, such as `panel.example.com`. Its DNS must already point at the server (see [DNS](#dns)).
- **Outgoing access** to the release server, `packages.sury.org` (PHP packages) and Let's Encrypt, and incoming access on ports 80 and 443.

The installer does not check the number of CPUs.

A server is not clean when any of these is true. The installer stops and says which one:

- It has `nginx`, `apache2`, a `php*` package, `mysql-server` or `mariadb-server` installed.
- It already has a user named `zimam`.

A server that an earlier Zimam run left half-installed is the exception. It has `/etc/zimam/agent.json` or `/etc/zimam/installer.state`, and the installer treats it as a repair.

### DNS

Create an `A` record (and an `AAAA` record if the server has an IPv6 address) for the panel domain, pointing at the server:

```
panel.example.com.  A  203.0.113.10
```

The installer asks Let's Encrypt for the panel's certificate over HTTP on port 80. It first tries the request without saving it, then does it for real. If the domain does not resolve from the server, or port 80 is not reachable from the internet, the step fails. If the domain has an `AAAA` record, Let's Encrypt may check it over IPv6, so port 80 must answer there too.

## Panel steps

### Run the installer

On the server, as root:

```bash
curl -fsSL https://github.com/mjood10tn/zimam/releases/latest/download/install.sh | sudo bash -s -- --panel-domain panel.example.com
```

Progress goes to the terminal. The last line is the setup link:

```
https://panel.example.com/setup/<token>
```

### What the installer verifies first

From v0.8.0, after it checks the server, the installer downloads the release's signed manifest and the agent. It checks the manifest's signature, that it names the key that signed it, that it hasn't expired, and the agent's SHA-256. It checks that the release is the one `--version` asks for. On a server that already runs Zimam, it also checks that the release isn't older than the one installed, or than the newest one the server has run. Then it prints what it verified:

```
==> Release <version>, signed by <key id>, valid until <expiry>
```

Before this line, the installer has written only two files: its marker, `/etc/zimam/installer.state`, and the verified agent at `/usr/local/sbin/zimam-agent.zimam-new`, which it runs for the version comparison. It has installed no package, created no user and changed no firewall rule. If a check fails, the installer stops with the reason, removes the staged agent, and this line never prints. The installer needs `curl`, `openssl`, `python3` and `sha256sum` for these checks, and stops with a message naming any that is missing. The installer of v0.7.2 and older makes these checks only after it has installed its packages and created the `zimam` user, and prints no such line.

### Options

| Flag | Meaning |
| --- | --- |
| `--panel-domain <fqdn>` | Required. The panel's domain. It must already point at this server. |
| `--email <address>` | Email for the Let's Encrypt account. Without it, Certbot registers with no email. |
| `--php <x.y>` | Default PHP version for sites and the `php` command. It must be a supported version (see [PHP versions](php.md)). The newest supported version is the default. |
| `--version <x.y.z>` | Release to install. Defaults to the latest. |
| `--acme-server <url>` | Use another ACME server, such as Pebble, for tests. It must be an `https` URL. |
| `--acme-ca-bundle <path>` | Trust this CA bundle for the ACME server. It must be an absolute path to an existing file. |
| `--skip-firewall` | Add the UFW rules but don't turn UFW on. For containers. |
| `--yes` | Never prompt. The installer asks no questions in this release, with or without it. |

`-h` or `--help` prints the usage text. A flag the installer doesn't know, a missing value or a value of the wrong shape stops it before anything is installed, with exit code 2. A missing `--acme-ca-bundle` file stops it with exit code 1. The installer also checks `--php` against the versions that are supported on that day, and names them if yours is not one. A version is supported through its end date, so the installer refuses PHP 8.2 from 2027-01-01.

### Create the admin account

1. Open the setup link within 60 minutes. A link that is used, expired or wrong answers 404.
2. On **Create the admin account**, fill in **Email address**, **Password** and **Confirm password**. The password needs at least 12 characters.
3. Press **Create account**. You are signed in.

### Set up 2FA

Two-factor authentication is required. Right after the first sign-in the panel shows **Set up two-factor authentication** and asks you to set up an authenticator app.

1. Under **Authenticator app**, press **Set up**.
2. Scan the QR code with an authenticator app, or type the code shown under **Or enter this code manually**.
3. Enter the 6-digit code from the app and your **Current password**, then press **Next**.
4. Save the recovery codes. They are shown once.
5. Press **Enable authenticator app**, then **Continue**.

From now on, **Sign in** asks for your email and password, and then, on **Verify your identity**, for a code from the app. **Use a recovery code instead** takes a recovery code in place of the app's code.

### If you lose the setup link

Run `sudo zimam-agent panel setup-link`, or run the installer again. See [Get a new setup link](recovery.md#get-a-new-setup-link).

## What Zimam changes on the server

### Packages

From Ubuntu: `nginx`, `certbot`, `ufw`, `cron`, `curl`, `ca-certificates` and `openssl`. If another program is installing packages, the installer waits up to 5 minutes for it. If one is refreshing the package lists, it waits up to 2 minutes.

From the sury repository: the PHP packages for the panel's PHP version, and for the default version if it differs. See [PHP versions](php.md).

### Users and groups

- The system user `zimam`, with home `/home/zimam`, the shell `/usr/sbin/nologin` and no sudo. It runs the panel.
- The system group `zimam-agent`. `zimam` is a member. It can open the agent's socket.
- The user `www-data` joins the group `zimam`, so Nginx can read the panel's public files.

### The agent

| Path | What it is |
| --- | --- |
| `/usr/local/sbin/zimam-agent` | The agent binary, installed only after its signature and checksum pass. |
| `/etc/systemd/system/zimam-agent.socket` | Listens on `/run/zimam/agent.sock`, owned by `root:zimam-agent`, mode `0660`. |
| `/etc/systemd/system/zimam-agent.service` | Runs `zimam-agent serve` as root. `MemoryMax=1G`, `TasksMax=512`, `LimitNOFILE=4096`, `KillMode=process`. |

### Settings and state

| Path | What it is |
| --- | --- |
| `/etc/zimam/agent.json` | The server's settings: panel domain, ACME settings, PHP versions and log policy. Mode `0600`. |
| `/etc/zimam/installer.state` | The marker that makes a re-run a repair. |
| `/var/lib/zimam/` | State files, jobs, certificate records and release state. Root only. |
| `/var/log/zimam/` | The audit log, job logs and site logs. |
| `/home/zimam/panel/` | The panel: `releases/`, the `current` link and `shared/` (the panel's `.env`, its SQLite database and its storage). |
| `/etc/cron.allow`, `/etc/at.allow` | `root` and any names you add, never a site user, so site users can't use `crontab` or `at`. |

See [Paths](../reference/paths.md) for the full list.

### Web server and PHP

- Nginx: a default server that closes connections for names no site serves (`/etc/nginx/sites-available/zimam-default.conf`), the TLS settings in `/etc/nginx/zimam/tls.conf`, and the panel's vhost `zimam-panel.conf`. The stock `sites-enabled/default` link is removed.
- PHP-FPM: the panel's pool and Zimam's baseline settings for each installed version.
- The panel's certificate is the Certbot lineage `zimam-panel`. The panel's vhost sends HTTP to HTTPS and sets HSTS for the panel's host.

### systemd units

`zimam-panel-queue.service` (the panel's queue worker), `zimam-panel-scheduler.timer` (every minute), `zimam-maintenance.timer` (every 15 minutes), plus the agent's units above.

### Firewall

UFW allows the SSH port or ports the installer finds (from `sshd -T`, both `Port` and `ListenAddress`, and from `ssh.socket`), `80/tcp` and `443/tcp`, then UFW is turned on. With `--skip-firewall` the rules are added and UFW stays off. If the installer finds no SSH port it stops, because turning UFW on could lock you out. Use `--skip-firewall` in that case.

### Automatic security updates

On a new install, Zimam turns on Ubuntu's automatic security updates. A repair or a later run of a finished install leaves your choice as it is. If the first install failed before the panel was installed, running it again turns them on. See [Server security](server-security.md).

## Limits and defaults

| What | Value |
| --- | --- |
| Setup link | Valid for 60 minutes, used once. A new link replaces all unused ones. |
| Admin password | At least 12 characters. |
| Sign-in attempts | 5 a minute for each email and address. |
| Panel domain | At most 253 characters, at least two labels, lowercase letters, digits and inner hyphens. The installer lowercases what you type. |
| RAM | Stops below 1800 MiB, warns below 3600 MiB. |
| Free space on `/` | 15 GiB. |
| Panel domain change | Not supported after the first install. |
| Default PHP | The newest supported version. See [PHP versions](php.md). |

You can restrict the panel to a list of addresses under **Settings**. See [Settings](../reference/settings.md) and [Limits](../reference/limits.md).

## What to do when it fails

Fix the cause, then run the same install command again. Finished steps are skipped.

| Message | What to do |
| --- | --- |
| `Zimam supports only Ubuntu 26.04` | Use a clean Ubuntu 26.04 server. |
| `Zimam supports amd64 or arm64 servers` | Use an amd64 or arm64 server. |
| `Run the installer as root` | Run it with `sudo`. |
| `The installer needs … to verify the release` | Install the package the message names, then run the installer again. |
| `This server isn't clean` | Use a fresh server. The message names the package. |
| `This server already has a user zimam` | Use a fresh server, or rename that user. |
| `Zimam needs at least 2 GiB of RAM` | Add memory. |
| `Zimam needs 15 GiB free on /` | Free or add disk space. |
| `No SSH port found` | Check `sshd -T`, or use `--skip-firewall`. |
| `The release manifest's signature is not valid` | Stop. Don't run the installer on this download. See [Verify the install](../security/verify-install.md). |
| `This server can't move to release …` | The server already ran a newer release. Use `--version` with the version in the message, or newer. |
| `apt-get update failed` | Read apt's own message above it. If it says `Could not get lock /var/lib/apt/lists/lock`, another program was still refreshing the package lists after 2 minutes: wait for it to finish. |
| `Bootstrap stopped` | Read the step name and the `Hint:` line above it. |

When bootstrap stops, it prints the step that failed and what to check:

| Step | What to check |
| --- | --- |
| `agent-config` | The installer's flags. A release that fails verification was changed in transit or has expired. |
| `directories` | A path that root doesn't own or that is a symlink. Move it away. |
| `automatic-updates` | This step prints no hint, so read its error. If another `apt.conf.d` file overrides Zimam's, remove that setting from `/etc/apt/apt.conf.d`. If a timer failed, run `systemctl status apt-daily.timer apt-daily-upgrade.timer`. If a package install failed, run `apt-get update`. |
| `sury-repository` | That the server reaches `packages.sury.org` over HTTPS (DNS, outgoing firewall, proxy). |
| `php` | Run `apt-get update` to see why `apt-get` could not install PHP. |
| `nginx` | Nginx rejected the configuration and the old files were put back. Run `nginx -t`. |
| `panel-release` | That the server reaches the release server. |
| `panel-site` | Nginx or PHP-FPM rejected the panel's configuration. Run `nginx -t`. |
| `panel-certificate` | That DNS for the panel domain points at this server and port 80 is reachable. |
| `units` | Run `systemd-analyze verify /etc/systemd/system/zimam-*.{service,timer}`. |
| `log-policy` | The message above names the rules file. Leave out `.zimam-tmp` at the end of the name if it is there, and run `logrotate -d` on that file. |
| `pool-sockets` | PHP-FPM did not start again. Run `journalctl -u 'php*-fpm'`. |
| `setup-link` | Run `sudo zimam-agent panel setup-link` to try again. |

More: [Troubleshooting](troubleshooting.md), [Command line](../reference/cli.md).

Last checked against v1.1.1.
