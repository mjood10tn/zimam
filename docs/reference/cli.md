# Command line

Run `zimam-agent` as root on the server. The exception is `as-user`: the agent starts it as the `zimam` user or a site user, and nobody runs it by hand. The binary is `/usr/local/sbin/zimam-agent`.

Most subcommands are run by something else: systemd, Certbot, the installer or the agent itself. The ones you may run yourself are `bootstrap --repair`, `panel setup-link`, `version`, `upgrade` and `rollback`. See [Recovery](../guide/recovery.md) and [Upgrades](../guide/upgrades.md).

Exit codes: 0 means success. 2 usually means a usage error, such as an unknown subcommand or flag. 1 means anything else that failed, and the reason goes to standard error. `version --at-least` also exits 1 when the agent is older than the version you gave.

## Subcommands

| Subcommand | Who runs it | What it does |
| --- | --- | --- |
| `zimam-agent serve` | systemd, through `zimam-agent.socket` | Serves the agent's commands on `/run/zimam/agent.sock`. As it starts, it puts back an upgrade or [panel restore](../guide/backups.md#restore-the-panel) that was cut short. |
| `zimam-agent bootstrap` | The installer | Sets up the server and prints the setup link. With `--repair`, it brings an installed server back to what `/etc/zimam/agent.json` describes. |
| `zimam-agent panel setup-link` | You | Prints a new setup link, and the panel IP allowlist. |
| `zimam-agent hook cert-deployed` | Certbot | Tests and reloads Nginx after a renewal, and records the new expiry. Certbot passes the renewed certificate in `RENEWED_LINEAGE`. |
| `zimam-agent maintenance` | `zimam-maintenance.timer`, every 15 minutes | The periodic housekeeping run. It also puts back an upgrade or panel restore that was cut short. |
| `zimam-agent backup run <plan>` | The plan's systemd timer | Runs one backup plan. When that plan is already running, it waits up to a minute, then skips the run and exits 0. When a part of the backup fails, it keeps the other parts and exits 1. |
| `zimam-agent change revert <id>` | A guarded change's timer | Puts a firewall, SSH or Cloudflare origin change back when you did not confirm it in time. When no change with that id is waiting, it prints `No change <id> is waiting: it was kept, or already reverted.` to standard error and exits 0. |
| `zimam-agent job run <job id>` | A job's own systemd unit | Runs one job. |
| `zimam-agent as-user` | The agent | The helper that does file work and runs programs as a site user or as `zimam`. It refuses to run as root. |
| `zimam-agent version` | You, and the installer | Prints the agent's version. |
| `zimam-agent upgrade <version>` | You | Upgrades Zimam to a signed release. |
| `zimam-agent rollback` | You | Goes back to the release before the last upgrade. |

`panel setup-link`, `hook cert-deployed`, `backup run`, `change revert`, `upgrade` and `rollback` write an audit entry as `cli:root`. `bootstrap` writes one for each step it runs, and `maintenance` writes one when the run changed something.

## Flags

### bootstrap

```bash
zimam-agent bootstrap --panel-domain panel.example.com --email admin@example.com
zimam-agent bootstrap --repair
```

| Command and flag | Meaning |
| --- | --- |
| `zimam-agent bootstrap --panel-domain <fqdn>` | Required. The panel's domain. |
| `zimam-agent bootstrap --email <address>` | Email for the Let's Encrypt account. |
| `zimam-agent bootstrap --php <x.y>` | The default PHP version. It must be a supported version. |
| `zimam-agent bootstrap --version <x.y.z>` | The release to install. It defaults to this agent's own release, so the agent and the panel come from one release. |
| `zimam-agent bootstrap --acme-server <url>` | Use another ACME server, such as Pebble, for tests. |
| `zimam-agent bootstrap --acme-ca-bundle <path>` | A CA bundle file to trust for that ACME server. |
| `zimam-agent bootstrap --yes` | Accepted and ignored. Bootstrap never asks a question. |
| `zimam-agent bootstrap --repair` | Repair an installed server. It takes no other flag or argument. |

Progress goes to standard error. Standard output gets only the setup link, so it is the last line. `--repair` prints no link. With or without `--repair`, `bootstrap` waits while a [panel restore](../guide/backups.md#restore-the-panel) runs.

### panel setup-link

```bash
zimam-agent panel setup-link
zimam-agent panel setup-link --clear-ip-allowlist
```

| Command and flag | Meaning |
| --- | --- |
| `--clear-ip-allowlist` | Empties the panel IP allowlist, so every address can reach the panel again. |

The command first checks that the panel answers over HTTPS, because a link to a panel that does not answer would not open. It waits first while a panel restore runs.

### version

```bash
zimam-agent version
zimam-agent version --at-least 1.0.0
```

| Command and flag | Meaning |
| --- | --- |
| `zimam-agent version --at-least <version>` | Prints nothing. Exits 0 when this agent is that version or newer, and 1 when this agent is older. It also exits 1 when this agent is older than the newest release this server has run (the floor in `release.json`), unless this agent is the installed release. It exits 2 when the argument is not a version or `release.json` is unreadable. The installer uses it so that a re-run never moves a server to an older release. |

### upgrade and rollback

```bash
zimam-agent upgrade <version>
zimam-agent rollback
```

`upgrade` takes one argument, a release version. `rollback` takes none. Both run the same code as the panel's Updates page and print progress on standard error. Both wait while a panel restore runs, and are refused after one that didn't finish. See [Upgrades](../guide/upgrades.md#what-to-do-when-it-fails).

Last checked against v1.1.2.
