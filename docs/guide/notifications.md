# Notifications

Zimam can tell you when something needs your attention: a warning on the server, a failed deploy, a failed backup. It sends the message to email, Telegram, Slack or Discord.

## What it does

- Sends a message for each event you choose, to each channel you add.
- Sends email through an SMTP server that you set up.
- Sends a message when a problem starts, again once a day while it lasts, and once more when it clears.

## Panel steps

Open **Notifications** in the panel menu. **Channels** lists where messages go. **Email server** says either "Email goes through *host*." or "No email server is set, so email channels can't send yet."

### Set up the email server

Skip this if you use only Telegram, Slack or Discord.

1. Press **Email server**.
2. Fill in:
   - **Host** and **Port**.
   - **Security**:
     - **STARTTLS (required)**, usually with port 587. If the server doesn't offer STARTTLS, nothing is sent.
     - **TLS**, usually with port 465.
     - **None (private network relay only)**. The mail is not encrypted on its way to the server. It is accepted only for a host on a private network, without a username or password.
   - **Username** and **Password**, if the server needs a login.
   - **From address**.
3. Press **Submit**.

To change the email server later, open it again. Leave **Password** empty to keep the saved one. If you change the **Host** or **Port**, type the password again: the panel never sends the saved one to another server. If you choose **None**, clear **Username**; the saved password is deleted.

A private address, such as a relay on your own network, is fine. A link-local address is refused.

### Add a channel

1. Press **Add channel**.
2. Fill in the **Name**, and pick the **Type**: **Email**, **Telegram**, **Slack** or **Discord**.
3. Fill in the fields for that type:
   - **Email**: **Send to** (an email address).
   - **Telegram**: **Bot token**, and **Chat ID**. The chat ID is a number such as `-1001234567890`, or `@channelname`.
   - **Slack**: **Webhook URL**, an incoming webhook that starts `https://hooks.slack.com/services/`.
   - **Discord**: **Webhook URL**, a channel webhook that starts `https://discord.com/api/webhooks/`.
4. Under **Events**, tick the events this channel gets. All are ticked at first.
5. Leave **On** switched on. Switch it off to keep the channel but stop messages.
6. Press **Add channel**, then **Send test** on its row.

The table shows each channel's **Name**, **Events** and **State** (**On** or **Off**). If the last send failed, the state also shows "Last send failed:" and the reason. The next message that is sent clears it.

### Test, edit and delete

- **Send test** sends a test message now. The panel then shows "Test sent", or "The test wasn't sent" with the provider's answer. If the provider didn't answer, it says that the panel couldn't reach it.
- **Edit** changes the **Name**, the **Events** and **On**. On a Telegram, Slack or Discord channel it also replaces the **Bot token** or **Webhook URL**: leave the field empty to keep the saved one. It cannot change the type, the email address or the chat ID. To change one of those, press **Delete** and add the channel again.
- **Delete** removes the channel, after a confirmation.

### Events

| Event | When it is sent |
|---|---|
| **Monitoring warnings** | A disk, memory or service warning starts. See [Monitoring](monitoring.md#warnings). |
| **Crash-looping workers** | A queue worker keeps restarting or has stopped. See [Monitoring](monitoring.md#warnings) and [Queue workers](workers.md). |
| **Agent unreachable** | The panel cannot reach the agent. A second message says when it answers again. |
| **Failed jobs** | Any job fails, except a deploy, a backup run or a certificate request, which have their own events. A failed change of a site's extra domains comes here too, even when its certificate request is what failed. A cancelled job sends nothing. |
| **Deploys** | A deploy succeeds or fails. See [Deploys](deploys.md). |
| **Backups** | A backup run succeeds or fails. A run with a failed part counts as failed, and the message names the part. See [Backups](backups.md). |
| **Certificate problems** | A certificate request fails, or a site's certificate fails its security check. See [Certificates](certificates.md). |
| **Failed security checks** | A security check fails for a site or the server, other than the certificate check. See [Server security](server-security.md). |
| **Automatic patches** | An automatic patch updated Zimam. A failed one comes under **Failed jobs**. See [Upgrades](upgrades.md#automatic-patch-updates). |

## What Zimam changes on the server

Notifications change no files on the server, apart from the panel's own database.

- The settings are kept in the panel's database. Each channel's address, token and webhook are encrypted there with the panel's app key. The SMTP password is encrypted too.
- The panel checks for problems every minute, from its scheduler timer, `zimam-panel-scheduler.timer`. The messages are sent by the panel's queue worker, `zimam-panel-queue.service`. If that service is stopped, messages wait.
- The panel never shows a saved token, webhook URL or password again.

How a message is sent:

- **Email**: through your SMTP server, with the subject `[Zimam]` and the event's title. The connection gives up after 10 seconds. The host is looked up and checked again before each send, and the panel connects to one of the addresses it checked. When the host has several, the panel tries up to 20 of them at once, for at most 3 seconds, and uses the first in order that accepts a connection, IPv4 before IPv6. Addresses in `/etc/hosts` count too. With STARTTLS and TLS, the server's certificate must be valid for the **Host** you entered.
- **Telegram**: to Telegram's own API, with the bot token.
- **Slack** and **Discord**: to the webhook URL. The panel checks the URL's shape when you save it and again before each send. It does not follow redirects. Discord messages ping nobody.
- A message body is cut at 1500 characters.

## Limits and defaults

See also [Limits](../reference/limits.md) and [Settings](../reference/settings.md).

| Field | Rule |
|---|---|
| **Name** | up to 64 characters |
| **Send to**, **From address** | a valid email address, up to 254 characters |
| **Bot token** | what BotFather gave you, such as `123456789:AA...`: 5 to 12 digits, a colon, then 30 to 64 letters, digits, `_` or `-` |
| **Chat ID** | a number with an optional minus sign, or `@` and a channel name of 5 to 32 letters, digits or underscores, starting with a letter |
| **Webhook URL** | up to 512 characters, and the provider's own address: `https://hooks.slack.com/services/...`, or `https://discord.com/api/webhooks/<number>/<token>` (`discordapp.com` is accepted too) |
| **Host** | up to 253 characters; an IPv4 or IPv6 link-local address, the self-assigned kind, is refused |
| **Port** | 1 to 65535. The form starts at 587. |
| **Security** | STARTTLS, TLS or None. The form starts at STARTTLS. None needs a host whose every address is private: the server itself (loopback), an RFC 1918 address, or an IPv6 unique local address. It also needs an empty username and password. |

Defaults and timing:

- A new channel is **On** and gets every event.
- A channel added before **Automatic patches** existed doesn't get it until you tick it under **Edit**.
- A warning that lasts is sent once, and again every 24 hours while it lasts. When it clears, one more message says so.
- An event that never clears, such as a failed job, is sent once.
- A message is tried up to 3 times, 60 seconds after the first try fails and 300 seconds after the second. A try gives up after 30 seconds. After the last try, the channel keeps the error.
- A webhook send gives up after 10 seconds.
- **Send test** is not queued, so you see the provider's answer at once.

## What to do when it fails

**The channel says "Last send failed".**
Read the reason after it. Press **Send test** to try again. For email, Zimam shows `[redacted]` for the username in a refused sign-in, and for a username or password of 6 or more characters that the mail server repeats. The panel's log gets the same text.

**"The provider answered HTTP *status*."**
Slack, Discord or Telegram refused the message. A 4xx answer often means the webhook or token was revoked or is wrong. Press **Edit**, put in a new one, and press **Send test**.

**"The panel couldn't reach the provider."**
Slack, Discord or Telegram didn't answer within 10 seconds, or the server can't connect to it. Check the server's DNS and outgoing connections, then press **Send test**.

**"The channel's address isn't one Zimam sends to."**
The saved webhook URL or token does not match the provider's address pattern. Press **Edit** and put in the right one.

**"No email server is set."**
Press **Email server** and fill it in.

**"This host is a link-local address (*address*), which Zimam never connects to."**
Use a different SMTP host. Private addresses are fine; link-local ones are not.

**"The mail server doesn't offer STARTTLS, so nothing was sent."**
Press **Email server** and change **Security**. Choose **TLS** if the server supports it, usually on port 465. For a relay on your private network that has no encryption, choose **None**. Before v0.8.1, STARTTLS sent such mail unencrypted.

**"Security can be None only when the host is on a private network."**
The host has a public address, or no address. Choose **STARTTLS** or **TLS**.

**"With Security set to None the connection isn't encrypted, so a username or password isn't allowed."**
Clear **Username** and **Password**, or choose **STARTTLS** or **TLS**.

**"The host *host* has no address. Check its name."**
The server can't look up the **Host**. Check its spelling and the server's DNS.

**Email fails with a connection or login error.**
Check the **Host**, **Port** and **Security** pairing (STARTTLS usually goes with 587, TLS with 465), and the **Username** and **Password**. Press **Send test** to see the server's error.

**You get no messages, and no error shows.**
Check that the channel is **On**, that it has the event ticked, and that the panel's queue worker is running: see [Monitoring](monitoring.md) and [Troubleshooting](troubleshooting.md). A problem that is still going is sent once, and again after 24 hours.

**You get too many messages.**
Untick events you do not need, or switch the channel **Off**.

Last checked against v1.1.2.
