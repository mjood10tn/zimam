# Sites

## What it does

A site is a domain served by Nginx from its own folder. Each site runs as its own Linux user, the site user. There are three types:

- **Static**: files served as they are. No PHP.
- **PHP**: a generic PHP site, on one PHP version.
- **Laravel**: a PHP site with a shared `.env` and `storage/` folder. See [Laravel sites](laravel.md).

Each site has one main domain and up to 20 extra domains, its own site user, `s_<name>`, and, for PHP and Laravel, its own PHP-FPM pool. One site can't read another site's files.

Zimam tests every Nginx and PHP-FPM change before it goes live. If the test fails, the previous files are put back.

## Panel steps

### Create a site

Open **Sites** and press **New site**. See [Create your first site](first-site.md) for the walk-through. The form has:

| Field | Rule |
| --- | --- |
| **Name** | 2 to 24 lowercase letters, digits and hyphens. It starts with a letter and doesn't end with a hyphen. It can't be changed. |
| **Domain** | At least two labels, no wildcards, at most 253 characters. International names are converted to ASCII (`xn--`) for you. |
| **Also answer on www.\<domain\>** | Adds `www.` in front of the domain as an extra name that sends visitors to the main domain. It is ticked for you when the domain has exactly two labels, such as `shop.com`, and not for `blog.shop.com`. Untick it to skip. Point the `www` name's DNS at this server too. A new site has no certificate yet, so Zimam doesn't check it until you issue one. |
| **Type** | **PHP**, **Laravel** or **Static**. |
| **PHP version** | For **PHP** and **Laravel**. Only installed, supported versions are listed. See [PHP versions](php.md). |

### The site page

Open a site from the list. The list shows:

- **Name** and **Domain** (with `+2` after it when the site has two extra domains).
- **Status**: **Provisioning**, **Active**, **Failed** or **Deleting**.
- **HTTPS and certificate**: whether the site answers on HTTPS, and how many days its certificate has left.
- **Type** and **PHP version**. A phone hides these two.
- **Last deploy**.

The top of the site's page says how many warnings the site has and names them. Under it is the site's address, which opens the site. The tabs come in four groups:

| Group | Tab | What it is |
| --- | --- | --- |
| Site | **Overview** | The site's warnings with their details, then its status, address, type, PHP version, certificate, last deploy, latest job, security checks and config template version. |
| | **Domains** | The main domain and the extra ones. See below. |
| | **Security** | Per-site security settings. See below. |
| Code | **Deployments** | Git deploys, releases and rollback. See [Deploys](deploys.md) and [GitHub](github.md). |
| | **Environment** | The site's `.env`, shown after you confirm your password. See [Laravel sites](laravel.md). |
| | **Workers** | Queue workers (PHP and Laravel sites only). See [Queue workers](workers.md). |
| | **Schedule** | Cron jobs, and the Laravel scheduler. See [Scheduler](scheduler.md). |
| Data | **Database** | MySQL databases and the site's database user. See [Databases](databases.md). |
| | **Cache** | The site's Valkey user. See [Cache](cache.md). |
| | **Backups** | Backup plans that include the site. See [Backups](backups.md). |
| Activity | **Jobs** | The jobs that ran for this site, with their logs. |
| | **Logs** | The site's logs. See [Logs](logs.md). |

On a small screen the tabs are one row that scrolls sideways.

The buttons at the top of the page:

- **Issue certificate** (or **Retry certificate**): shown while the site has no certificate. See [Certificates](certificates.md).
- **Retry**: for a site that failed to set up. Zimam continues where the last attempt stopped, and tests and loads the site's PHP-FPM pool and Nginx config again. A site whose delete failed has no **Retry**: press **Delete** again.

The buttons on the **Overview** tab:

- **Switch PHP version**, beside the version: for an active PHP or Laravel site. See [PHP versions](php.md).
- **Delete**, at the end: for an active or failed site. See below.

**Issue certificate**, **Switch PHP version** and **Delete** are disabled while one of the site's jobs is still running. **Retry** is not.

### Security settings

On the **Security** tab, change the settings and press **Save security settings**. Zimam applies them together.

**HTTPS and headers**

- **Redirect HTTP to HTTPS**: on after you issue a certificate. It is disabled until a certificate exists.
- **HSTS (Strict-Transport-Security)**: **Off**, **1 day**, **30 days** or **1 year**. Browsers remember it for that long, so turning it off later takes as long to wear off. **Include subdomains in HSTS** adds `includeSubDomains`.
- **Security headers**: `X-Content-Type-Options: nosniff`, `X-Frame-Options: SAMEORIGIN`, a strict referrer policy, and no camera, microphone or location. On by default.

**PHP** (PHP and Laravel sites)

- **Block risky PHP functions**: disables `exec`, `passthru`, `shell_exec`, `system`, `proc_open`, `popen` and `pcntl_exec`. Some Laravel features need `proc_open`.
- **Keep PHP inside the site's folder**: PHP can open files only in the site's own folder, its temp folder and its logs.

**Who can reach the site**

- **Allow only these addresses**: one address or CIDR range per line, such as `192.0.2.0/24`. When the list isn't empty, everyone else is refused.
- **Block these addresses**: one per line. They are refused even if the allow list includes them.
- **Password protection**: visitors sign in with one of the users you add (**Add a user**, **Username**, **Password**). Leave a password empty to keep the current one. Certificate renewals still work. If the site has a certificate, HTTP always redirects to HTTPS while this is on, so the passwords never cross plain HTTP.

### Domains

The **Domains** tab lists the main domain, marked **main domain**, and each extra domain with what it does: **redirects to** the main domain, or **serves the site**.

- **Add domain** asks for one name. Capitals are lowercased and international names are converted to ASCII, as in the create form. A name with a dot at the end is refused. A site can have up to 20 extra domains.
- **Add www.\<main\>** adds the `www` name in one step. It is shown only while that name is missing.
- **Remove** takes a name off the site. The site stops answering on it.
- Two choices decide what the extra domains do, for all of them at once: **Send extra domains to \<main\>** (the default) answers with a permanent redirect (301) to the main domain and keeps the path and query, and **Serve the site on every domain** shows the site itself on each name.

When the site has a certificate, each name must have a DNS record that this server can look up before it is added. A name with none is refused with a message that says so. Add the record, wait for it to spread, then add the name again. Without a certificate there is no such check. A name can't be the main domain of the site, the panel's own domain, or a name of another site.

If the site has a certificate, adding or removing a name asks for it again, for every name, and the dialog says so first. Every name must point at this server, or Let's Encrypt refuses the request. When it does, the job's log shows Certbot's message. A name you were adding is taken off again. A name you were removing stays off the site, but the tab still lists it: press **Remove** again. See [Certificates](certificates.md).

If adding a name fails or is cancelled at any step, the site goes back to the names it had.

The buttons are disabled while one of the site's jobs is still running.

### Delete a site

Press **Delete** at the end of the **Overview** tab and confirm with your password. The site's files, logs, certificate, PHP pool and user are removed. It can't be undone.

If the site has MySQL databases, tick **Also delete its databases**. Without it, a site that still has databases isn't deleted. If the site has a Valkey user, the user and its keys are removed too, and Valkey must be running for that. MySQL must be running if the site has databases or a MySQL user.

## What Zimam changes on the server

### Creating a site

| What | Where |
| --- | --- |
| User and group | `s_<name>`, with the shell `/usr/sbin/nologin`. The group is the user's own, and `www-data` joins it. The numeric ID comes from the server's user range (`UID_MIN` to `UID_MAX` in `/etc/login.defs`, 1000 to 60000 if unset) and is never given out again after the site is deleted. |
| Home | `/home/s_<name>`, mode `0750`. |
| Files | `site/releases/initial/public/` (a placeholder), `site/current` (a link to the live release), `logs/` (`0750`) and `tmp/` (`0700`). A Laravel site also gets `site/shared/`. |
| Nginx | `/etc/nginx/sites-available/zimam-<name>.conf`, linked from `sites-enabled`, and `/etc/nginx/zimam/<name>/security.conf`. |
| Nginx logs | `/var/log/zimam/sites/<name>/access.log`, `error.log` and `auth-failures.log`, owned by root, mode `0750` for the folder. |
| PHP-FPM pool | `/etc/php/<v>/fpm/pool.d/zimam-<name>.conf`, for PHP and Laravel sites. |
| Log rules | `/etc/zimam/logrotate.d/site-<name>.conf`. |
| State | `/var/lib/zimam/sites/<name>.json`. |

Nginx serves `/home/s_<name>/site/current/public`. It denies dotfiles except `.well-known`, turns directory listings off and refuses symlinks owned by another user. A PHP site tries the requested file, then `index.php`. A static site returns 404 for a missing file.

Until you issue a certificate, the site is served over HTTP only. See [Certificates](certificates.md).

### Deleting a site

First the site's Valkey user and its keys go, then its MySQL databases and user, and the site leaves every backup plan (its backups stay). If one of these steps fails, the site keeps serving, but what was already deleted stays deleted.

Then, in this order: Nginx stops serving the site, its PHP pools go, its worker units and cron file go, its `crontab` and `at` jobs go, every process of its user is killed, its home is emptied, its logs and Nginx folder are removed, its certificate is deleted, then its user, its group and last its state file.

See [Paths](../reference/paths.md).

## Limits and defaults

- **Names that can't be used:** `zimam`, `panel`, `default` and `acme`.
- **Domains:** two sites can't share a domain, and a site can't use the panel's domain. A site has one main domain, which can't be changed, and at most 20 extra domains.
- **A site's identity is fixed.** Its name, domain and type can't be changed in the panel after it is created. Only its PHP version has an action.
- **Security defaults for a new site:** security headers on. Everything else is off or empty, until you issue a certificate and the redirect turns on.
- **Address lists:** at most 100 entries each. A CIDR range can't have host bits set.
- **Password protection:** at most 20 users. A username is 1 to 32 letters, digits, dots, underscores or hyphens. A password is at most 72 characters and is hashed in the panel with bcrypt. Only hashes reach the agent.
- **Job limits:** creating, deleting, switching PHP, changing domains and saving security settings each stop after 5 minutes. When you switch PHP or add a domain, the last minute is kept for undoing a change that didn't finish.
- **PHP pool:** at most 5 PHP processes per site. It starts with 1, adds more when requests need them, and keeps 1 or 2 idle.

See [Limits](../reference/limits.md).

## What to do when it fails

- **A site is Failed.** Open **Jobs** and read the log. If the site failed to set up, press **Retry** or **Delete**. A retry creates only what is missing and keeps the rest, such as the site's files and databases. It always tests and loads the PHP-FPM pool and the Nginx config again. If a delete failed, press **Delete** again.
- **Nginx or PHP-FPM didn't reload.** The test passed and the new files are in place, but the service still runs on the old ones. For security settings, press **Save security settings** again: a save always tests and reloads both, even when nothing changed. For a new extra domain, the old names go back, so add it again.
- **Saving the security settings was cancelled.** The new settings may be in use already. Press **Save security settings** again to be sure.
- **Nginx or PHP-FPM refused the config.** The job fails and the previous files are back. The log has the test's output.
- **PHP isn't installed, or its support has ended.** Install or choose another version under **PHP versions**.
- **Delete didn't finish.** Press **Delete** again. Each step skips what is already gone.
- **A domain was refused.** The message names the reason: the name has no DNS record yet (on a site with a certificate), another site already uses it, or it is the panel's domain. Fix that and add it again. The list on the tab stays as it was.
- **A button is disabled.** The site has a job that isn't finished, which disables **Issue certificate**, **Switch PHP version** and **Delete**. Wait for it, or cancel it under **Jobs**.
- **The Security checks page flags the site.** It runs checks on each site, such as whether its config still matches its template and whether its certificate is valid.

More: [Troubleshooting](troubleshooting.md).

Last checked against v1.1.0.
