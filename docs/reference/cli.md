# Command line

Run `zimam-agent` as root on the server. The exception is `as-user`: the agent starts it as the `zimam` user or a site user, and nobody runs it by hand. This page is being written; for now it lists every subcommand and flag.

## Subcommands

- `zimam-agent serve`
- `zimam-agent bootstrap`
- `zimam-agent panel setup-link`
- `zimam-agent hook cert-deployed`
- `zimam-agent maintenance`
- `zimam-agent backup run`
- `zimam-agent change revert`
- `zimam-agent job run`
- `zimam-agent as-user`
- `zimam-agent version`
- `zimam-agent upgrade`
- `zimam-agent rollback`

## Flags

- `zimam-agent bootstrap --panel-domain --email --php --version --acme-server --acme-ca-bundle --yes --repair`
- `zimam-agent panel setup-link --clear-ip-allowlist`
- `zimam-agent version --at-least`

Last checked against v0.7.1.
