# PHP versions

## What it does

Zimam installs PHP from the [sury](https://deb.sury.org) packages, and you can keep several versions side by side. Each PHP or Laravel site runs on one version, in its own PHP-FPM pool. One version is the server default. It is the version of the `php` command over SSH, and it is what a new site starts on.

## Panel steps

Open **PHP versions**. The table lists each version with **Version**, **Used by** (**Default**, **Panel**), **Status** (**Installing**, **Installed**, **Uninstalling**, **Failed**) and **Security support ends**. A date in the past is shown in red.

### Install a version

1. Press **Install a version**.
2. Pick one under **Version**. The list holds each supported version that isn't installed yet, with the date its security support ends.
3. Press **Install**.

The job runs in the background. Follow it under **Jobs**.

### Make a version the default

Press **Make default** on an installed version, then confirm. The `php` command runs this version and new sites start on it. Existing sites keep their version.

### Uninstall a version

Press **Uninstall**, then confirm with your password. The panel refuses while:

- the panel runs on that version;
- it is the default (make another version the default first);
- a site still runs on it (move the site or delete it first);
- another job for that version hasn't finished.

### Move a site to another version

Open the site, press **Switch PHP version** on its **Overview** tab, pick a version and press **Switch**. The new pool starts serving before the old one stops, so the site stays up. Extensions and `php.ini` settings are per version. The site's workers restart on the new version. The server's default version doesn't change.

## What Zimam changes on the server

### The repository

| Path | What it is |
| --- | --- |
| `/etc/apt/keyrings/zimam-sury.gpg` | The repository's key. Zimam checks its fingerprint before it writes it. |
| `/etc/apt/sources.list.d/zimam-sury.sources` | The repository (`https://packages.sury.org/php/`). |
| `/etc/apt/preferences.d/zimam-sury.pref` | Pins every `php*` package to sury, never to Ubuntu. The one other thing it takes from sury is the `libpcre2` libraries, which sury's PHP needs newer than Ubuntu's. Their fixes then come from sury: **All updates** installs them, the automatic security updates don't. |

### The packages

For a version `<v>`, Zimam installs `php<v>-` plus: `fpm`, `cli`, `common`, `mysql`, `sqlite3`, `mbstring`, `xml`, `curl`, `zip`, `gd`, `intl`, `bcmath` and `readline`. It adds `php<v>-opcache` for 8.2, 8.3 and 8.4 (OPcache is built in from 8.5), and `php<v>-redis` for 8.2 to 8.5. It never installs the bare `php<v>` package, which would pull in Apache. Uninstalling purges the same packages.

### Zimam's baseline settings

| Path | What it holds |
| --- | --- |
| `/etc/php/<v>/fpm/conf.d/99-zimam.ini` | `expose_php = Off`, `opcache.validate_permission = 1` and `opcache.restrict_api = /nonexistent/`. |
| `/etc/php/<v>/fpm/pool.d/00-zimam-global.conf` | `process_control_timeout = 10s`, so a reload lets requests in flight finish. |
| `/etc/php/<v>/fpm/pool.d/www.conf` | Deleted. The package's stock pool is never used. |

The `php<v>-fpm` service runs only while the version has a Zimam pool (a site's or the panel's). With none, the service is stopped and disabled.

### A site's pool

Each site gets `/etc/php/<v>/fpm/pool.d/zimam-<site>.conf`:

- It runs as the site user and group, `s_<site>`.
- It listens on `/run/php/zimam-<site>-<v>.sock`.
- The process manager is `dynamic`, with at most 5 children and 500 requests per child. It always keeps at least one idle child, and at most two, so a quiet site still uses some memory.
- PHP errors go to `/home/s_<site>/logs/php-error.log`. Temp files and sessions go to `/home/s_<site>/tmp`.
- Only `.php` files run.

With the site's security settings on, the pool also sets `open_basedir` (**Keep PHP inside the site's folder**) and `disable_functions` (**Block risky PHP functions**). See [Sites](sites.md).

### The default version

Making a version the default points the `php` alternative at it with `update-alternatives`, and `phar` and `phar.phar` too where they are registered. Zimam stores the choice in `/etc/zimam/agent.json`.

## Limits and defaults

These versions are on the agent's list in this release. Zimam treats a version as supported through the end date:

| Version | Security support until |
| --- | --- |
| 8.2 | 2026-12-31 |
| 8.3 | 2027-12-31 |
| 8.4 | 2028-12-31 |
| 8.5 | 2029-12-31 |

- A version past its end date can't be installed, and no site can be created on it or moved to it. A site that already runs on it keeps running.
- The **Security checks** page warns about a site 90 days before its version's end date, and reports a failure after it. Switch the site to a newer version.
- The first default is the newest supported version, or the one you give the installer with `--php`.
- Installing or uninstalling a version is a job with a 900-second limit. Making a version the default has a 120-second limit.
- Installing a version that is already installed is refused.

See [Limits](../reference/limits.md).

## What to do when it fails

- **The install failed.** Read the job's log under **Jobs**. If `apt-get` found an interrupted `dpkg` run, Zimam finishes it with `dpkg --configure -a` and tries once more. A version that shows **Failed** can be installed again.
- **The version isn't in the install list.** It is installed already, being installed, or past its end date.
- **Uninstall is refused.** The message names the reason. See the list above.
- **A site's switch didn't finish.** Read the job's log, then switch the site to the same version again. If the new pool or the Nginx change failed, was cancelled or ran out of time, the site still runs its old version. If only the old pool couldn't be removed, the site already runs the new version.
- **The sury repository can't be reached.** The server must reach `packages.sury.org` over HTTPS. Check DNS, the outgoing firewall and any proxy.

Last checked against v0.9.2.
