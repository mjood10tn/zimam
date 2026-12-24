# Databases

Zimam installs MySQL on your server and gives each site its own databases and its own MySQL user.

## What it does

- Installs MySQL 8.4 from Ubuntu's archive, with Zimam's settings.
- Creates and deletes databases for a site.
- Gives each site one MySQL user. The user can reach that site's databases and no others.
- Makes a new password for that user and, if you want, writes the connection into the site's `.env`.

MySQL listens on this server only. You reach it from a site at `127.0.0.1`, port `3306`.

## Panel steps

### Install MySQL

1. Open **MySQL** in the panel menu.
2. Press **Install MySQL**, then **Install**.
3. Follow the job under **Jobs**. It can take a few minutes.

The page shows the **Install MySQL** button only while MySQL is not installed. The panel has no action to uninstall MySQL.

### Create a database

1. On the **MySQL** page, press **Create a database**.
2. Pick the **Site**. Only sites that are ready are listed.
3. Type the **Name**. Zimam adds the site's prefix in front of it.
4. Press **Create**.

The table lists every database with its **Database** name, **Site**, **Size** and **Status**. The status is **Creating**, **Active**, **Deleting** or **Failed**. Sizes come from MySQL's own statistics and can lag a little.

### Give a site a user and a password

1. Open the site, then its **Database** tab.
2. Press **Set password**. Later you press **Rotate password** instead.
3. Confirm with your panel password and press **Make a new password**.
4. Copy the new password. The panel shows it once and does not keep it.
5. To put the connection in the site's `.env`, choose the **Database to use as DB_DATABASE** and press **Write to .env**.
6. Press **I have saved it**. The password is gone from the page.

**A new password closes the site's open connections.** MySQL checks a password only when a connection opens, so Zimam closes the connections that were made with the old one. Web requests open a new connection each time. Queue workers and other programs that keep a connection open must connect again, with the new password. **Write to .env** puts it in the `.env` and restarts the site's workers. If the site caches its config, as Zimam's Laravel deploy script does, deploy it next: until then the site and its workers use the old password.

**Write to .env** sets these keys and leaves every other line alone: `DB_CONNECTION`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME` and `DB_PASSWORD`. For what saving the `.env` does to the site's workers and its cached config, see [Edit the `.env`](laravel.md#edit-the-env).

### Delete a database

1. On the **MySQL** page, press **Delete** on the row.
2. Confirm with your panel password and press **Delete database**.

The database and all its data are deleted. This cannot be undone. Back it up first: see [Backups](backups.md). Zimam also closes every open connection of the site's MySQL user, so a request or worker that uses another of the site's databases can see one lost connection, and connects again.

A row with the status **Failed** has no database behind it. Press **Remove from the list** to clear it.

When you delete a site that still has databases, the delete form asks you to tick **Also delete its databases**. Without it, the site is not deleted.

## What Zimam changes on the server

| What | Where |
|---|---|
| The package | `mysql-server`, run by the `mysql` systemd unit |
| Zimam's MySQL settings | `/etc/mysql/mysql.conf.d/zz-zimam.cnf` |
| Record that MySQL is installed | `/var/lib/zimam/services.json` |
| A site's list of databases and its user | the site's state file under `/var/lib/zimam/sites/` |

Zimam's settings file turns these on:

- `bind-address = 127.0.0.1`, so MySQL accepts local connections only.
- `mysqlx = OFF`, `local_infile = OFF`, `skip_name_resolve = ON`, `disable_log_bin`.
- `secure_file_priv = /var/lib/mysql-files`.
- `innodb_buffer_pool_size` of a quarter of the server's memory, at least 128 MiB and at most 4096 MiB.

The file starts with "Managed by Zimam. Changes here are overwritten." Do not edit it.

Zimam checks the file before it keeps it. It runs `mysqld --validate-config`, restarts MySQL (waiting at most 2 minutes), and compares the values MySQL reports with the file. If any step fails, the old file comes back and MySQL restarts again.

The agent talks to MySQL as MySQL's `root` over the local socket (`auth_socket`). It makes sure `root` logs in that way before it changes anything else.

### Databases and users

- Every database is created with the character set `utf8mb4` and the collation `utf8mb4_0900_ai_ci`.
- The database user is called `s_<site>`, with the site's name as written (hyphens stay).
- Each user is two MySQL accounts, one for `localhost` and one for `127.0.0.1`, with the same password.
- The user gets every privilege on each of the site's databases and nothing global.
- The user starts locked, with no password. It works only after you set a password.

## Limits and defaults

See also [Limits](../reference/limits.md) and [Paths](../reference/paths.md).

**Database names**

- Every database name starts with the site's prefix: `s_`, the site's name with each hyphen turned into an underscore, and `_`. For the site `my-shop` the prefix is `s_my_shop_`.
- The part you type must start with a lowercase letter or a digit. After that it may hold lowercase letters, digits and underscores.
- The whole name is 1 to 64 characters: lowercase letters, digits and underscores, starting with a letter.
- MySQL counts each underscore twice in a grant, so the name's length plus its underscores may be at most 64.
- These names are reserved: `mysql`, `sys`, `information_schema`, `performance_schema` and `zimam`.
- A name that another site's longer prefix also fits belongs to that site. For the sites `shop` and `shop-x`, the name `s_shop_x_main` belongs to `shop-x`, and `shop` cannot create it.

**Passwords**

- The panel makes the password. It has 24 to 64 letters, digits, underscores or hyphens.

**Defaults**

- MySQL buffer pool: a quarter of the server's memory, between 128 MiB and 4096 MiB.
- Install job time limit: 900 seconds, which includes the package download.

## What to do when it fails

**The install fails.**
Open the job under **Jobs** and read its log. If the packages went in but Zimam's settings did not, the log says: "MySQL is installed with the package's own settings and is not recorded as installed yet; running the install again continues from here." Press **Install MySQL** again. Running it again is safe.

**A database shows Failed.**
The error is under the database name. A failed create leaves no database, so press **Remove from the list**, or create the same name again. Creating a name again also takes over an empty database that an earlier try left in MySQL.

**"A database named ... already exists in MySQL with content in it, and no site lists it, so Zimam won't use it."**
Zimam never takes over a database that holds data. Pick another name, or remove that database by hand if you know it is not needed.

**"Install MySQL first."**
The site's **Database** tab needs MySQL. Install it from the **MySQL** page.

**Setting a password fails.**
Zimam refuses to hand out a MySQL account that holds more than the site's own privileges. This can happen if someone changed the account by hand. The old password, if there was one, keeps working. Remove the extra privileges in MySQL and try again.

If the job says that the new password is in force but the open connections could not be closed, press **Rotate password** again. The password of the failed try was never shown.

**Deleting a database fails.**
The database stays in the list, with the error under its name. The site's user may have lost its access to it already. Press **Delete** again to finish.

**The Delete button is disabled.**
The site has a job that has not finished. Wait for it. The button's hint reads "Wait for this database's current job to finish." If the hint reads "Paused until the agent answers.", the agent is not reachable: see [Troubleshooting](troubleshooting.md).

**"Zimam could not read whether MySQL is installed."**
The agent did not answer. Try again in a moment. If it keeps happening, see [Troubleshooting](troubleshooting.md).

Last checked against v0.9.2.
