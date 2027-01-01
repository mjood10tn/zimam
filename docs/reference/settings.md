# Settings

The main settings you can change in the panel, with their ranges and defaults. The guide pages cover the rest. A default is what the panel shows until you save a change; the panel never writes a default back on its own.

## Panel settings

### Settings page

| Setting | Range | Default | Notes |
| --- | --- | --- | --- |
| Keep logs for | 1 to 365 days | 14 | Sent to the agent, which applies it to Zimam's logs. It also sets how long a failed backup run that saved nothing stays, and how long the log of a backup run stays, unless the run saved the panel's database. A backup that exists on its destination stays in the Runs table whatever its age. See [Backups](../guide/backups.md#retention). |
| Keep the audit log for | 1 to 3650 days | 365 | The audit log has its own retention. |
| Logs per site, at most | 1 to 100 GiB | 5 GiB | The most one site's logs may take. |
| Time zone | Any time zone the server's PHP knows | UTC | Changes only how the panel shows times. The panel keeps storing UTC. |
| Allow the panel only from these addresses | Up to 100 addresses or CIDR ranges, one per line | Empty (every address may reach the panel) | Saving a change asks for your password. The addresses AI apps call stay open to every address while [AI access](#ai-access) is on. If the list leaves out your own address, the panel asks you to confirm. From 0.8.1, `GET /up` from the server itself always passes, so `zimam-agent panel setup-link` and the upgrade health check work with any list. Rolling back to 0.8.0 still needs `127.0.0.1` in the list. |

Each section has its own save button and saves only itself. The three log settings are one request to the agent. The time zone and the allowlist are kept in the panel only.

A [panel restore](../guide/backups.md#restore-the-panel) brings what the panel keeps back to the backup's day, the IP allowlist and whether AI access was on included, and leaves the server as it is. It disconnects every AI tool, and turns **Connect private repositories without asking** off. Each site's webhook secret, deploy URL and password users stay the ones from just before the restore, if Zimam can read that database. The log settings, Cloudflare mode and the fail2ban never-ban list can differ from what the server uses: check them and save them again. If the restored allowlist locks you out, see [Recovery](../guide/recovery.md#get-a-new-setup-link).

### AI access

On the **AI access** page, not under **Settings**. See [AI access](../guide/ai-access.md).

| Setting | Range | Default | Notes |
| --- | --- | --- | --- |
| Access for AI tools | On or off | Off | Turning it on needs HTTPS and your password. Turning it off disconnects every tool. |
| A tool's boxes | **Read** and, where something can change, **Write**, for each of 17 rows, or 18 on a panel that has the **GitHub** page | **Read** everywhere except **Environment (.env)** and **GitHub repositories**, no **Write** | Set when you connect the tool. Adding access asks for your password. |
| Connect private repositories without asking | On or off | Off | Only on a panel that has the **GitHub** page, and while AI access is on. Turning it on asks for your password. Off, a tool always asks you before it connects a private repository through GitHub. Turning AI access off, an account recovery and a panel restore turn it off. |
| A tool's name | Up to 64 characters | The name the app gives | Change it with **Rename**. |

Finished requests and disconnected tools are deleted after the audit log's retention.

### Notifications

The SMTP server that email notifications use. It is empty until you set it.

| Setting | Range | Default |
| --- | --- | --- |
| Host | Up to 253 characters | None |
| Port | 1 to 65535 | 587 |
| Security | `starttls`, `tls` or `none`. With `starttls` and `tls`, mail is sent only over TLS. `none` is accepted only for a host on a private network, without a username or password. | `starttls` |
| Username | Up to 254 characters | None |
| Password | Up to 254 characters. Kept encrypted. Asked for again when the host or port changes. | None |
| From address | A valid email address, up to 254 characters | None |

### Updates

| Setting | Range | Default |
| --- | --- | --- |
| Automatic patch updates | On or off | Off |
| Window start | `HH:MM`, 24-hour, in the server's time zone | `03:00` |
| Window length | 1 to 12 hours | 2 |
| Release channel | Stable releases, or pre-releases too | Stable releases |

## Server settings

### SSH

The form starts from the settings `sshd` uses now. If Zimam can't read them, the form says so and shows the settings you last kept, or the defaults below.

| Setting | Range | Default |
| --- | --- | --- |
| Password login | On or off | On |
| Root login | `prohibit-password` or `no` | `prohibit-password` |
| Ports | 1 to 4 distinct ports, each 1 to 65535, not 80 or 443 | 22 |
| Maximum authentication tries | 1 to 10 | 6 |
| Login grace time | 10 to 600 seconds | 120 |

### fail2ban

Each jail has its own settings. The ban and find times are shown in minutes.

| Jail | Enabled | Retries | Find time | Ban time |
| --- | --- | --- | --- | --- |
| `sshd` | On | 5 | 10 minutes | 60 minutes |
| `zimam-panel` | On | 5 | 10 minutes | 60 minutes |
| `zimam-site-auth` | Off | 10 | 10 minutes | 10 minutes |

| Setting | Range |
| --- | --- |
| Retries | 1 to 50 |
| Find time | 1 to 1440 minutes (60 to 86400 seconds) |
| Ban time | 1 to 43200 minutes (60 to 2592000 seconds) |
| Addresses no jail bans | Up to 100 addresses or CIDR ranges, one per line. The form offers your own address until you save. |

### Cloudflare mode

| Setting | Default |
| --- | --- |
| Cloudflare mode | Off |
| Restrict the origin to Cloudflare | Off. It counts only while Cloudflare mode is on. |

### Operating system updates

| Setting | Range | Default |
| --- | --- | --- |
| Automatic updates | On or off | On after a new install |
| Automatic reboot | On or off | Off |
| Reboot time | `HH:MM`, 24-hour, in the server's time zone | `03:30` |

## Site settings

| Setting | Range | Default |
| --- | --- | --- |
| Releases kept | 1 to 20 | 5 |
| Extra domains | Up to 20. All of them redirect to the main domain, or all serve the site | None; they redirect |
| Queue worker processes | 1 to 10 | 1 |
| Queue worker memory | 64 to 4096 MB | 512 |
| Queue connection | 1 to 32 characters: lowercase letters, digits, `_` and `-` | empty: the app's own `QUEUE_CONNECTION` |
| Backup plan: backups to keep | 1 to 365 | 7 |

Leave the connection empty to use the one in the app's `.env` (`QUEUE_CONNECTION`), or name a connection from its `config/queue.php`, such as `database` or `redis`. A worker saved with `default` by Zimam 0.8.0 keeps it: clear the field and save to fix it. See [Queue workers](../guide/workers.md).

The [limits page](limits.md) lists the other bounds, and [Agent commands](commands.md) lists the schema rules for each command (the agent also applies checks a schema cannot express, such as the ban on SSH ports 80 and 443).

Last checked against v1.1.1.
