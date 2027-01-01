# Laravel sites

## What it does

A Laravel site is a PHP site that is ready for a Laravel app. Compared with a plain PHP site, it has:

- a `.env` file and a `storage/` folder that are shared by every release, so a deploy never overwrites your settings, sessions or uploads;
- an `.env` with production settings and a new `APP_KEY`, made when the site is created;
- a ready-made deploy script, the Laravel preset;
- Laravel's log in the log viewer.

Everything else works as on any site. See [Sites](sites.md) and [Deploys](deploys.md).

## Panel steps

### Create the site

Open **Sites**, press **New site** and pick the type **Laravel**. Pick a **PHP version** that your app supports. See [Create your first site](first-site.md).

### Connect the repository

On the **Deployments** tab, connect your repository through the [GitHub connection](github.md) or with a deploy key, as described in [Deploys](deploys.md). For a Laravel site, the deploy settings start with the Laravel preset, and **Run Composer** is on. The preset is:

```bash
php artisan storage:link
php artisan migrate --force
php artisan config:cache
php artisan route:cache
php artisan view:cache
```

To put it back after you changed the script, press **Use the Laravel preset** under **Deploy settings**, then save the settings. The script runs as the site user, in the new release, with the site's PHP version as `php`. If your app builds assets, install Node.js and add `npm ci && npm run build` to the script. See [Node.js](node.md).

Your repository must have a `public/` folder, as Laravel does. A deploy without one is refused.

### Edit the `.env`

1. Open the **Environment** tab.
2. Press **Show and edit .env** and confirm your password. The file is shown only after that, and the panel never keeps it.
3. Edit **Contents** and press **Save .env**. **Cancel** discards your changes.

Saving restarts the site's queue workers, so they don't keep running on old credentials. With a cached config, as the preset makes, a change to `.env` applies from the next deploy.

If an AI tool chose the site's repository or deploy script without asking you, the tab shows that code until you have checked it. Read it before you add a password or key. See [After setup: check the code](ai-access.md#after-setup-check-the-code).

### Other tabs

- **Database**: create a MySQL database and write its `DB_*` keys to the `.env`. See [Databases](databases.md).
- **Cache**: create the site's Valkey user and write its `REDIS_*` keys to the `.env`. See [Cache](cache.md).
- **Workers**: run a Laravel queue worker. See [Queue workers](workers.md).
- **Schedule**: turn on the Laravel scheduler. See [Scheduler](scheduler.md).
- **Logs**: pick **Laravel log** in **Log**. See [Logs](logs.md).

## What Zimam changes on the server

### Shared files

When the site is created, Zimam makes these in the site's home, as the site user:

| Path | Mode |
| --- | --- |
| `site/shared/` | `0750` |
| `site/shared/storage/`, `app/`, `app/public/` | `0750` |
| `site/shared/storage/framework/`, with `cache/`, `sessions/` and `views/` | `0700` |
| `site/shared/storage/logs/` | `0700` |
| `site/shared/.env` | `0600` |

Every deploy links these shared files into the release, and locks down `bootstrap/cache`. See [The steps of a deploy](deploys.md#the-steps-of-a-deploy).

### The starting `.env`

```
# Written by Zimam when the site was created. Edit it in the panel.
APP_ENV=production
APP_KEY=base64:<32 random bytes>
APP_DEBUG=false
APP_URL=https://<the site's domain>

LOG_CHANNEL=single
```

The key is made like Laravel's `key:generate` makes one for AES-256-CBC. Zimam writes the file once. If it exists, a retry leaves it alone, because a new key would break everything the app encrypted. `APP_URL` uses `https`, so it is right once you issue a certificate. See [Certificates](certificates.md).

### Logs

The Laravel log is `site/shared/storage/logs/laravel.log`, in the shared storage that every release links to. The `single` channel writes to it. It is rotated like the site's other logs. See [Logs](logs.md).

### Composer

Composer runs as the site user, from a pinned version. See [Deploys](deploys.md#what-zimam-changes-on-the-server).

## Limits and defaults

- The deploy script and the `.env` are each at most 64 KiB of UTF-8 text with no NUL characters.
- The editor saves line endings as LF.
- **Block risky PHP functions**, on the site's **Security** tab, disables `proc_open`, which some Laravel features need. It is off by default. See [Sites](sites.md).
- Saving the `.env` is a job that stops after 2 minutes.
- The panel never keeps the `.env`. It reads the file when you show it and sends it back when you save.

See [Limits](../reference/limits.md).

## What to do when it fails

- **The site answers 500 after a deploy.** Read the **Laravel log** and the **PHP error log** under **Logs**. A missing extension or a wrong `.env` value is the usual cause.
- **A `.env` change has no effect.** The config is cached. Deploy again, or add `php artisan config:clear` to the script.
- **The deploy fails on `composer install`.** Read the deploy's log. The site's PHP version must match what `composer.json` asks for. You can switch it from the site's page. See [PHP versions](php.md).
- **A deploy says the release has no `public/` folder.** Your repository's `public/` folder is missing. The site keeps serving the release it had. What Composer and the deploy script already did, such as database migrations, stays.
- **`.env` can't be saved.** It must be UTF-8 text of at most 64 KiB with no NUL character. If the password confirmation has expired, show the file again and save.
- **The `.env` save failed after the file was written.** Show the file to check which one is live.
- **Uploads or sessions vanish after a deploy.** They must live in `storage/`, which is shared. Anything the app writes inside the release folder is lost at the next deploy.

More: [Troubleshooting](troubleshooting.md).

Last checked against v1.1.0.
