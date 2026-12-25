# Cache

Zimam installs Valkey on your server. Valkey is an in-memory store that Laravel and other apps use for a cache, queues or sessions. It speaks the Redis protocol, so a site connects with its usual Redis settings.

## What it does

- Installs Valkey from Ubuntu's archive, with Zimam's settings.
- Gives each site its own Valkey user. The user can touch only the keys and channels that start with `s_<site>:`.
- Makes a new password for that user and, if you want, writes the connection into the site's `.env`.

Valkey listens on this server only. A site reaches it at `127.0.0.1`, port `6379`.

## Panel steps

### Install Valkey

1. Open **Cache** in the panel menu.
2. Press **Install Valkey**, then **Install**.
3. Follow the job under **Jobs**. It can take a few minutes.

When it is done, the page shows the **Version**, the **State** and where Valkey listens. The panel has no action to uninstall Valkey.

### Give a site a user

1. Open the site, then its **Cache** tab. If Valkey is not installed, the tab links to the **Cache** page.
2. Press **Set password**. Later you press **Rotate password** instead.
3. Confirm with your panel password.
4. Copy the new password. The panel shows it once and does not keep it.
5. Press **Write to .env** to put the connection in the site's `.env`.

**Write to .env** sets these keys and leaves every other line alone:

| Key | Value |
|---|---|
| `REDIS_CLIENT` | `phpredis` |
| `REDIS_HOST` | `127.0.0.1` |
| `REDIS_PORT` | `6379` |
| `REDIS_USERNAME` | `s_<site>` |
| `REDIS_PASSWORD` | the new password |
| `REDIS_PREFIX` | `s_<site>:` |

It does not touch `CACHE_STORE`, `QUEUE_CONNECTION` or `SESSION_DRIVER`. You choose what uses Valkey.

For what saving the `.env` does to the site's workers and its cached config, see [Edit the `.env`](laravel.md#edit-the-env).

## What Zimam changes on the server

| What | Where |
|---|---|
| The package | `valkey-server`, run by the `valkey-server` systemd unit |
| Zimam's config | `/etc/zimam/valkey/valkey.conf` |
| The ACL file (the users) | `/etc/zimam/valkey/users.acl` |
| Zimam's admin password | `/etc/zimam/valkey/admin.pass` |
| Start-up override | `/etc/systemd/system/valkey-server.service.d/50-zimam.conf` |
| Record that Valkey is installed | `/var/lib/zimam/services.json` |
| Valkey's data | `/var/lib/valkey` |
| Valkey's log | `/var/log/valkey/valkey-server.log` |

The folder `/etc/zimam/valkey` is owned by `root:valkey`. In it, `valkey.conf` and `users.acl` are readable by root and the `valkey` group only, and `admin.pass` by root only. Zimam writes all of them. Do not edit them.

Zimam's config sets:

- `bind 127.0.0.1 -::1` and `protected-mode yes`.
- `maxmemory` to a tenth of the server's memory, and `maxmemory-policy noeviction`.
- Valkey's default snapshot schedule (`dump.rdb`) and no append-only file.
- The ACL file as the only source of users.

### The users

- The `default` user is off. Nobody gets in without a password.
- `zimam-admin` is Zimam's own user, for the agent. Its password stays in `admin.pass`.
- Each site has the user `s_<site>`. It can read and write keys that start with `s_<site>:` and use channels that start with `s_<site>:`. It can run any command except the administrative and dangerous ones. `FUNCTION`, `SCRIPT KILL`, `SCRIPT FLUSH` and `SCRIPT DEBUG` are denied too.
- The ACL file stores only a hash of each password.

### Install safety

The package's own settings let anyone on the machine in without a password. Zimam never lets Valkey run on them. While Zimam's files are missing, the unit is stopped and masked. It is unmasked and started only after the files pass their test. If they fail, Valkey stays stopped and masked.

## Limits and defaults

See also [Limits](../reference/limits.md) and [Paths](../reference/paths.md).

- Memory for data: a tenth of the server's memory, at least 16 MiB.
- With `noeviction`, Valkey does not delete keys to make room. When it is full, writes fail.
- Install job time limit: 900 seconds.
- All sites share one Valkey, so these rules apply:
  - `FLUSHDB` is denied. `php artisan cache:clear` and `php artisan optimize:clear` fail for a site that caches in Valkey. Use `config:clear`, `route:clear`, `view:clear`, `event:clear` or `optimize` instead.
  - A site can see the names, but not the values, of other sites' keys. `SCAN` and `RANDOMKEY` list names, and `DBSIZE` counts keys.
- Rotating a password closes the user's open connections. Restart the site's running workers after the new password is in `.env`. Writing it with **Write to .env** does that for you. If the site caches its config, deploy it too: until then it uses the old password.
- Deleting a site removes its Valkey user and all the keys it made. If Valkey is stopped, the site is not deleted until Valkey runs again.
- For Laravel Horizon on the shared Valkey, set `HORIZON_PREFIX=s_<site>:horizon:` in the site's `.env`.

## What to do when it fails

**The install fails.**
The Cache page says "Installing Valkey failed:" and gives the reason. Open the job under **Jobs** for the full log. Press **Install Valkey** again. Running it again is safe and continues from where it stopped.

**Valkey is stopped after a failed install.**
That is on purpose: see Install safety above. Run the install again. Until then, sites have no Valkey.

**A site cannot log in to Valkey, or a command is refused.**
Check that `REDIS_USERNAME` is `s_<site>` and that `REDIS_PASSWORD` is the latest password. Check that every key the site uses starts with `s_<site>:`. Set `REDIS_PREFIX` as **Write to .env** does. Check that the command is not one of the denied ones above.

**Setting a password fails.**
The old password, if there was one, keeps working, unless the job says that the new one is in force. Then only the open connections could not be closed: press **Rotate password** again. The password of the failed try was never shown.

**Workers fail after a password change.**
Their connections were closed. Restart them from the site's **Workers** tab.

**"Install Valkey first." or "Valkey isn't installed on this server yet".**
Install Valkey from the **Cache** page.

**"Zimam could not read whether Valkey is installed."**
The agent did not answer. Try again in a moment. If it keeps happening, see [Troubleshooting](troubleshooting.md).

Last checked against v0.9.2.
