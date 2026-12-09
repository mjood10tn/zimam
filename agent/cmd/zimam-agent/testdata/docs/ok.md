# Fixture: lines that are valid

Not commands: the service, a path, prose about `zimam-agent` and a diagram.

```bash
journalctl -u zimam-agent -f
systemctl status zimam-agent --no-pager
ls /usr/local/bin/zimam-agent
```

```text
zimam-agent (Go, root) --> Nginx
```

```
zimam-agent (Go, root) --> PHP-FPM
```

Messages, not commands: `zimam-agent 0.7.1 is older than 0.8.0`, `zimam-agent version: "x" isn't a SemVer version`, `zimam-agent panel setup-link: no certificate`, `zimam-agent has members besides zimam: alice.` and `zimam-agent  >out`.

```console
$ sudo zimam-agent version
0.7.1
zimam-agent is already the newest release
```

Commands: `sudo zimam-agent version --at-least 0.7.0` and `zimam-agent panel setup-link -clear-ip-allowlist`.

```bash
sudo /usr/local/bin/zimam-agent bootstrap \
  --panel-domain panel.example.com \
  --email admin@example.com
echo "$(zimam-agent version)"
zimam-agent version | head -1
zimam-agent  | head -1
sudo zimam-agent version --at-least 0.7.0 # --not-a-flag
sudo zimam-agent upgrade -- --not-a-flag
```
