# Security model

Zimam splits a server into parts that trust each other as little as they can. This page says where the boundaries are, what an attacker who gets past one of them can and can't do, which risks are accepted, and every connection Zimam makes from your server.

## Who runs what

| Part | Runs as | What it does |
| --- | --- | --- |
| Agent (`zimam-agent serve`) | root | The only part with root. It answers a fixed list of commands on a Unix socket, and keeps its state in files under `/var/lib/zimam/`. |
| Panel | `zimam` | The web interface (Laravel and Filament, on SQLite). It has no sudo. It can only ask the agent. |
| Site user | `s_<name>`, one per site | Runs the site's PHP, its deploys, queue workers and cron jobs. |
| Helper (`zimam-agent as-user`) | the site user | Does every file operation inside a site's home, and runs every program a deploy runs. |
| Installer (`install.sh`) | root | Checks the server, verifies the release (from v0.8.0, before it installs any package), installs the agent from it, then hands over to `zimam-agent bootstrap`. |

## Trust boundaries

### The agent's socket

- The agent listens on `/run/zimam/agent.sock`, owned by `root:zimam-agent` with mode `0660`. Only the `zimam` user is in the `zimam-agent` group.
- On each connection the agent reads the caller's user id from the kernel (`SO_PEERCRED`). It accepts only root and `zimam`, and answers nobody else.

### A fixed list of commands

- The panel can ask only for the commands in the agent's list, such as `site.provision` or `cert.issue`. Each command has typed parameters. See [Agent commands](../reference/commands.md).
- Requests are decoded strictly. Unknown fields, duplicate keys, oversized requests and invalid values are refused, and the refusal is written to the audit log.
- The panel never sends configuration text, shell commands for root, or package names. The agent builds every file, rule and statement itself from validated fields.
- Every command that changes the server is written to `/var/log/zimam/audit.log` (mode `0600`). Parameters marked secret are removed first.

### The helper

- The agent never opens a file inside a site's home (`/home/s_<name>`) or the panel's home (`/home/zimam`) as root. The helper does it, running as the user who owns that home.
- The helper is confined to that home: it opens paths through Go's `os.Root`, so a symlink or `..` can't lead out of it.
- Root never runs a site's code. Git, Composer and the deploy script run as the site user, through the helper.

### Files root reads

- Every configuration file Zimam writes for root or a root service (Nginx, PHP-FPM, systemd units, cron files, APT sources, sshd, fail2ban and others) is rendered by the agent from its own templates.
- Each change is staged and tested first, for example with `nginx -t` or `php-fpm -t`. If the test fails, the old files are put back.
- The commands of queue workers and cron jobs live in scripts inside the site's home, which only the site user runs. Root-owned unit files and cron lines name only those scripts.

### Jobs in their own units

- Every job command runs in its own transient systemd unit, with a memory limit and a time limit. Reads, and three quick commands that change state (`job.cancel`, `change.confirm` and `change.revert`), run inside the agent.
- Jobs on the same subject, such as one site, never run at the same time. A [panel restore](../guide/backups.md#restore-the-panel) runs alone: it is refused while another job runs, and every job is refused while it runs.

### Secrets

- Secrets never go into command-line arguments, which every local user can read. They go through standard input or root-only files.
- A job's parameters are kept in a root-only file until the job ends. A one-use access token is left out of that file: it waits in memory (`/run`, root only), and the job deletes it there before it does anything else. If the server uses swap, that memory can be written to it.
- Git gets such a token in its environment, never in its arguments, its settings or the remote's address. While Git runs, root and the site's own user can read it there. No other site can.
- The audit log and the panel's record of agent calls remove secret parameters.
- MySQL and Valkey passwords are made in the panel, shown once, and never stored or queued. A site's `.env` is read from the server when you open it, and the panel doesn't keep it.
- Backup credentials and encryption keys are kept only in the root-only `/etc/zimam/backup/rclone.conf`.
- The panel encrypts these with its own app key: notification tokens, webhook URLs, the SMTP password, each site's webhook secret, and the private key and webhook secret of each GitHub App it made. It keeps only a SHA-256 hash of the deploy token and of setup tokens.
- A GitHub App's private key never goes to the agent or to a site. Panel backups hold it, encrypted, until they expire, also after you disconnect the account. Zimam can't revoke a leaked key: delete the key or the app on GitHub.
- When you connect an account, GitHub sends your browser back with a one-time code that can be exchanged for the app's key. The code alone is enough: whoever has an unused one can exchange it at GitHub for that key, once, within an hour. The panel also ties the return to your session with a one-use value, which only stops another session from using the panel's callback. The access log leaves the code out. The app's client secret is not kept.

### Panel sign-in

- The admin account is created through a one-time setup link that lasts 60 minutes. The panel stores only its hash.
- Two-factor authentication is required. Sign-in is throttled.
- An optional IP allowlist covers every panel page. Three things are outside it: the deploy hooks under `/hooks/`, because GitHub must reach them; `GET /up` from the server itself (loopback only), which returns no data and is what the upgrade health check asks; and, while [AI access](#ai-tools) is on, the addresses AI apps call.
- The deploy hooks need either GitHub's HMAC-SHA256 signature or the deploy URL's token. They are throttled.

### AI tools

[AI access](../guide/ai-access.md) lets an AI app work on the server over MCP. It is off until you turn it on, and then:

- **How a tool gets in.** You approve it on a page in the panel, behind your sign-in, two-factor code and password. Registration (OAuth with PKCE S256) stores nothing until you approve. Access tokens last 1 hour; a tool unused for 90 days must connect again. Every request checks that the tool is still connected, so **Disconnect** works at once. The signing keys are in `/home/zimam/panel/shared/storage`, readable only by `zimam`.
- **What it may do.** Only the rows you ticked. Most destructive and security-related changes wait for your approval with your password. Some run at once, such as `deploy`, `run_backup` and `cancel_job`. The page is written by Zimam, shows what would change, and runs exactly that or nothing. The agent is unchanged: tools go through the panel, with its checks, and get no power the panel lacks.
- **Less approval on a new site.** On a site it has just created, a tool may connect the repository, set the deploy script and connect the database and cache without asking, until the site is [set up](../guide/ai-access.md#while-the-site-is-being-set-up). A private repository read through the GitHub connection is the exception: it asks, unless you turned that off.
- **GitHub.** No tool can connect or disconnect a GitHub account, or move a site between a deploy key and the GitHub connection. A tool sees the names of your allowed repositories in a list only if you ticked **GitHub repositories**. No tool gets a key, a token or GitHub's numbers for an account or a repository.
- **Reachable from anywhere.** With an IP allowlist, `/mcp`, `/oauth/register`, `/oauth/token` and the `/.well-known/` metadata still answer every address, like the deploy hooks, because AI apps call from their providers' addresses. The pages where you approve stay behind the allowlist.

Know these before you connect one:

- **A tool that can deploy can read that site's secrets.** Deployed code runs beside `.env`. With **Write** for repository and deploys, a tool can read the `.env`, and anything else the site's user can, through the code it deploys, although no tool returns the values. If the tool can also push to your GitHub repository, leave that **Write** off.
- **A tool could put the code of a private repository on a public site.** With a connected GitHub account nobody has to add a deploy key, so a tool that sets up a site can name any private repository you allowed. Whatever the site serves of it is then open to its visitors. What limits it: Zimam asks you before it connects a private repository, and reads from GitHub right then whether it is private. Through the connection, Zimam can read only the repositories you allowed the app on GitHub, so allow only those you deploy. A tool without **Write** for repository and deploys can't connect any. **Connect private repositories without asking** on the **AI access** page takes the first limit away for sites that a tool sets up. It is off by default, needs your password, and goes off when AI access is turned off, at an account recovery and at a panel restore. A repository you make private later stays on the sites that already have it.
- **A deploy script that a tool wrote outlives the site's setup.** It runs at every later deploy. The panel shows it beside the `.env` until you press **I checked it**. Code that already ran may have left something in the site's folders that Zimam can't find, and Zimam can't see a script that points `site/current` at its own copy. Deleting the site is the only sure way.
- **Read shows more than status.** It includes deploy scripts, worker commands and cron commands. Those, logs and job errors can hold passwords that a program or you wrote there. Zimam masks only the tokens in setup links and deploy URLs, and the SMTP username where a mail server's refusal names it.
- **A link to the connect page can come from someone else**, for their own AI account. Connect only what you started yourself.
- **Text in logs can try to steer an AI.** Visitors can write into logs. Approval limits the damage, but actions that run at once remain possible. `cancel_job` is one: it stops any job, also one you approved, such as a restore.
- **A tool can push out old backups.** `run_backup` runs at once, up to once an hour for each plan, and each run deletes what the plan no longer keeps. With **Keep the last** 7 and no daily, weekly or monthly keeps, seven hours of runs can replace every older backup. Give the plan such keeps, or leave **Write** for Backups off.
- **A connected tool's access works from any address**, without the panel's password or two-factor code. Whoever gets into your account at the AI provider has it. Protect that account, and look at when and from where each tool was last used on the **AI access** page.

### A panel database from a backup

[Restore the panel](../guide/backups.md#restore-the-panel) treats the downloaded database as untrusted. The panel names only the plan and the backup. The agent downloads the file itself and checks its size and SHA-256 against its own record of the run that made it, which is kept on the server. A file that was replaced on the destination is refused, even when the backup's manifest there was changed with it. Before the panel stops, a check that runs as `zimam` accepts only a database made of plain tables and indexes, with one admin, whose authenticator secret and other encrypted values open with this panel's `APP_KEY`. No backup holds that key, so someone who has a destination and its keys can't make an admin with an authenticator of their own.

The check doesn't cover what isn't encrypted, such as settings and the password hash: those are as the file holds them. Before the swap, the queue, cache, sessions and unused setup links in the copy are emptied, so no old command is sent. The remember-me token is replaced, so a login that ended after the backup doesn't come back with it.

Each site's webhook secret, deploy token and password users are taken from the panel's database of just before the restore, not from the copy, so a restore doesn't bring back one that was replaced or removed. The connected GitHub accounts, with the keys of their apps, are taken from there too, so a restore doesn't bring back an account you disconnected. If that database can't be read, the copy's are used, and the banner after the restore says so. An undo does put back the ones in its database. See [Restore the panel](../guide/backups.md#restore-the-panel).

### Sites from each other

- Each site has its own Linux user, PHP-FPM pool, temporary folder and PHP sessions. Its home has mode `0750` and belongs to the site user.
- Queue workers run as the site user in a systemd sandbox: the system is read-only, `/tmp` is private, and every other home is hidden. Cron jobs run as the site user through cron, without that sandbox.
- In MySQL, each site's user has grants only on its own `s_<site>_*` databases and no global privileges. MySQL listens on 127.0.0.1 only, with `local_infile` off.
- In Valkey, the `default` user is off. Each site's user reaches only its own `s_<site>:` keys and channels. Valkey listens on 127.0.0.1 and ::1 only.
- Only root may use `crontab` and `at`.
- A site whose files or database can't be backed up, or take longer than their share of the time, leaves only its own part out of a backup plan's run. The other sites' parts are kept, and can be restored. Sites in one plan still share the run's 6 hours, and plans on one destination share its space, so give a site you don't trust a plan and a destination of its own. See [Backups](../guide/backups.md#what-to-do-when-it-fails).

### Releases

- The installer and the agent install only a release whose manifest is signed by a release key they carry, and they check every downloaded file's SHA-256 against it. See [Release signing keys](keys.md).
- Downloads by the installer and the agent never follow a redirect to plain `http`. A redirect must lead to an `https` address, or the download fails.
- An upgrade never goes to a release older than the newest one the server has run, except the one rollback step the owner asks for.

## What an attacker can do

### A compromised panel

Someone who controls the panel, or code running as the `zimam` user, holds every site's data. Through the agent alone they can:

- read any site's `.env`, including its database and Valkey passwords;
- run any shell text as any site's user, by deploying with a deploy script of their choice;
- point backups at a destination of their own, and read the backup encryption keys;
- add or remove a site's extra domains, or change what they do, with names no other site or the panel uses;
- change firewall, SSH and fail2ban settings within the fields the agent accepts, and confirm those changes themselves;
- upgrade to a newer signed release, or roll back one step.

If you connected a GitHub account, they also hold the key of its GitHub App. With it they can read every repository you allowed the app, also those no site uses.

They can't:

- become root, or run anything as root that isn't one of the agent's commands;
- send configuration text, package names, APT sources or commands for root;
- remove Zimam's own SSH, HTTP and HTTPS firewall rules, add deny or rate-limit rules that together cover every IPv4 or every IPv6 address on those ports, move SSH to a port a deny rule already closes to every address, or set `PermitRootLogin yes`;
- install a release that isn't signed, or go back further than one step.

The panel asks for your password again before destructive actions, before it shows a site's `.env`, before it connects or changes a site's repository, before it adds or edits a backup destination, before it edits a backup plan, and before it saves a changed deploy script, a worker or a cron job. It asks too before it turns [AI access](#ai-tools) on, connects an AI tool, adds to a tool's access, lets tools connect private repositories without asking or runs a tool's request. That check is in the panel, not in the agent, so it doesn't stop a compromised panel.

### A compromised site

Code that runs as a site's user, such as a hacked PHP application, a worker or a cron job, can do anything that user can do in its own home, its own databases and its own Valkey keys. It can't:

- read another site's home, or reach another site's databases or Valkey keys;
- connect to the agent's socket;
- change a file that root reads, or make root run its code;
- use `crontab` or `at`.

It can see the names of other sites' Valkey keys (not their values). It can use the server's CPU, memory and disk: there is no per-site disk quota.

### A malicious deploy script or dependency

A deploy script, a Composer package or anything else a deploy runs, runs as the site's user, inside the job's unit, with a fixed set of environment variables. It can do whatever that site's code can do. It can't reach root or another site.

That includes reading the site's secrets: its `.env` with the database and Valkey passwords, and the deploy key's private half in `~/.ssh/zimam_deploy`. Outgoing traffic isn't filtered, so it can send them anywhere. Give the deploy key read-only access to the repository, so a stolen key can't push code.

A site can use the GitHub connection instead: a private GitHub App in your own account, whose private key the panel keeps. Such a site has no use for a deploy key. If it had one before, the key stays on the server until a deploy through the connection has succeeded as a whole, so that you can go back to it. That deploy then deletes both halves. If deleting fails, the next successful deploy tries again. GitHub still accepts the key until you delete it from the repository, which the site's **Deployments** tab asks you to do. Each deploy gets an access token for that one repository, read-only and valid for an hour, and git fetches over HTTPS with it. The agent keeps the token out of its files on disk, out of arguments and out of logs, and asks GitHub to revoke it as soon as the fetch is over, before Composer or the deploy script runs. The site's user can write to its copy of the repository, so the agent takes precautions. It makes the copy again when Git would read settings there that Zimam didn't write, and the fetch ignores submodules and hooks. That doesn't keep the token from the site's own code: whatever runs as the site's user during the fetch can get it (see [Accepted risks](#accepted-risks)).

### A compromised backup destination

Every backup is encrypted by rclone `crypt` before it leaves the server, file names and folder names included. The keys are only on the server, in the root-only `rclone.conf`, and wherever you saved them. Whoever controls the destination can:

- see how many backups there are, their sizes and when they were written;
- delete them or refuse to return them, so that a restore fails.

They can't read the data. A part changed on the destination fails its SHA-256 check when you restore it. An SFTP destination's host key is pinned when you test it, and an S3 endpoint must use `https`.

### A webhook sender

Someone who has a site's deploy URL can start deploys of the head of the site's configured branch, at most 6 a minute. Someone who has its webhook secret can do the same with a signed push, while auto-deploy is on. A site that uses the GitHub connection ignores pushes to its own webhook, so an old secret starts nothing there. Its deploy URL still works.

A connected GitHub account has one webhook for all its repositories, with a secret of its own. Someone who has that secret can send a push for any site that deploys through that account and has auto-deploy on, with the same limit for each site. The push must name the installation and the repository by the numbers GitHub gave them, and the site's branch. An event about the installation itself only makes the panel ask GitHub how things stand. The panel doesn't use what the event says. A request for an app the panel doesn't know is answered like one with a wrong signature, after the same work.

A signed push names a commit. The agent deploys it only if the branch contains it and it isn't older than the live commit. The live commit itself is deployed again. Nobody who sends a hook can choose the branch, the deploy script or the commands. If another deploy of the site already waits, the push deploys the head of the branch instead.

Without the secret or the token, requests are refused, and throttled for each address. The throttle never holds back a request with the right signature or token, so someone who shares an address with the sender can't block a site's deploys. That also means it doesn't slow down guessing. Both are 32 random bytes, which can't be guessed at any speed. GitHub makes the secret of a connected account's webhook.

GitHub's signature has no nonce or timestamp, so a signed push someone captured stays valid. Once a push has started a deploy of a site, the panel refuses the same signed body, or the same delivery id, for that site as a duplicate for at least 24 hours. After that, a replay is accepted again: it can deploy that push's commit once more, if it isn't older than the live commit.

## Accepted risks

- **The panel holds every site.** A compromised panel reaches every site's files, code and secrets (see above). Two-factor authentication, sign-in throttling and the optional IP allowlist are what protect the sites.
- **`install.sh` is not signed itself.** The install command pipes it from GitHub into `bash`. Everything it downloads after that is checked. To check `install.sh` first, see [Verify the install](verify-install.md).
- **Release keys can't be revoked online.** A server trusts its release keys until it is upgraded or reinstalled. See [If a key is compromised](keys.md#if-a-key-is-compromised).
- **Sites share one Valkey.** Each site can see the names of other sites' keys. One Valkey per site is needed before you host sites of different owners.
- **The deploy URL can still be in Nginx's error log.** The access log shows `/hooks/deploy/<site>/[redacted]`, so the URL as the panel shows it is masked. The same URL written another way, such as with percent-encoding, is not, but only someone who holds the token can do that. Nginx can't mask the request line in its error log, which holds it after an upstream error. Only root and the `adm` group can read both logs. Access log lines from before the upgrade keep the token until they rotate. If that worries you, make a new deploy URL.
- **In Cloudflare mode, a name that isn't proxied has no reliable visitor address.** Nginx takes the address from a header, on connections from Cloudflare's ranges. Cloudflare's other customers use those ranges too, and Cloudflare sets the header itself only for names it proxies. If the panel's name isn't proxied, its IP allowlist, sign-in limits and bans can't rely on the address. Proxy the panel too, or leave the mode off. See [Cloudflare](../guide/cloudflare.md).
- **A compromised panel can read every repository you allowed the GitHub App**, also ones no site uses. Allow only those you deploy.
- **The one-time code of a GitHub connection can be in Nginx's error log.** The access log leaves it out, but after an upstream error Nginx logs the request line as it came. A code there that wasn't used gives the app's private key to whoever reads it, for up to an hour. Only root and the `adm` group can read the log. If the return to the panel failed, delete the app on GitHub and start again.
- **A compromised site can catch its own access token.** Git fetches as the site's user, so other code of that user that runs at the same moment can read the token from git's environment. The token reads that site's repository and nothing else, and that code can read the site's files anyway.
- **An access token that isn't revoked stays valid for the rest of its hour.** That happens when GitHub can't be reached for the revocation, or the server stops during the fetch. It also happens when a deploy is cancelled while it still waits, or its job can't start, and when the panel stops before it could hand over a new token, or gets no clear answer from the agent. The token the panel uses to list repositories and count them can read all that you allowed. It goes neither to the agent nor to a site.
- **No per-site quotas.** A site can fill the disk or use the CPU and memory other sites need. Queue workers have a memory limit, and each PHP-FPM pool runs at most 5 processes.
- **A restored routine or view with `SQL SECURITY INVOKER` runs with its caller's rights.** A database restore keeps the backup's views, triggers, routines and events. A trigger, an event, and a routine or view with `SQL SECURITY DEFINER` run as the target database's definer account, which reaches only that database. An `INVOKER` one runs as whoever calls it: if the site's app calls one that was planted in a backup, it reaches all of that site's databases, but no other site's. Planting one takes the backup's encryption keys or control of the site itself.
- **Calling a restored object as MySQL's root runs it as root.** If you call such a routine or view with `sudo mysql`, it can write to any database. A site can already plant one in its own database, but until 0.8.2 a restore kept none. Look at a restored copy as the site's MySQL user instead.
- **Outgoing traffic is not filtered.** Zimam's firewall rules cover incoming traffic only. Site code, deploy scripts, workers and cron jobs can connect anywhere.

More: [Known issues](../known-issues.md).

## What leaves your server

Zimam has no telemetry. It sends no usage data, crash reports or analytics, and the panel loads no fonts, scripts or images from other sites. These are all the connections Zimam's own code makes:

| Destination | When | What for |
| --- | --- | --- |
| `github.com`, which sends downloads on to `release-assets.githubusercontent.com` | Install, repair, upgrades, and once a day for the release list | `install.sh`, the manifest, the agent, the panel and the signed `channel.json` |
| `github.com` over SSH (port 22) | Each deploy of a site that uses a deploy key | Fetching the site's repository with its deploy key. GitHub's host keys are pinned. |
| `github.com` over HTTPS | Each deploy of a site that uses the GitHub connection | Fetching the site's repository with an access token for it |
| `api.github.com` | When you connect or disconnect a GitHub account, each time you open the panel's [GitHub](../guide/github.md) page or check an account again, and when GitHub reports a change to the app's installation | The panel gets the new app's key with GitHub's one-time code, sets the format of the app's webhook, reads whether the app is installed and counts the repositories you allowed. After a reported change it doesn't count them, but gets and revokes an access token for each repository your sites use, to see whether it can still be read. It starts on no further repository after 50 seconds. Disconnecting uninstalls the app. |
| `api.github.com` | When a site's **Deployments** tab lists the repositories to choose from, which it does by itself for a site without one, when an AI tool lists the repositories, when you or a tool connect one, and at each deploy of a site that uses the GitHub connection | The panel lists the repositories and branches, and gets an access token for the site's repository. It revokes the tokens it used itself, and those the agent didn't take. While GitHub doesn't answer, a deploy asks again for up to 35 minutes. |
| `api.github.com` | After the fetch of such a deploy, or when the deploy ends without one | The agent revokes the access token |
| Let's Encrypt (`acme-v02.api.letsencrypt.org`), or the ACME server given with `--acme-server` | Each certificate, and each renewal by Certbot's timer | Certificates for the panel and for sites |
| Ubuntu's archive, as set in the server's APT sources | Each `apt-get update` (see below), each package Zimam installs from Ubuntu (MySQL, Valkey, fail2ban, Git and others), and, while they are on, the daily automatic security updates | Ubuntu's packages |
| `packages.sury.org` | Each `apt-get update`, each PHP install or update, and a weekly download of its key | PHP packages. Its key's fingerprint is pinned. |
| `deb.nodesource.com` | Only after you install Node.js: each `apt-get update`, each Node.js install or update, and a weekly download of its key | Node.js packages. Its key's fingerprint is pinned. |
| `getcomposer.org` | A deploy that runs Composer, when the pinned version isn't on the server yet | Composer 2.11.2, checked against a pinned SHA-256 |
| The package sources in the site's `composer.json` (Packagist and GitHub by default) | Each deploy that runs Composer | The site's dependencies, fetched by Composer as the site user |
| `downloads.rclone.org` | The first backup command that needs rclone | rclone 1.76.0, checked against pinned SHA-256 values |
| `www.cloudflare.com` | Only in Cloudflare mode, weekly | Cloudflare's address ranges |
| Your backup destinations | Backups, tests and restores | Encrypted backups, to the S3 endpoint or SFTP server you added |
| `api.telegram.org`, `hooks.slack.com`, `discord.com` or `discordapp.com`, or your SMTP server | When a notification is sent | Notifications to the channels you added |

`apt-get update` asks every APT source on the server for its package lists, so Ubuntu's archive, sury and, once Node.js is installed, NodeSource are asked together. It runs during the install, before each package Zimam installs, when you install updates from the panel, after each weekly key download, and once a day while automatic security updates are on, which is the default on a new install.

When you connect a GitHub account, your own browser also goes to `github.com`, with the description of the app to create: the panel's domain and address, and the [permissions the app asks for](../guide/github.md#what-the-app-may-read). GitHub's webhooks come in to the panel.

While [AI access](#ai-tools) is on and a tool is connected, what the tool reads, such as site names, status, logs, deploy scripts and commands, is sent to the tool in answer to its calls, and so reaches that AI's provider. Zimam opens no connection for this: the AI app calls the panel. With AI access off, nothing is sent.

DNS lookups go to the server's own resolver. Services that come with Ubuntu, such as time sync, keep their own defaults. Your site code, deploy scripts, workers and cron jobs make whatever connections you write.

## Reporting a vulnerability

Don't report a security problem in a public issue. Follow the [security policy](../../SECURITY.md) to report it privately on GitHub.

Last checked against v1.1.0.
