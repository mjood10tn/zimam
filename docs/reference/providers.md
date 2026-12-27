# Providers

Zimam installs on a server you rent or run yourself. Today it is tested on one provider.

## Supported providers

**Hetzner Cloud** is the tested provider. The `vps.yml` workflow runs the end-to-end suite on a fresh Hetzner Cloud server of type `cx` (amd64) and of type `cax` (arm64). The upgrade jobs run on amd64 only. The upgrade scenario includes a panel rollback. The suite does not run backups there (a server has no destination to back up to), and automatic patches are tested only in a container, not on a Hetzner server. The browser test of [AI access](../guide/ai-access.md) runs only in a container too.

v0.8.0 passed on both on 2026-12-16, in [release run 49825897733](https://github.com/mjood10tn/zimam/actions/runs/49825897733). Its upgrade jobs started from v0.7.1.

Every other provider is not tested. It may well work. If you try one, tell us in [Discussions](https://github.com/mjood10tn/zimam/discussions), with what worked and what did not.

## Supported images

Zimam supports Ubuntu 26.04 LTS only, on amd64 and arm64. The installer stops on anything else.

On any provider you need:

- **A clean official Ubuntu 26.04 image.** Not a custom or pre-configured image, and not a server that already runs Nginx, Apache, PHP, MySQL or MariaDB. See [Install Zimam](../guide/install.md#before-you-start).
- **RAM and disk as in [Install Zimam](../guide/install.md#before-you-start).** At least 2 GiB of RAM, 4 GiB or more is better, and 15 GiB free on `/`.
- **Ports 22, 80 and 443 open** in any provider firewall or security group. Port 80 must be reachable from the internet for Let's Encrypt.
- **A public IPv4 address.**
- **DNS for the panel name** that points at the server before you run the installer.

Last checked against v1.1.0.
