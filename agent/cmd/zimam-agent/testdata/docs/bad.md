# Fixture: commands that do not exist

Run `zimam-agent frobnicate` to do nothing.

```bash
sudo zimam-agent bootstrap --made-up
sudo zimam-agent bootstrap --repair \
  --made-up-after-a-continuation
zimam-agent version -made-up-single-dash
sudo -u root zimam-agent version --made-up-after-sudo-options
sudo -i zimam-agent version --made-up-after-sudo-i
if zimam-agent version --made-up-after-if-bare; then :; fi
if ! zimam-agent version --made-up-after-bang; then exit 1; fi
if true; then zimam-agent version --made-up-after-then; fi
env X=1 zimam-agent version --made-up-after-env
X=1 zimam-agent version --made-up-after-an-assignment
command zimam-agent version --made-up-after-command
```

```console
$ sudo zimam-agent version --made-up-after-a-prompt
root@host:~# zimam-agent version --made-up-after-a-user-prompt
# zimam-agent version --made-up-after-a-root-prompt
```

``` bash
zimam-agent version --made-up-after-a-spaced-tag
```

```Bash
zimam-agent version --made-up-after-a-capital-tag
```

```
zimam-agent version --made-up-in-an-untagged-block
```
