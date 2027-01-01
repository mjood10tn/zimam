# FAQ

## Installing

### What do I need?

- A clean Ubuntu 26.04 LTS server, amd64 or arm64.
- At least 2 GiB of RAM. 4 GiB or more is recommended.
- 15 GiB of free space on `/`.
- Root access over SSH.
- A domain name for the panel, with its DNS already pointing at the server. Ports 80 and 443 must be reachable from the internet, because Let's Encrypt checks the domain over port 80.

Before it changes anything, the installer checks the OS, architecture, root access, that the server is clean, RAM, disk space and SSH ports. From v0.8.0 it also checks the tools it needs to verify the release (`curl`, `openssl`, `python3`, `sha256sum`), then downloads and verifies the release, still before it installs any package. It does not check DNS or ports 80 and 443 first. Let's Encrypt tests them when the panel's certificate is requested, and that step fails if they are wrong. See [Install Zimam](guide/install.md).

### Can I install it on a server that already runs something?

No. The installer refuses a server that already has Nginx, Apache, PHP, MySQL or MariaDB installed, or a user named `zimam`. It says "This server isn't clean" or "This server already has a user zimam". Use a fresh server.

### Can I use another Ubuntu version, or Debian?

No. The installer stops on anything other than Ubuntu 26.04. Servers other than amd64 and arm64 are refused too.

### Do I need a domain?

Yes, for the panel. `--panel-domain` is required, and the panel gets its HTTPS certificate from Let's Encrypt. The panel's domain can't be changed later.

### Is it safe to run the installer twice?

Yes. Every step checks before it acts. A second run repairs an interrupted or broken install and skips what is done. It never moves a server to an older release than the newest one it has run. See [Recovery](guide/recovery.md).

### The setup link expired, or I lost it.

Run `sudo zimam-agent panel setup-link` over SSH. See [Get a new setup link](guide/recovery.md#get-a-new-setup-link).

### How do I know the installer is genuine?

The installer checks the release manifest's signature and the agent's SHA-256 before it runs anything it downloaded and, from v0.8.0, before it installs any package. You can check the installer and the release yourself first. See [Verify the install](security/verify-install.md).

### Is there an uninstall?

No. Zimam has no uninstall command. To start over, reinstall the server.

## Running a server

### Does the panel have root?

No. The panel runs as the unprivileged user `zimam` and has no sudo. It can only ask the agent, a separate program that runs as root and accepts a fixed list of validated commands. Each site runs as its own Linux user, the site user, with its own PHP-FPM pool. See [Security model](security/model.md).

### Can I still use SSH and edit files?

Yes. Nothing stops you from using SSH. But the config files Zimam renders say `Managed by Zimam` and are overwritten the next time Zimam changes them. The security check **Config matches Zimam's template** fails when a site's files differ. Change settings in the panel instead. Files inside a site's home folder are yours.

### What happens to my sites if the panel or the agent stops?

Your sites keep running. Nginx and PHP-FPM serve them without the panel. See [The panel says it can't reach the agent](guide/troubleshooting.md#the-panel-says-it-cant-reach-the-agent).

### I forgot my password, or lost my 2FA device.

Run `sudo zimam-agent panel setup-link` over SSH. See [Get a new setup link](guide/recovery.md#get-a-new-setup-link).

### Can I have more than one admin?

No. There is one admin account. Teams are not available yet.

### Which PHP versions can I use?

Several, from the sury packages. You install them from the panel, and each site picks its own. See [PHP versions](guide/php.md) for the list.

### How does Zimam keep the server up to date?

- **Ubuntu packages.** Automatic security updates start on for a new install. See [Server security](guide/server-security.md).
- **Zimam itself.** Upgrade from the **Updates** page or over SSH. See [Upgrades](guide/upgrades.md).

### Can I put my sites behind Cloudflare?

Yes. In Cloudflare, turn on the proxy for each of your sites' names and for the panel's own name. Then turn on Cloudflare mode, so that logs, fail2ban and the panel's sign-in limits see your visitors' real addresses. See [Cloudflare](guide/cloudflare.md).

### Do I have to add a deploy key for every site?

No. From v1.2.0 you can connect your GitHub account once and choose repositories from a list. See [GitHub](guide/github.md). A deploy key for each site still works.

### Can an AI assistant manage my server?

Yes, from v1.1.0, if you turn it on. [AI access](guide/ai-access.md) lets an AI app connect to the panel over MCP and work with the access you give it. It is off by default, and most risky changes wait for your approval; deploys, backup runs and job cancels run at once. The guide says which apps it was tested with. ChatGPT was not. Read [what it can see and do](security/model.md#ai-tools) first.

### Where are my backups kept?

On storage you choose: S3-compatible storage or an SFTP server. Zimam encrypts them on the server before they leave. See [Backups](guide/backups.md).

### Where do I see what Zimam did on my server?

In the audit log, under **Logs**. It records every change, every call that carries a secret and every rejected call. Passwords are redacted. See [Logs](guide/logs.md).

## Releases and limits

### Is it ready for production?

v1.0.0 is the first stable release. Keep backups you have tried to restore, and read [Known issues](known-issues.md) before you rely on a server. The [stability policy](reference/policy.md) says what a new release may change.

### What is tested?

Every change to the code runs the agent's unit and fuzz tests, then a full end-to-end install on Ubuntu 26.04. That run includes root-escalation probes, which must all be refused. Before a release, the same checks run on real amd64 and arm64 servers.

### What is missing?

These are planned, and not available now:

- backups to Google Drive or Dropbox;
- wildcard certificates and DNS-01;
- teams, with more than one admin account.

See [Known issues](known-issues.md) for limits and rough edges.

### Which releases can upgrade to a new one?

Each release says in its notes which older release may upgrade to it, and Zimam refuses an upgrade from anything older. Servers on v0.6 or older upgrade by running the latest installer again. See [Upgrades](guide/upgrades.md).

### How do I report a bug, or ask a question?

See [Ask for help](guide/troubleshooting.md#ask-for-help).

### How do I report a security problem?

Privately, not in a public issue. Follow the [security policy](../SECURITY.md).

### Can I help?

Yes. See [Contributing](../CONTRIBUTING.md). Zimam is licensed under the Apache License 2.0.

Last checked against v1.1.0.
