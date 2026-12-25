# Stability and support policy

What you can count on from v1.0.0, and for how long. Before v1.0.0, only the latest minor release gets fixes.

## Version numbers

Zimam follows [Semantic Versioning](https://semver.org). The agent, the panel and the installer have one version and are released together.

| Release | Example | What it may change |
| --- | --- | --- |
| Patch | 1.0.0 to 1.0.1 | Fixes only. |
| Minor | 1.0.0 to 1.1.0 | Adds features. What you use keeps working. |
| Major | 1.0.0 to 2.0.0 | May change or remove something you use. The release notes say what, and what to do. |

This covers what you and your scripts use:

- the [installer's options](../guide/install.md) and the [`zimam-agent` commands](cli.md);
- the [agent commands](commands.md);
- the addresses of the [deploy hooks](../guide/deploys.md);
- where a site's own files are, in its home folder;
- backups: a release restores the backups that earlier ones made.

It doesn't cover the look of the panel's pages, the wording of messages and logs, or Zimam's own files on the server. A release may move those; [Paths](paths.md) says where they are.

The [agent commands](commands.md) of protocol 1 only grow: a release may add a command, an optional parameter or a field in a result. Each change is checked against the previous release.

A security fix may have to break this rule. The release notes then say so.

## Supported releases

| Release | Gets |
| --- | --- |
| The latest minor release | Fixes and security fixes. |
| The minor release before it | Security fixes, for 3 months after the newer one came out. |
| Older releases | Nothing. Upgrade. |

There is no long-term support line. Fixes come as patch releases, which a server can [install by itself](../guide/upgrades.md#automatic-patch-updates). To report a vulnerability, see the [security policy](../../SECURITY.md).

## Pre-releases

A release candidate, such as 1.0.0-rc.1, comes before a release so that you can test it. It gets no fixes: the next candidate or the finished release replaces it. Its signed manifest is valid for 45 days and isn't renewed, so a candidate can't be installed after that.

A server is offered pre-releases only when you [choose that channel](../guide/upgrades.md#choose-the-release-channel).

## Ubuntu, PHP and Node.js

- **Ubuntu 26.04 LTS** is supported until Ubuntu's own standard support for it ends. See [Ubuntu's release cycle](https://ubuntu.com/about/release-cycle).
- **PHP versions** are supported until PHP's own security support ends. The dates are in [PHP versions](../guide/php.md#limits-and-defaults).
- **Node.js majors** are supported until the major's own end of life. The panel's **Node.js** page shows the date. See [Node.js](../guide/node.md).

After its end date, a PHP version or a Node.js major can't be installed any more. A site that already runs on it keeps running, and the panel warns you before and after the date.

Last checked against v0.9.2.
