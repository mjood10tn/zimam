# Scheduler

Each site has a **Schedule** tab. It holds two things: the Laravel scheduler switch, and your own cron jobs. Both run as the site user.

## What it does

- **Laravel scheduler.** When it is on, Zimam runs `php artisan schedule:run` every minute, from the site's current release. Laravel then decides which of your scheduled tasks are due.
- **Cron jobs.** Commands that run on a schedule you write, in the usual five-field cron form.

A static site has no PHP, so it has no Laravel scheduler. Its cron jobs still run.

## Panel steps

Open the site, then its **Schedule** tab.

### Turn the Laravel scheduler on or off

Press **Turn on** or **Turn off** in the **Laravel scheduler** section. The section shows **On** or **Off**.

### Add a cron job

1. Press **Add cron job**.
2. Fill in the form:
   - **Name**: names the job's script. You cannot change it later.
   - **Schedule**: five fields (minute, hour, day of month, month, weekday), or `@hourly`, `@daily`, `@weekly`, `@monthly` or `@yearly`. For example `0 3 * * mon` runs at 03:00 on Mondays.
   - **Command**: one line, run as the site user from `~/site/current`. For example `php artisan reports:send`.
   - **Enabled**: switch it off to pause the job without deleting it.
3. Enter your panel password and press **Save**.

Saving sends the site's whole list to the server at once. The row first shows **Applying…**.

A paused job has no script on the server. After a [panel restore](backups.md#restore-the-panel), its command is the one in the backup, and a paused job made after the backup isn't brought back.

### Read the table

The table has the columns **Job**, **Schedule**, **Next runs (*zone*)** and the row's **Edit** and **Delete** buttons. **Next runs** lists the next five times the job will run, in the server's time zone. A paused job reads **Paused**. A schedule that can never match reads **Never runs**.

### Change and delete

- **Add** and **Edit** ask for your panel password, because a job's command runs as the site's user and can read the site's `.env`. You cannot change a job's name.
- **Delete** asks for your panel password. The job stops being scheduled and its script is removed. A run that is already going finishes.

## What Zimam changes on the server

| What | Where |
|---|---|
| The site's cron file | `/etc/cron.d/zimam-<site>` |
| A job's script | `/home/s_<site>/.zimam/cron/<job>.sh` |
| The scheduler's script | `/home/s_<site>/.zimam/cron/scheduler.sh` |
| A job's lock file | `/home/s_<site>/.zimam/cron/<job>.lock` |
| The cron log | `/home/s_<site>/logs/cron.log` |
| Who may use `crontab` and `at` | `/etc/cron.allow` and `/etc/at.allow`, each holding `root` and any names you add |

The cron file starts with "Managed by Zimam for site *name*. Changes here are overwritten." It sets `SHELL=/bin/sh`, `PATH=/usr/bin:/bin` and `MAILTO=""`, so cron sends no mail. It has one line for each enabled job, and one every-minute line for the scheduler when it is on. Each line runs `/bin/bash` on a script as the site user, `s_<site>`.

A script loads the site's environment (`~/.zimam/site.env.sh`, which puts the site's PHP version first on `PATH`), changes into `~/site/current` and runs your command. It writes to `cron.log` when a run starts and when it finishes, with the exit status:

```
2027-01-15T03:00:01+00:00 [report] started
2027-01-15T03:00:04+00:00 [report] finished with status 0
```

Cron reads a new or changed file within a minute. Zimam checks the cron file before it keeps it, and puts the old one back if the check fails.

Because `/etc/cron.allow` never holds a site user, a site user cannot make a crontab of its own. All of a site's cron jobs come from this tab.

To let another login on the server use `crontab`, add its name to the file:

```bash
sudo sh -c 'echo ubuntu >> /etc/cron.allow'
```

Do the same with `/etc/at.allow` for `at`. The names stay when the installer runs again, when a repair runs and when Zimam upgrades. Zimam removes site users (`s_<site>`), `zimam`, and lines that are not a user name of lowercase letters, digits, `_` and `-`.

## Limits and defaults

See also [Limits](../reference/limits.md).

- At most 50 cron jobs per site.
- **Name**: 1 to 16 lowercase letters, digits and hyphens, starting with a letter. `scheduler` is reserved for the Laravel scheduler.
- **Command**: one line of UTF-8 text, not empty, at most 4096 bytes, with no NUL character.
- **Schedule**:
  - Each field takes `*`, `*/n`, a number, a range `a-b`, `a-b/n`, or a comma list of these. Month and weekday fields also take three-letter names such as `jan` or `mon`.
  - Minute 0 to 59, hour 0 to 23, day of month 1 to 31, month 1 to 12, weekday 0 to 7 (0 and 7 are Sunday).
  - A step is 1 or more and at most the field's top value, and only follows `*` or a range.
  - Fields are separated by single spaces. The schedule is at most 200 characters.
  - `@reboot` is not accepted. A `%` is not accepted in the schedule, but it is fine in the command.
- When both the day of month and the weekday are set, a job runs when either matches. With `*` in either, both must match.
- Schedules follow the server's clock and time zone, not the panel's display zone.
- A job still running when its next time comes is skipped. The skip is written to `cron.log`. The Laravel scheduler has no such lock.
- A new job is **Enabled** by default. The Laravel scheduler is off until you turn it on.

## What to do when it fails

**A job does not run.**
Check that its row is not **Paused**, **Applying…** or **Not applied**. Read **Next runs** to see when it is due. Remember that times are in the server's time zone.

**A job runs but does nothing.**
Open **Logs** and pick the **Cron log**: see [Logs](logs.md). It holds the output and the exit status of every run. Cron sends no mail.

**The log says "skipped: the previous run is still going".**
The last run has not finished. Make the job faster, or run it less often.

**The Laravel scheduler does nothing.**
It runs `php artisan schedule:run` in `~/site/current`. Check the **Cron log** for errors, and check that the release has an `artisan` file. A site that has not deployed yet has no release code to run: see [Deploys](deploys.md).

**The schedule is refused.**
The form says why, for example "Field 2 has 24, which is not between 0 and 23." Fix that field.

**"The cron jobs weren't saved".**
The site is busy with another job, or the agent is not reachable. Wait and try again. Open the job under **Jobs** for details.

Last checked against v1.1.1.
