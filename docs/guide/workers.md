# Queue workers

A queue worker (called a worker on this page) is a long-running process that runs as the site user and is started again when it stops. Use one for a Laravel queue, or for any other long-running command such as Laravel Horizon.

## What it does

- Runs one or more copies (processes) of a worker for a site.
- Restarts a process five seconds after it stops.
- Stops a process that uses more memory than you allowed, and starts it again.
- Restarts every worker of a site when the site's code or settings change, so workers always run the current release.

A static site has no PHP, so it has no workers.

## Panel steps

Open the site, then its **Workers** tab.

### Add a worker

1. Press **Add worker**.
2. Fill in the form:
   - **Name**: names the worker's systemd unit. You cannot change it later.
   - **Runs**: **Laravel queue** or **Custom command**.
   - **Processes**: how many copies run side by side.
   - **Memory per process (MiB)**: a process over it is stopped and started again.
3. For a **Laravel queue**, set also:
   - **Connection**: a connection from the site's `config/queue.php`, such as `database` or `redis`. Leave it empty to use the app's `QUEUE_CONNECTION` (in its `.env`). A worker saved with `default` by Zimam 0.8.0 keeps it: clear the field and save to fix it.
   - **Queues**: comma-separated, highest priority first. Leave it empty to use the connection's own queue.
   - **Tries**, **Timeout (seconds)**, **Sleep when idle (seconds)**, **Restart after (seconds)** and **Backoff (seconds)**. Leave a field empty to keep Laravel's default.
4. For a **Custom command**, set the **Command**. It is one line, and it runs as the site user from `~/site/current`. For example `php artisan horizon`.
5. Enter your panel password and press **Save**.

Saving sends the site's whole list of workers to the server at once. The row first shows **Applying…**, then the state of each process.

### Read the table

The table has the columns **Worker**, **Processes** and **State**. Each process has one line in **State**:

- "Process *n*: running"
- "Process *n*: restarting after a failure (*count* restarts)" is amber.
- "Process *n*: failed, systemd stopped restarting it" is red.
- "Not running yet" means no process has started.

A row can also show **Applying…**, **Removing…** or **Not applied** (the last one in red).

### Change, restart and delete

- **Add** and **Edit** ask for your panel password, because a worker's command runs as the site's user and can read the site's `.env`. You cannot change a worker's name.
- **Restart** restarts one worker. **Restart all** restarts every worker of the site. Each process gets the stop signal, may finish its current job, and starts again with the site's current code and `.env`.
- **Delete** asks for your panel password. Its processes stop, each after its current job, and Zimam removes the worker's unit and script.

## What Zimam changes on the server

Per worker, Zimam writes a systemd template unit, and one process is one instance of it:

| What | Where or name |
|---|---|
| The worker's unit | `/etc/systemd/system/zimam-worker-<site>_<worker>@.service` |
| A process | `zimam-worker-<site>_<worker>@1.service`, `@2.service` and so on |
| The site's target, which groups its workers | `zimam-site-<site>.target` |
| The worker's start script | `/home/s_<site>/.zimam/workers/<worker>.sh` |
| The site's environment | `/home/s_<site>/.zimam/site.env.sh` |

The unit runs as the user and group `s_<site>`. It sets:

- `Restart=always` and `RestartSec=5`.
- `StartLimitIntervalSec=600` and `StartLimitBurst=10`. A process that starts more than 10 times in 10 minutes is left stopped.
- `KillSignal=SIGTERM` and `KillMode=control-group`.
- `TimeoutStopSec` of the timeout plus 30 seconds.
- `MemoryMax` of the memory you set, and `MemorySwapMax=0`.
- A sandbox: `NoNewPrivileges`, `PrivateTmp`, `ProtectSystem=strict`, and every home hidden except the site's own, which stays writable.

The start script loads `site.env.sh` (which puts the site's PHP version first on `PATH`), changes into `~/site/current`, and runs the command.

For a Laravel queue the command is `php artisan queue:work`, followed by the connection if you set one. Zimam adds `--queue=`, `--tries=`, `--timeout=`, `--sleep=`, `--max-time=` and `--backoff=` for each field you filled in. It always adds `--memory=` set to 90% of the process's memory limit, so Laravel stops between jobs before systemd has to kill the process in the middle of one.

Before Zimam keeps a changed unit, it checks it with `systemd-analyze verify`. If the check fails, the old files come back. Then Zimam reloads systemd, restarts the processes whose unit or script changed, and starts the others.

Zimam restarts a site's workers, gracefully, when:

- a deploy or a rollback finishes (see [Deploys](deploys.md));
- the site's `.env` is saved;
- the site switches to another PHP version;
- you press **Restart** or **Restart all**.

A site's workers appear in the site's logs as **Queue workers journal** (see [Logs](logs.md)).

## Limits and defaults

See also [Limits](../reference/limits.md).

| Setting | Rule | Default |
|---|---|---|
| Workers per site | at most 10 | |
| **Name** | 1 to 16 lowercase letters, digits and hyphens, starting with a letter | |
| **Processes** | 1 to 10 | 1 |
| **Memory per process (MiB)** | 64 to 4096 | 512 |
| **Connection** | 1 to 32 lowercase letters, digits, underscores and hyphens | the app's `QUEUE_CONNECTION` |
| **Queues** | at most 10; each 1 to 64 letters, digits, dots, colons, underscores and hyphens | the connection's queue |
| **Tries** | 1 to 100 | Laravel's |
| **Timeout (seconds)** | 0 to 86400. 0 is no limit. | Laravel's (60) |
| **Sleep when idle (seconds)** | 0 to 60 | Laravel's |
| **Restart after (seconds)** | 0 (never) or 60 to 86400 | Laravel's |
| **Backoff (seconds)** | 0 to 3600 | Laravel's |
| **Command** | one line, UTF-8, at most 4096 bytes, not empty | |

How long a stop waits for the current job: the worker's timeout plus 30 seconds. With a timeout of 0 it waits 30 seconds. With no timeout set, or for a custom command, it waits 90 seconds.

The panel warns, and still saves, when the most memory the site's workers may use together is more than the server's memory.

Laravel Reverb starts, but it is not supported yet: there is no WebSocket proxy.

## What to do when it fails

**A process shows "restarting after a failure".**
It keeps stopping. Read the site's **Queue workers journal** under **Logs**. Common causes are a broken `.env`, a missing PHP extension and a command that exits at once. When systemd stops trying, the line turns red.

**A process shows "failed, systemd stopped restarting it".**
Fix the cause, then press **Restart** on the worker. Zimam clears the failed state before it restarts the process.

**The journal says "The [default] queue connection has not been configured."**
Zimam 0.8.0 filled in `default` for new workers. Press **Edit** on the worker, clear **Connection** and save to use the app's `QUEUE_CONNECTION`, or set it to one from the site's `config/queue.php`, such as `database` or `redis`.

**Monitoring warns about a crash-looping worker.**
The warning thresholds are in [Monitoring](monitoring.md#warnings). The **Crash-looping workers** notification event reports it: see [Notifications](notifications.md).

**A worker is killed and restarted again and again.**
It goes over its memory limit. Raise **Memory per process (MiB)**, or lower **Processes**.

**A worker row says "Not applied".**
The save failed. Open the job under **Jobs** to see why, fix it and save again. The previous files are put back when a unit fails its check.

**A worker still runs old code or old settings.**
Press **Restart**. If the site caches its config, a change to `.env` reaches the workers only with the next deploy. See [Edit the `.env`](laravel.md#edit-the-env).

**Workers stop after a MySQL or Valkey password change.**
A new password closes the connections made with the old one. Put the new password in the site's `.env`, then restart the workers. **Write to .env** does both. If the site caches its config, as Zimam's Laravel deploy script does, deploy it next: until then the workers use the old password. See [Databases](databases.md) and [Cache](cache.md).

**"The restart wasn't started" or "The workers weren't saved".**
The site is busy with another job, or the agent is not reachable. Wait for the job to finish and try again.

Last checked against v0.9.2.
