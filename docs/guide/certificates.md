# Certificates

## What it does

Zimam gets HTTPS certificates from Let's Encrypt with Certbot, over HTTP-01. Let's Encrypt asks for a file under `/.well-known/acme-challenge/` on port 80, so the domain must point at this server and port 80 must be open.

- The panel's certificate is made during the install.
- A site's certificate is made when you press **Issue certificate** on the site's page. A new site starts on HTTP.
- One certificate covers the site's main domain and all its extra domains. Adding or removing an extra domain on the **Domains** tab asks for the certificate again. See [Sites](sites.md).
- Once a certificate is issued, Zimam turns on the redirect from HTTP to HTTPS for that site.
- Certbot renews each certificate on its own. After each renewal Zimam reloads Nginx and updates the certificate's expiry record.

## Panel steps

### Issue a certificate

1. Point the site's domain, and each extra domain, at the server (`A` and, if you use IPv6, `AAAA` records).
2. Open the site and press **Issue certificate**.
3. Read the dialog (**Get a certificate for** the domain) and press **Issue certificate**.
4. Watch **Certificate** on the **Overview** tab:
   - **None yet**: no certificate has been requested.
   - **Issuing…**: the request is running.
   - **Issued, expires** a date: it worked.
   - **Failed**: the **Certificate error** field shows the last lines of Certbot's output.

After a failure the button reads **Retry certificate**.

### Force HTTPS and HSTS

On the site's **Security** tab, **Redirect HTTP to HTTPS** is disabled until a certificate exists. Issuing a certificate turns it on. You can add HSTS there (**1 day**, **30 days** or **1 year**). See [Sites](sites.md).

### Watch for expiry

- The **Dashboard** shows a warning when a certificate has 14 days or less left, and a critical problem when it has expired.
- The **Security checks** page runs a certificate check on each site. **Run checks now** runs it at once.
- You can send these to a chat or an inbox. See [Notifications](notifications.md).

## What Zimam changes on the server

| What | Where |
| --- | --- |
| The Certbot lineage | `/etc/letsencrypt/live/zimam-<site>/`. The panel's is `zimam-panel`. |
| The challenge folder | `/var/www/zimam-acme`, served by every vhost at `/.well-known/acme-challenge/`. It is checked before any security rule, so renewals work behind an IP list or a password. |
| The expiry record | `/var/lib/zimam/certs/<site>.json` (`panel.json` for the panel), root only. |
| The vhost | Gains a `443` server that uses the lineage and `/etc/nginx/zimam/tls.conf` (TLS 1.2 and 1.3). The `80` server redirects to HTTPS. |
| The site's settings | **Redirect HTTP to HTTPS** is turned on. |
| Certbot's renewal hook | `/usr/local/sbin/zimam-agent hook cert-deployed`. Certbot runs it after each renewal. It tests and reloads Nginx and writes the new expiry record. |
| Certbot's own log | `/var/log/letsencrypt/letsencrypt.log`. Read it under **Logs** (**Certbot**). |

Zimam runs Certbot in `certonly` mode with `--webroot`, `--non-interactive` and `--agree-tos`. It uses the ACME email from the install (`--email`), or registers with no email if you gave none. Renewal runs from the timer that Ubuntu's `certbot` package installs, `certbot.timer`.

Deleting a site deletes its lineage and its record.

## Limits and defaults

- **Names on a certificate:** a site's main domain and its extra domains, at most 21. A wildcard is not covered. The panel's certificate has one name.
- **Every name must resolve.** Before a request, the agent looks up each name from the server. It stops if one has no `A` or `AAAA` record. It checks that a record exists, not that it points at this server: a name that points elsewhere fails at Let's Encrypt, and the old certificate stays.
- **Time limit:** a certificate request, and a change of domains, is a job that is stopped after 5 minutes.
- **Renewal:** Certbot's own timer, `certbot.timer`, renews certificates with Certbot's defaults. Zimam sets no renewal schedule.
- **Expiry warning:** 14 days.
- **Certificate authority:** Let's Encrypt production. The installer's `--acme-server` option points the server at another ACME server. That is for tests.

See [Limits](../reference/limits.md).

## What to do when it fails

Open the site's **Jobs** tab and read the log. The **Certificate error** field on the **Overview** tab shows the last 20 lines of Certbot's output.

- **`has no DNS record`.** The name has no DNS record that this server can see. Add one and wait for DNS to spread, then press **Retry certificate**.
- **A renewal fails because one name no longer resolves.** Certbot renews the whole certificate or none of it, so one name that stopped pointing at this server stops it for all names. The **Dashboard** warns as the expiry gets close. Open the site's **Domains** tab and remove that name. Zimam then asks for the certificate again with the names that are left.
- **`couldn't look up`.** The DNS lookup itself failed, for example with a timeout. The cause follows the message. Check the server's resolver, then press **Retry certificate**.
- **Let's Encrypt can't fetch the challenge.** Port 80 must be reachable from the internet. The installer opens `80/tcp` and `443/tcp` in UFW. Check **Server security** if you changed the firewall, and your provider's firewall. See [Server security](server-security.md).
- **The domain has an `AAAA` record.** Let's Encrypt may check over IPv6, so port 80 must answer on IPv6 too. Zimam logs this as a note.
- **Another site or a proxy answers for the domain.** The domain's `A` record must point at this server. If you use Cloudflare, see [Cloudflare](cloudflare.md).
- **Nginx refused the HTTPS config.** The site stays on HTTP, the redirect stays off, and the job fails. Fix the cause and retry. The retry finds the certificate that is already there and doesn't ask for a new one.
- **A certificate is about to expire and didn't renew.** Read the **Certbot** log under **Logs** to see why. Make sure the domain still points at this server and that port 80 is open.
- **The panel's own certificate is missing.** Run `sudo zimam-agent bootstrap --repair`. See [Recovery](recovery.md).

More: [Troubleshooting](troubleshooting.md).

Last checked against v0.9.2.
