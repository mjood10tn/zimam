# Backups

Zimam backs up sites' files, MySQL databases and the panel's own database to storage off your server. It encrypts every backup on the server before it leaves.

> **What was tested.** In Zimam's test harness, backups were tested against an S3-compatible server and an OpenSSH server. They have not yet been tested against a provider's own S3 service. Providers differ in small ways. Before you rely on a destination, press **Test** on it, run a plan once, and restore from that run.

## What it does

A backup has three parts:

- A **destination** is where backups go: S3-compatible storage, or an SFTP server. Each destination has its own encryption keys.
- A **plan** says what to back up, when, and how many backups to keep. A plan uses one destination.
- A **run** is one backup made by a plan, on its schedule or when you press **Run now**.

A run succeeds only when every part of the plan was saved. If a site or a database can't be backed up, the run fails, but the backup keeps the parts that were saved, and you can restore those. A run that is stopped, whose destination stops answering, or whose every part failed deletes what it uploaded.

### What a backup holds

| Part | Contents |
|---|---|
| `db-<name>` | One MySQL database, dumped with `mysqldump` as a single consistent snapshot, with its routines, events and triggers, and compressed |
| `files-<site>` | The site's `shared` folder (which holds its `.env`) and its live release, as a compressed archive |
| `panel` | A copy of the panel's own database: settings and history. [Restore the panel](#restore-the-panel) puts it back |

A files part does not hold the site's logs or its older releases. It does not hold the site's databases: pick those on the plan.

A run uploads the databases first, then the sites' files, then the panel, and last a small `manifest.json` that lists the parts that were saved. A backup without its manifest is incomplete and is never offered for restore.

Everything, including file names and folder names, is encrypted with rclone's `crypt` before it is uploaded.

## Panel steps

Open **Backups** in the panel menu. The page has three sections: **Destinations**, **Plans** and **Runs**.

### Add a destination

1. In **Destinations**, press **Add destination**.
2. Fill in the **Name**, then pick the **Type**: **S3-compatible** or **SFTP**.
3. Fill in the fields for the type (see the table under [Limits and defaults](#limits-and-defaults)). For **S3-compatible**, create the bucket at your provider first. Zimam does not try to create it.
4. For **SFTP**, **Folder** and **Host key fingerprint** are optional.
5. Copy the **Encryption password** and the **Encryption salt** shown in the dialog. Store them somewhere off this server.
6. Type the last 6 characters of the password into **Last 6 characters of the password**. This shows that you stored the keys.
7. Enter your panel password under **Current password**. A backup of a site's files holds its `.env`, so adding a destination asks for it.
8. Press **Add destination**.

The panel makes the keys and shows them only now. The panel does not keep them. **Without these keys, no backup can be read.** If the server is lost and you have no copy of the keys, the backups are useless.

The new row shows **Not tested yet**. Press **Test**. Zimam writes a small file to the destination, lists it and deletes it. The row then shows **Tested** with the time.

For **SFTP**, Zimam makes an SSH key for the destination. The row's details say "Add this key to the SFTP login's authorized_keys:" followed by the public key. Add it to that file on the SFTP server, then press **Test**. If you gave no host key fingerprint, the first test that passes trusts the key the server shows and pins it. A pinned key is trusted as it is: if the server's key changes later, **Test** fails.

A destination can be **Saving**, **Ready**, **Failed** or **Deleting**. A **Failed** one that never got saved shows a **Dismiss** button.

### Edit a destination

Press **Edit** on a ready destination to change where it points, its login or its SFTP host key. The name, the type and the encryption keys stay the same, so every backup stays readable.

1. Change the fields.
2. For **S3-compatible**, type the **Access key ID** and the **Secret access key** again, even if they haven't changed. The panel does not keep them.
3. Enter your panel password under **Current password** and press **Save**.
4. When the job is done, the row shows **Not tested yet**. Press **Test**.

The row shows the old settings until the job succeeds. If the job fails, they stay in use and the row shows the reason. If the row says that the result is unknown, the server may have either the old or the new settings: press **Edit** and save again.

You can't edit a destination while a plan that uses it is running. If a run starts just before the server makes the change, the change is refused as busy and the old settings stay: save again when the run is over. A scheduled run that meets an edit waits for it, for up to a minute. A run that the server's restart cut short can block it for up to 6 hours. Press **Run now** on that plan to clear it sooner.

**Moving to another place.** If you change the endpoint, bucket or folder of an S3 destination, or the host, user or folder of an SFTP one, the form warns you. The backups made so far stay at the old place. The panel can't restore them from the new one, and retention no longer deletes the old ones. To restore one, change the settings back, or copy the files to the new place yourself: the keys are the same. A run whose backup isn't at the new place leaves the **Runs** table once it is older than **Keep logs for**. The next successful run after that also deletes the server's own record of it, and then the panel's database can't be restored from that backup, even at the old place.

For an SFTP destination, the form still holds the old server's **Host key fingerprint**. When you change the host or port, replace it with the new server's, or empty the field. Otherwise **Test** fails, because it accepts only the old key.

**A changed SFTP host key.** If the SFTP server was reinstalled or got a new key, **Test** and the plans fail until you pin the new one:

1. Make sure the new key is genuine. Ask whoever runs the SFTP server for its host key fingerprint.
2. Press **Edit**, put it in **Host key fingerprint**, and save.
3. Press **Test**. It accepts only a key with that fingerprint, and pins it. Until a test passes, the plans that use the destination fail.

An empty **Host key fingerprint** keeps the key shown in the table while the host and port stay the same. With a new host or port, the first test that passes trusts the key the server shows. The SSH key Zimam made for the destination stays the same.

### Show the keys again

Press **Show keys again** on a destination, confirm with your panel password, and copy the keys. The panel shows them once more and records the read in the audit log. Press **I have stored them** when done.

### Delete a destination

Press **Delete** on a destination and confirm with your panel password. Zimam removes the destination's settings and keys from the server. The backups already on it stay there.

Deleting a destination loses its encryption keys. A destination you add later gets new keys, and there is no field for the old ones, so the panel can't restore the old backups through it. Only someone who holds the old keys can read them. To change a destination's settings or pin a new SFTP host key, [edit it](#edit-a-destination) instead.

Before you delete one, press **Show keys again** on it and store the keys somewhere off the server. A destination that a plan uses can't be deleted. Delete those plans, or edit each one to use another destination.

### Create a plan

1. In **Plans**, press **Create plan**. You need a ready destination first.
2. Fill in the form:
   - **Name** and **Destination**.
   - **Sites' files**: each site's shared files and live release.
   - **Databases**: the MySQL databases to dump.
   - **Also back up the panel's database**: settings and history. It is on in a new plan.
   - **How often**, with the **Time** and, for a week, the **Day**.
   - **Keep the last**, and the optional daily, weekly and monthly keeps.
3. Press **Save plan**.

A plan must back up at least one site, database or the panel's database. The rules and defaults are in the table under [Limits and defaults](#limits-and-defaults).

Press **Run now** to start a run at once. **Edit** changes a plan and asks for your panel password, because a plan that keeps fewer backups deletes the older ones at its next run. **Delete** asks for the password too, and stops the plan. Its backups stay on the destination, but the panel can't restore them afterwards. Restore what you need first.

#### Change a plan's destination

Restore what you need first. A new destination is for new backups only. The ones made so far stay at the old destination, and the panel can't restore them while the plan uses the new one. After a while it stops listing them.

To restore one of them later:

1. Press **Edit** on the plan. Choose the old destination, and in the same save set **Keep the last** to 365, the most it takes. With a lower number, the plan's next runs can delete the backup you want.
2. If the backup isn't under **Runs**, wait until after 04:30 UTC. The panel then reads the destination and lists it again, as **Found on the destination**.
3. Restore it, then set the plan to the new destination again, with the keeps you had.

If you changed a destination before v1.1.0, the plan still sends to the old one: see [Upgrades](upgrades.md#v110).

### Read the runs

The **Runs** table shows each run's **Plan**, **Status**, **Size** and **Started** time. The status is **Running**, **Succeeded** or **Failed**. A run is **Failed** when any part of it failed. The text under the status names the failed parts first, then says why. A run says whether it was started **On schedule** or **Started here**, or that the backup was **Found on the destination** (it has no run record). Press **Log** to read the end of the run's log.

### Restore

On a run, press **Restore**. A failed run has the button too when its backup holds a site's files or a database, and offers only what was saved.

1. Under **What to restore**, pick **Database *name*** or **Files of *site***.
2. For a database, type the **New database** name. Zimam adds the site's prefix, as on the [Databases](databases.md) page. The backup is restored into this new database.
3. For files, the page tells you where they go: `/home/s_<site>/restores/<backup>/`. Move what you need from there. Zimam never restores over the live site. Links that point outside that folder, such as Laravel's `public/storage`, are left out, and the site's **Backups** tab lists them.
4. Press **Restore**.

To replace an existing database, press **Restore over…**. Pick the part and the **Database to replace**, confirm with your panel password, and press **Replace the database**. Each table, view, routine and event in the backup replaces the one of the same name. What the backup doesn't hold, such as a table made after the backup, stays. This cannot be undone. If the database holds a view, routine or event that MySQL's root made, the restore is refused before anything changes, because it can't replace that object: restore into a new name, or drop the object as root first.

A database restore runs as the target database's definer account: a MySQL account named `zimam_d_` and 24 hex digits, which belongs to that database. It has rights on that database only, nothing global, and only root on the server can log in as it. The backup's views, triggers, stored routines and events are restored with the definer account as their definer, in place of the account that made them. Triggers, events, and views and routines with `SQL SECURITY DEFINER` run as it; an `SQL SECURITY INVOKER` one runs as whoever uses it (see below). While the database holds any of them, Zimam keeps the definer account, locked. The restore's log names it and says how many objects it owns. Dropping the database drops its definer account too.

**What the site can do with restored objects.** The site's MySQL user can read the restored views, fire the triggers, call the routines, use `CREATE OR REPLACE VIEW`, turn events off and drop any of these objects. It can't use `ALTER VIEW` on a restored view (error 1227), and it can't see a restored routine's code: `SHOW CREATE PROCEDURE` shows `NULL`. Laravel's `php artisan schema:dump` runs `mysqldump --routines` as the site's user, so it fails on a restored routine. To fix it, drop the routine and create it again as the site's user, for example with a migration.

**Events.** An event that was on in the backup is on after the restore, and starts at once, also in a copy restored under a new name. It can only reach that copy. To turn one off, run `ALTER EVENT <name> DISABLE;` as the site's user. A one-time event whose time has passed isn't restored. Events are restored before routines and views, so an event can run before something it needs exists; a repeating one works at its next run.

**Objects that use another database.** The definer account has rights on the target database only, so a view, trigger, routine or event that uses another database can't work after a restore, even if both databases belong to the site. A view of another database makes the restore fail, and the log says the backup holds something that reaches outside the database. A trigger, routine or event like that is restored and fails when it runs. Such a trigger makes every write to its table fail until you drop it, or create it again as the site's user. The same happens when an object names its own database, such as `s_shop_main.log`, and you restore it under another name.

**Look at a restored copy as the site's MySQL user**, not with `sudo mysql`. A routine or view with `SQL SECURITY INVOKER` runs with the rights of whoever uses it, so as MySQL's root it can change any database.

Follow a restore on the site's **Backups** tab. It lists the plans that include the site, their runs, and its recent restores.

### Restore the panel

A run whose plan included the panel's database has a `panel` part. On **Backups**, under **Runs**, a run that saved that part has **Restore the panel**, also when another part of the run failed. The site's **Backups** tab doesn't offer it. The server must still have its own record of the run. It keeps the record as long as the backup is on the destination and its plan exists. Before v1.1.1 it deleted the record after **Keep logs for** (14 days by default), and a deleted record doesn't come back. A run without a record still shows the button, but the restore is refused with "This server no longer has its record of backup ...". So is a run that was **Found on the destination** and has no record.

1. Press **Restore the panel** on the run. The dialog says what comes back, and that the panel is offline for about a minute.
2. Enter your panel password under **Current password** and press **Restore the panel**.
3. A progress page follows the job's log. When the swap is done it shows **The panel is restarting…** and opens the login page as soon as the panel answers.
4. Log in with the password and the two-factor code you had **at the time of the backup**. Every session ends, yours too, and so does every login that **Remember me** kept. If you no longer have that password or device, see [Recovery](recovery.md#get-a-new-setup-link).

**What comes back, and what doesn't.** The panel's own data goes back to how it was: settings, notification channels, deploy history, your account, password and 2FA. The server is not touched. Sites, databases, PHP versions, services, backup destinations, backup plans and backup runs stay as they are on the server now, and the panel takes them from the server, so a site or plan made after the backup is there and one deleted since is gone. A plan's sites and databases are the server's too. The panel never held a destination's access keys or encryption keys: they stay on the server, so a destination taken from the server works as it is, and **Show keys again** still shows its keys. The panel's job queue, cache and sessions start empty. Every [AI tool](ai-access.md) is disconnected, and AI access is on or off as it was at the time of the backup.

Each site's webhook secret, deploy URL and password users stay the ones from just before the restore, so one you replaced or removed after the backup doesn't come back. Zimam compares the two databases by site name. A site made, or first connected to its repository, after the backup also keeps its deploy key and deploy settings, if the database from just before the restore has it with the repository the server has. Two cases differ. If the database from just before the restore can't be read, the backup's ones are used, and the banner says so. If the site's repository on the server is neither the one in the backup nor the one in the database from just before the restore, the site gets a new webhook secret and deploy URL. So does a site with no repository in the backup, unless that database has it with the server's repository. That can happen when that database can't be read, and after an undo.

Your [connected GitHub accounts](github.md) stay the ones from just before the restore too. An account you connected after the backup stays connected, and one you disconnected after it doesn't come back. A site that deploys through GitHub now still does so after the restore, also when the backup is from before that. If its account isn't connected any more, connect the account again on the **GitHub** page, and the site can deploy again. The restore itself doesn't contact GitHub. If the database from just before the restore can't be read, the backup's accounts are used, and the banner names them. Look at the **GitHub** page then: opening it asks GitHub how each account stands. If GitHub no longer has the connection, connect the account again there. If you had disconnected an account since the backup, disconnect it again.

**The banner.** After a restore, the panel shows a banner that names the backup and lists what it took from the server. You can't dismiss it. It stays until the next restore. Expect lines like these:

- A site added from the server, removed because it isn't on the server any more, or updated to match the server.
- A site's repository added from the server **with a new webhook secret and deploy URL**. Open the site's **Deployments** tab, connect the repository again, regenerate both, and update them at GitHub. Until then its pushes don't deploy.
- A site that has a new webhook secret and deploy URL because it deploys from another repository than in the backup, and the current ones aren't known. Regenerate both on its **Deployments** tab, and update them at GitHub.
- A site that keeps the webhook secret and deploy URL, or the password users, from just before the restore, because the backup had others, none, or another repository. You don't need to do anything.
- The webhook secrets, deploy URLs and password users couldn't be compared, so they are the backup's. If you replaced or removed one after the backup, do it again.
- A site that deploys with a deploy key that the panel doesn't know. Save its repository again on its **Deployments** tab, and check that GitHub has the key shown there.
- A site that went back to a deploy key, where the key shown may be an old one. Save its repository again on its **Deployments** tab, and check that GitHub has the key it then shows.
- A GitHub account that keeps its connection from just before the restore, or one that isn't brought back because it wasn't connected any more. You don't need to do anything.
- A GitHub account that is connected as in the backup, because the panel couldn't read whether it still was. Check it on the **GitHub** page.
- A site that deploys through GitHub and has a new deploy URL, because the current one isn't known. If something calls the deploy URL, regenerate it on the site's **Deployments** tab and use the new one. If its repository was added from the server, check its deploy settings there too: they are the defaults, with **Auto-deploy** off.
- A worker or cron job that wasn't added because its command couldn't be read from the server. Add it again.
- A password-protected site whose users stay on the server. Add them again on its **Security** tab before you change its settings.
- A PHP version or a service that was added or removed to match the server, and how many backup runs were taken from the server.
- A backup destination or plan added from the server, removed because it isn't on the server any more, or updated to match the server.

**Undo.** The banner has **Undo restore**. Zimam keeps the panel's database from just before the restore as `before-<time>.sqlite` in the panel's restore folder (see [Paths](../reference/paths.md)). **Undo restore** asks for your password and puts that database back, with the same offline minute and the same reconcile with the server. It disconnects every [AI tool](ai-access.md) too, and AI access is on or off as in that database. Log in with the password and 2FA that were in use just before the restore. An undo compares nothing: the webhook secrets, deploy URLs, password users and connected GitHub accounts are the ones in the database it puts back. If you replaced or removed one between the restore and the undo, do it again. After an undo the banner offers **Undo restore** again, and pressing it goes forward to the database you restored. Only one database is kept, so an undo works until the next restore, which replaces the kept database. After an undo, or when the database from just before the restore couldn't be read, the deploy key shown on a site's **Deployments** tab can be an older one, and saving the repository again shows the current one.

**What Zimam checks first.** All of this happens before the panel stops. If a check fails, nothing changes.

- The part must match the SHA-256 and size that this server recorded when it made the backup. Zimam doesn't rely on the backup's own manifest here, because someone who can write to the destination can change both.
- The database must come from this panel: its admin's 2FA secret and its other encrypted values (notification channels, repository tokens) must open with this panel's key. The key, `APP_KEY`, and the panel's `.env` are never in a backup. A backup made by another install is refused, and this version restores a backup only on the server that made it. See [Recovery](recovery.md#restore-the-panels-database-by-hand).
- The database's admin must have a 2FA secret. A backup made before 2FA was set up is refused: restore a newer one.
- The backup must come from this release or an older one. If a newer Zimam made it, upgrade first.
- `/home/zimam` needs room for the copy and for the database that is kept.

Zimam then migrates the copy to this release's tables, keeps the current database, stops the panel's queue and scheduler, takes the panel down, reloads its PHP and waits up to 20 seconds for requests in flight to finish, swaps the database, takes sites and services from the server, brings the panel up and waits for it to answer. If a step fails after that point, the database from before is put back and the log says why. If the agent or the server stops in the middle, the agent puts it back when it starts and in its maintenance runs. Until it has, upgrades and rollbacks are refused with "A panel restore didn't finish", and other panel restores with "The last panel restore was cut short". If the message stays, see [Clear a panel restore that didn't finish](recovery.md#clear-a-panel-restore-that-didnt-finish).

A panel restore runs alone: it is refused while another job runs, and every other job is refused while it runs. A backup run that reaches its panel part waits for it.

## What Zimam changes on the server

| What | Where |
|---|---|
| rclone, pinned to version 1.76.0 | `/usr/local/lib/zimam/rclone/rclone-1.76.0` |
| Destinations and their secrets | `/etc/zimam/backup/rclone.conf` |
| A destination's SFTP key and pinned host key | `/etc/zimam/backup/<destination>.key`, `.key.pub`, `.known_hosts` |
| Destinations and plans (no secrets) | `/var/lib/zimam/backups/destinations.json` and `plans.json` |
| A run's record | `/var/lib/zimam/backups/<plan>/runs/<backup>.json` |
| A run's log | `/var/log/zimam/backups/<plan>/<backup>.log` |
| A plan's timer and service | `/etc/systemd/system/zimam-backup-<plan>.timer` and `.service` |
| A panel restore's work folder, with the database kept from before | `/home/zimam/panel/shared/restore/` |
| The last panel restore's record | `/var/lib/zimam/panel-restore.json` |

`/etc/zimam/backup` is readable by root only, because it holds every destination's secrets.

Zimam downloads rclone the first time it runs it. It checks the download against SHA-256 values built into the agent and keeps the binary. The server needs to reach `downloads.rclone.org` once.

Each destination becomes two rclone remotes in `rclone.conf`: one for the S3 or SFTP storage, and an encrypting `crypt` remote on top. The S3 remote uses the provider setting "Other" and does not check or create the bucket. The SFTP remote needs only the SFTP service on the server, not a shell.

Backups sit on the destination as `<folder>/<plan>/<backup>/`, with one object per part, all encrypted. The backup's name is its start time in UTC, such as `20270115T020000Z`.

### The schedule

Each plan has a systemd timer. It runs `/usr/local/sbin/zimam-agent backup run <plan>`. See [Command line](../reference/cli.md).

- The time is in the server's time zone.
- `Persistent=true`: a run missed while the server was off happens when it comes back.
- `RandomizedDelaySec=300`: each run starts up to 5 minutes late.
- An hourly plan runs at the start of each hour.
- A scheduled run that starts while another run of the same plan is going waits up to a minute for it, and is then skipped.

The run's service has `MemoryMax=1G`, `TimeoutStartSec=6h`, `Nice=10` and idle I/O priority, so a backup does not slow your sites. The backup streams to the destination, so memory use does not grow with the backup's size, only with the number of files in one folder. If a program that reads a part runs out of memory, that part fails and the run goes on (`OOMPolicy=continue`).

### Retention

After a run that saved every part, Zimam deletes the backups the plan no longer keeps. It keeps:

- the newest **Keep the last** backups;
- the newest backup of each of the last *n* days, *n* weeks and *n* months, as you set them, counting only days, weeks and months that have a backup.

A backup whose run failed can lack a part. It doesn't count as a copy of that part: for each part of the backup just made, Zimam also applies these rules to the backups that hold it. So a site that failed for a week keeps its older copies, and for a while the plan can hold a few more backups than you set.

After a run with a failed part, Zimam deletes nothing. The backups add up on the destination until a run saves every part, so fix what makes a run fail.

Days, weeks (ISO weeks) and months are in UTC. Zimam also deletes incomplete backups older than a day. If pruning fails, the backup is still whole, the error is only logged, and the next run tries again.

A backup stays in the **Runs** table for as long as it exists on the destination, and its sites' files and databases can be restored for as long. The panel's database can be restored only while the server has its own record of the run, which it keeps as long as the backup and its plan: see [Restore the panel](#restore-the-panel). Once a backup is gone and older than **Keep logs for**, the plan's next successful run deletes its record. If you delete the plan, the records older than that go within 15 minutes. Once a day, at 04:30 UTC, Zimam reads each plan's backups from its destination. A run whose backup is gone, and which is older than **Keep logs for** under **Settings** (14 days by default), is removed from the table. If the destination answers with no backups at all, Zimam removes nothing, so if you empty a destination yourself, the old rows stay until the next successful run. A backup on the destination that has no row is added, with the trigger **Found on the destination**. It shows as **Succeeded** even if a part of its run had failed, because a backup lists only what it holds. A plan can have so many backups that the server can't list them all in one answer (see [Limits](../reference/limits.md#backups)). Then the oldest are left out, and rows older than the oldest one in the list stay as they are. If Zimam can't read a plan's list that day, it changes nothing for that plan and tries again the next day. Failed runs that saved nothing are removed after **Keep logs for**.

The run log files follow **Keep logs for** too, except the log of a run that saved the panel's database: it stays with the run's record. A run whose log was deleted says so, and you can still restore its sites' files and databases. The first daily read after an upgrade from 0.8.0 or earlier runs at the next 04:30 UTC, and brings back the rows that were removed before. Only a backup older than a day is added this way. A younger one gets its row from the normal sync.

When you delete a site, it is removed from the plans, and its backups stay. When you delete a database, it is removed from the plans.

## Limits and defaults

See also [Limits](../reference/limits.md) and [Paths](../reference/paths.md).

**Names**

- A destination or plan **Name** is 2 to 24 lowercase letters, digits or hyphens. It starts with a letter and does not end with a hyphen. You cannot change it later.

**Destination fields**

| Field | Rule |
|---|---|
| **Endpoint** | `https://` and a lowercase host name, with an optional port, and nothing else |
| **Region** | 1 to 32 lowercase letters, digits or hyphens |
| **Bucket** | 3 to 63 lowercase letters, digits, dots and hyphens, by S3's naming rules; not shaped like an IP address |
| **Folder in the bucket**, **Folder** | at most 128 characters: lowercase folder names (letters, digits, `_` and `-`) joined by single slashes, no dots; optional |
| **Access key ID**, **Secret access key** | 1 to 256 letters, digits or `/ + = _ . -` |
| **Host** | a lowercase host name, or an IP address in its usual written form; at most 253 characters |
| **Port** | 1 to 65535. The form starts at 22. |
| **User** | up to 32 lowercase letters, digits, underscores or hyphens, starting with a letter or underscore |
| **Host key fingerprint** | the `SHA256:` form that `ssh-keygen -l` prints; optional |

**Plans**

| Setting | Rule or default |
|---|---|
| Sites per plan | at most 50 |
| Databases per plan | at most 100 |
| **Keep the last** | 1 to 365. The form starts at 7. |
| Daily, weekly and monthly keeps | 0 to 365. They start at 0. |
| **Time** | 24-hour `HH:MM`. The form starts at `02:00`. |
| **Day** | Monday to Sunday. The form starts at Sunday. |

**Runs and restores**

- A run may take up to 6 hours, all its parts together. Each part gets at least half of an equal share of that time, and more when other parts need less. A part that takes longer fails, and the other parts are kept. Give a very large site a plan of its own, so it can use nearly all of the 6 hours.
- A restore may take up to 6 hours.
- A files restore refuses an archive of more than 1 TiB or 10 million entries.
- The **Log** button shows the last 64 KiB of the run's log.
- Zimam checks each part's hash before it writes anything on a restore: a site's files or database against the backup's manifest, the panel's database against the server's own record of the run.

## What to do when it fails

**Test fails.**
The row's details show the error. Check the endpoint, region, bucket and keys for S3. For SFTP, check the host and port, the user, and that the public key is in the login's `authorized_keys`. If the SFTP server's host key changed, **Test** fails on purpose, to guard against a server in the middle. If the new key is genuine, pin it with **Edit**: see [Edit a destination](#edit-a-destination).

**A destination shows Failed.**
The save did not finish, and nothing was left on the server. Press **Dismiss** and add it again.

**A run fails.**
The text under its status in the **Runs** table names the parts that failed and says why. Its **Log** has the details. The other parts were saved: press **Restore** on the run to use them. If the text doesn't say that the rest was backed up, the run saved nothing, and its files are deleted from the destination. If Zimam could not delete them, the next run that saves every part deletes them, once they are a day old. See [Troubleshooting](troubleshooting.md).

**"This plan is already running."**
A run of that plan is going, from the timer or from **Run now**. Wait for it to finish.

**"... has nothing left to back up."**
Every site and database of the plan was deleted, and the panel's database is not in it. Edit the plan.

**"the database ... has ... event(s) whose code, name or comment has ;;".**
`mysqldump` never finishes dumping such an event, so the run leaves that database out and is marked failed. The plan's other parts are saved. The database gets no backup until the event is fixed. Find the event as the site's MySQL user: `SELECT event_name FROM information_schema.events WHERE event_schema = '<database>' AND (INSTR(event_name, ';;') OR INSTR(event_definition, ';;') OR INSTR(event_comment, ';;'));`. Change its code or comment so it has no `;;` (for example `; ;`), rename it, or drop it with `DROP EVENT`. Then press **Run now**.

**"it took longer than the ... this run had for it".**
The part used up its share of the run's time (see [Limits and defaults](#limits-and-defaults)), so the run left it out. Move the site or database to a plan of its own, which gives it nearly all of the 6 hours. If it fails there too, read the run's **Log**: something may hang, or the destination may be slow.

**"... killed by a signal, as happens when memory runs out".**
The program that read the part was ended, most often because it used up the run's 1 GB of memory. The other parts are saved. The usual cause is one folder with millions of files, such as a cache or a session folder. Delete what the site doesn't need, or spread the files over subfolders. Then press **Run now**.

**A run says "the run stopped before it finished".**
The server stopped, or the run was killed. Zimam marked the run failed the next time the plan ran.

**A run says "The server has no record of how this run ended."**
The panel still showed the run as running, but the server has no record of it any more. If its backup is whole, the daily read of the destination brings it back once the backup is a day old.

**A restore is refused.**
The message says why. Common cases: the target database name already exists; the files folder `~/restores/<backup>` is already in the site's home, so move or delete it first; the site has a job that is not finished; the part's site no longer exists.

**"backup ... doesn't exist or isn't complete".**
The backup isn't on the destination any more, or its run never finished. A failed run made before v0.9.2 can still offer **Restore**, but its files were deleted. Nothing was changed. Pick another run.

**"This backup was made by another Zimam install ..."**
The database in that backup has values sealed with another panel's key, so this panel can't open it. A backup is restored only on the server that made it. See [Recovery](recovery.md#restore-the-panels-database-by-hand).

**"This backup can't be checked: it was made before 2FA was set up ..." or "... holds no admin account".**
Nothing in the backup proves it came from this panel, or it has no account to log in with. Restore a newer backup of the panel.

**"The panel was not restored: ..." right after you press the button.**
The message says why. Common cases: another job is running (wait for it), an upgrade or rollback is running, an earlier panel restore was cut short and the agent hasn't put the database back yet, or the server has no record of the run: it was deleted before v1.1.1, or when the backup or its plan went away, or this server never had one. Restore a newer backup; see [Restore the panel](#restore-the-panel).

**A panel restore stopped and says the panel stays as it was.**
The log on the progress page names the step. Zimam put the database from before back. Fix what the log says, such as free disk space, and try again.

**The restore page keeps saying the panel is restarting.**
Give it a few minutes: the swap, the reconcile and the health check take a while. If the login page never opens, see [Troubleshooting](troubleshooting.md#the-panel-says-it-cant-reach-the-agent) and [Clear a panel restore that didn't finish](recovery.md#clear-a-panel-restore-that-didnt-finish).

**The restore page says the panel doesn't let your address in.**
The database that the restore or undo put in has its own list under **Allow the panel only from these addresses**, and your address isn't on it. The page keeps trying, because the database from before comes back if the restore stops. If nothing changes within a few minutes, empty the list with `sudo zimam-agent panel setup-link --clear-ip-allowlist` on the server; see [Recovery](recovery.md#get-a-new-setup-link).

**You lost the encryption keys.**
Without the keys, nobody can read those backups, Zimam included. While the server still has the destination, press **Show keys again** and store the keys safely. If both the keys and the server are gone, the backups cannot be recovered.

**You want to know when a backup fails.**
Add a channel for the **Backups** event: see [Notifications](notifications.md).

Last checked against v1.1.2.
