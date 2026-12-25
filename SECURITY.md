# Security policy

## Supported versions

During the beta, only the latest minor release gets security fixes.

| Version | Supported |
| --- | --- |
| 0.9.x | Yes |
| Older | No |

If you run an older release, upgrade. See [Upgrades](docs/guide/upgrades.md). From v1.0.0, the [stability and support policy](docs/reference/policy.md) applies.

## Report a vulnerability

Report it privately through GitHub. Open the repository's **Security** tab and press **Report a vulnerability**, or go straight to <https://github.com/mjood10tn/zimam/security/advisories/new>.

Never report a vulnerability in a public issue, discussion or pull request.

A good report has:

- your Zimam version, from `sudo zimam-agent version`;
- the affected part: the agent, the panel, the installer, or the release and signing pipeline;
- the steps to reproduce it;
- the impact: what an attacker gains, and what they need first.

Remove real secrets, passwords, setup links and server addresses from what you send.

## What to expect

- We acknowledge it within 3 days of your report.
- We assess it within 10 days of your report. We tell you how severe it is and whether we accept it.
- We work with you on the fix and on the date of disclosure.

## Disclosure

Disclosure is coordinated. We publish the details after a fix release, or 90 days after your report, whichever comes first, unless we agree a later date with you. Please keep the report private until then.

We publish each fixed vulnerability as a GitHub security advisory that names the fixing release. We credit you if you want us to.

## Fixes

A fix ships as a patch release of the supported minor release, for example 0.9.3.

- Servers with [automatic patch updates](docs/guide/upgrades.md#automatic-patch-updates) turned on get it inside their update window.
- Other servers upgrade from the panel's **Updates** page, or with `sudo zimam-agent upgrade <version>`.

## Scope

[Security model](docs/security/model.md) says what Zimam's design defends against and what it doesn't.
