# Cloudflare

## What it does

If your sites sit behind Cloudflare's proxy, every visit reaches your server from a Cloudflare address. Logs, the panel's sign-in limits and fail2ban would then see Cloudflare, not your visitor.

Cloudflare mode fixes that. Nginx takes the visitor's address from the `CF-Connecting-IP` header, but only on a connection that comes from one of Cloudflare's address ranges. A visitor who connects straight to your server can't forge the header.

While the mode is on, proxy every name on this server, the panel's own name too. Cloudflare's other customers send requests from the same ranges. For a name that Cloudflare proxies, Cloudflare sets the header itself. For a name it doesn't proxy, the header can hold any address, so the panel's IP allowlist, its sign-in limits and fail2ban can't rely on it. If you don't want to proxy the panel, leave Cloudflare mode off.

You can also close ports 80 and 443 to everyone except Cloudflare. That hides your server from direct visits. It is a second, separate option, and it is a guarded change.

Zimam doesn't set up your Cloudflare account, your DNS records or your proxy settings. You do that in Cloudflare.

A site's extra domains are separate names. Each name that you proxy needs its own DNS record in Cloudflare that points at this server, and its own proxy setting. On a site with a certificate, a name without a record is refused when you add it. With the origin restriction on, a name that isn't proxied gets no visitors.

## Panel steps

1. In Cloudflare, turn on the proxy for each of your sites' names and for the panel's name.
2. In the panel, open **Server security**, then the **Cloudflare** section.
3. Turn on **Cloudflare mode**.
4. Press **Save Cloudflare settings** and confirm with your password. Cloudflare mode changes no site. Nginx starts reading the visitor address that Cloudflare sends.
5. Open **Security checks** and press **Run checks now**. The line **Ranges** under the Cloudflare form then shows the date of the ranges in use, as of the last check.

To close the ports to everyone else:

1. Turn on **Open 80 and 443 only to Cloudflare**. It is only available while Cloudflare mode is on.
2. Press **Save Cloudflare settings**. The confirmation dialog lists every domain of your sites, and this panel, that stops answering unless it is behind Cloudflare. Read it before you confirm.
3. Confirm with your password.
4. A dialog titled **Keep 80 and 443 open only to Cloudflare?** opens with a countdown. Check that every site still loads. Then press **Keep**. To undo it, press **Revert now**.

If you lose the page because the panel isn't behind Cloudflare, do nothing. The change reverts by itself when the countdown ends.

To turn the mode off, switch **Cloudflare mode** off and save. If the origin restriction was on, turning the mode off opens the ports again as a guarded change. Keep it, or it reverts.

## What Zimam changes on the server

- **Nginx real address.** Zimam writes `/etc/nginx/conf.d/zimam-realip.conf`. It holds one `set_real_ip_from` line per Cloudflare range, `real_ip_header CF-Connecting-IP;` and `real_ip_recursive off;`. Turning the mode off deletes the file. Zimam tests the Nginx config before it goes live, then reloads Nginx.
- **Firewall.** With the origin restriction on, Zimam changes the locked UFW rules `http` and `https` so they allow only Cloudflare's ranges. It adds the new rules before it deletes the old ones, so the sites never lose their ports. Turning the restriction off puts the rules back to "from anywhere". The change is a guarded firewall change. See [Server security](server-security.md).
- **The ranges.** A list of Cloudflare's ranges is built into the agent. While the mode is on, the maintenance run (every 15 minutes) fetches `https://www.cloudflare.com/ips-v4` and `https://www.cloudflare.com/ips-v6` once a week and stores them in `/var/lib/zimam/cloudflare-ranges.json`. When the ranges changed, Zimam rewrites the real-address file and fail2ban's never-ban list. With the origin restriction on, every maintenance run also brings the firewall rules `http` and `https` in line with the ranges, unless a guarded change is waiting. If that fails, the security check **Cloudflare ranges up to date** warns. This refresh is not a guarded change, because it only swaps one set of Cloudflare ranges for another.
- **fail2ban.** While the mode is on, Cloudflare's ranges are in fail2ban's never-ban list, next to your own entries, since a ban there would block every visitor who comes through that address. Turning the mode off takes them out. If `/etc/fail2ban/jail.d/zimam.local` was edited by hand and Zimam can't read it back, the list stays as it is: press **Save fail2ban settings** once then. The jails stay on in Cloudflare mode. A ban blocks only connections made straight to your server. A banned visitor still gets through Cloudflare. See [Server security](server-security.md).

## Limits and defaults

- Cloudflare mode is off by default.
- **Open 80 and 443 only to Cloudflare** needs Cloudflare mode on. The agent refuses it otherwise.
- The origin restriction is a guarded firewall change, so it uses the firewall's **Keep** window. See [Server security](server-security.md#limits-and-defaults).
- Turning the restriction on changes Zimam's own rules, and a plain rule that allows `80/tcp` or `443/tcp` from anywhere. It never removes another UFW rule that opens these ports to everyone, such as `Nginx Full`, `Nginx HTTP`, `80,443/tcp` or one you added in the panel. With such a rule, Zimam refuses to turn the restriction on, and the job names the rule. The same goes for several rules that cover every address only together, and for a default policy that lets everything in (`sudo ufw default allow incoming`). A rule for one network interface or for some addresses only, such as `ufw allow in on tailscale0`, doesn't stop you.
- If you add a rule that opens these ports to everyone while the restriction is on, or had one when you upgraded, the ports are open to everyone. That includes a plain `80/tcp` or `443/tcp` rule. Zimam keeps your rule, also when Cloudflare's ranges change. The next security check warns and names the rule. The line **Ranges** under the Cloudflare form shows the same text.
- Remove a rule you added in the panel under **Server security**. Any other rule is listed there under **Rules Zimam didn't make**. To remove one of those, run `sudo ufw status numbered` over SSH, then `sudo ufw delete <number>`. Delete its `(v6)` entry too, and list the numbers again after each delete.
- With IPv6 off in UFW (`IPV6=no` in `/etc/default/ufw`), the restriction uses only Cloudflare's IPv4 ranges, and UFW refuses every connection over IPv6. If you turn IPv6 on later, the next maintenance run, within 15 minutes, adds the IPv6 ranges and removes Zimam's own old IPv6 rules. An old IPv6 rule that you made yourself stays, and the security check warns if it opens the ports.
- A fetched list must be one CIDR per line. Each family (IPv4, IPv6) must hold 5 to 100 ranges, and the download may be at most 64 KiB. The download must use HTTPS.
- A fetched list is refused if it has fewer than half the ranges in use. The ranges in use stay.
- A failed download is logged and recorded, and Zimam tries again at the next weekly refresh.
- The built-in list is dated 2026-11-24. It is in use until the first successful fetch.
- The security check **Cloudflare ranges up to date** warns when the ranges are more than 14 days old, or, while the restriction is on, when a UFW rule keeps ports 80 and 443 open to everyone or Zimam's rules don't match the ranges. Until the server has tried to fetch the list for the first time, the check passes and says that the built-in list is in use. The first maintenance run with the mode on, within 15 minutes, tries it. If that first fetch fails and the built-in list is more than 14 days old, the check warns.

## What to do when it fails

**A site or the panel stops answering after you restrict the origin.** It isn't behind Cloudflare. If you can't reach the panel, wait for the change to revert. To revert it over SSH, see [Undo a change that is waiting](recovery.md#undo-a-change-that-is-waiting). Then point the domain at Cloudflare's proxy and try again.

**A site that isn't proxied stops getting visitors.** With the restriction on, only Cloudflare's ranges can reach ports 80 and 443, unless another firewall rule of yours opens them. A direct connection is refused.

**The page shows old ranges, or the check warns that they are stale.** The message says: "Maintenance refreshes them weekly; check that the server can reach www.cloudflare.com." Make sure the server can make an outbound HTTPS connection to that host. A failed attempt is kept in `/var/lib/zimam/cloudflare-ranges.json` as `error`.

**Logs still show Cloudflare addresses.** The site may not be proxied, or Cloudflare mode is off. Check the **Cloudflare mode** switch and that the file `/etc/nginx/conf.d/zimam-realip.conf` exists.

**Restricting the origin fails with "UFW rules that Zimam didn't set for the sites keep ports 80 and 443 open to everyone".** Nothing was changed. Remove the rules that the message names, as [Limits and defaults](#limits-and-defaults) says, then save again.

**Saving fails.** Another guarded change may be waiting. Keep or revert it first. A config that fails `nginx -t` is not applied, and the old files stay.

Last checked against v1.1.3.
