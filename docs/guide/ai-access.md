# AI access

Connect an AI app such as Claude or ChatGPT to your server. It can then answer questions about the server and do work on it, within the access you give it.

> **What was tested.** Claude on the web, the Claude phone app and Claude Code were connected to one server, with its panel behind Cloudflare, on a release candidate of v1.1.0. All three read the server's state. Claude on the web and Claude Code also read its logs. Claude on the web and Claude Code were also disconnected and connected again. A firewall change from Claude Code waited for approval and went back when nobody kept it. An hourly Claude task ran for 8 hours without a new sign-in. The other tools, such as setting up a site, were not tried with a real AI app. ChatGPT was not tested at all: its steps below follow its own documentation. Try AI access on a server you can throw away first.

## What it does

The panel serves an MCP (Model Context Protocol) address, `https://<your panel's domain>/mcp`. You give that address to an AI app. The app opens a page in your panel, where you sign in and tick what it may do. Zimam has no chat of its own, calls no AI service and runs no schedule for AI checks: your AI app does all of that.

- AI access is **off** until you turn it on. While it is off, the addresses AI apps use answer 404.
- It needs HTTPS on the panel.
- A tool sees only what you ticked. An action you didn't tick isn't offered to it, and a call to it is refused. One exception: `get_site` also shows that site's own problems that belong to other rows, such as its certificate, its workers and its failing security checks.
- Most risky changes wait for your approval in Zimam, even when **Write** is ticked. Some run at once, such as `deploy`, `run_backup` and `cancel_job`: the [boxes table](#choose-the-boxes) shows which. A [site that the tool has just created](#while-the-site-is-being-set-up) needs less approval while it is set up.
- What a tool reads leaves your server and goes to that AI app's provider. See [What leaves your server](../security/model.md#what-leaves-your-server).

Before you connect one, read [AI tools](../security/model.md#ai-tools) in the security model.

## Panel steps

### Turn it on

1. Open **AI access** in the menu, under **Panel**.
2. Press **Turn on AI access** and confirm with your password.
3. Under **Address**, press **Copy address**.

### Connect Claude

Claude offers custom connectors on [Free, Pro, Max, Ultra, Team and Enterprise](https://support.claude.com/en/articles/11175166-get-started-with-custom-connectors-using-remote-mcp). Free allows one.

On Free, Pro, Max or Ultra:

1. Open [claude.ai/customize/connectors](https://claude.ai/customize/connectors).
2. Press **+ Add**, then **Add custom connector**.
3. Enter the address and press **Continue**.
4. Under **Sign-in method**, choose **OAuth**. If Claude asks how it identifies itself, choose **Automatic registration (DCR)**. Zimam supports no other choice.
5. Press **Add**. If Claude shows **Connect**, press it.

On Team or Enterprise, an owner adds the connector first, under **Organization settings > Connectors**: **Add**, then **Custom** and **Web**. Each member then opens the connectors page and presses **Connect**. See Claude's [help page](https://support.claude.com/en/articles/11175166-get-started-with-custom-connectors-using-remote-mcp).

Claude reaches your panel from Anthropic's servers, so port 443 must be open to the internet. If the panel is behind Cloudflare, Cloudflare must let them through: see [What to do when it fails](#what-to-do-when-it-fails).

### Connect Claude Code

1. Run this command, with your own panel's domain:

   ```bash
   claude mcp add --transport http zimam https://panel.example.com/mcp
   ```

2. Start Claude Code, type `/mcp`, select `zimam` and sign in through your browser. You can also sign in from the terminal, with `claude mcp login zimam`.

In the Code tab of the Claude desktop app, `/mcp` may open a page that doesn't list `zimam`. Add `--scope user` to the command in step 1, sign in from the terminal, then start a new session in the app.

See Claude Code's [MCP documentation](https://code.claude.com/docs/en/mcp).

### Connect ChatGPT

ChatGPT offers custom MCP servers on [Business, Enterprise and Edu](https://help.openai.com/en/articles/12584461-connecting-custom-mcp-servers-in-chatgpt), on the web only. Plus and Pro aren't listed. On Business, only admins and owners can create them.

1. In ChatGPT on the web, go to **Plugins**.
2. Press the plus button, then **Add custom MCP server**.
3. Enter a name. Under **Connection**, enter the address.
4. Set the authentication to OAuth.
5. Read the risk warning, select **I understand and want to continue**, then press **Create as a plugin**.

### Approve the connection

The AI app opens your panel. Sign in as usual, with your two-factor code. The page says which app wants to connect and, after **It will be sent back to:**, where you will be sent afterwards.

- **Connect only if you started this yourself.** A stranger can start connecting their own AI account and send you the link. The page then looks right, and the tool you connect is theirs.
- The app's name is its own claim. The host it returns to is not. For any host other than `claude.ai`, `chatgpt.com` or your own computer (`localhost`, `127.0.0.1`, `[::1]`), the page warns **Zimam doesn't know this tool.**

Tick the boxes, enter your password and press **Connect**, or press **Cancel**. **Read only**, **Full access** and **Clear** set all the boxes at once (see [Full access](#full-access)).

### Choose the boxes

At first, **Read** is ticked everywhere except **Environment (.env)** and **GitHub repositories**, and no **Write** is ticked. Ticking **Write** ticks **Read**. Connecting a tool again starts from its boxes as they are now.

| Row | **Read** shows | **Write** runs at once | **Write** asks you each time |
| --- | --- | --- | --- |
| Server status and monitoring | `get_health`, `get_server_status`, `get_metrics` | nothing | nothing |
| Security checks | `get_security_checks` | `run_security_checks` | nothing |
| Logs | `list_logs`, `read_log` | nothing | nothing |
| Jobs | `list_jobs`, `get_job` | `cancel_job` | nothing |
| Sites and PHP version | `list_sites`, `get_site` | `create_site`, `retry_site_setup`, `switch_php` | `delete_site` |
| Domains and HTTPS | `get_domains` | `add_domain`, `issue_certificate` | `remove_domain` |
| Site security | `get_site_security` | nothing | `set_site_security` |
| Repository and deploys | `get_repository`, `list_deployments`, `list_releases` | `deploy`, `set_deploy_settings` | `connect_repository`, `set_deploy_script`, `rollback_site` |
| GitHub repositories (only with the [GitHub connection](#private-repositories-over-the-github-connection)) | `list_github_repositories` | nothing | nothing |
| Environment (.env) | `list_env_keys` (names only) | nothing | `set_env_values` |
| Databases and cache | `list_databases` | `create_database` | `connect_database`, `connect_cache`, `drop_database` |
| Workers and cron jobs | `list_workers`, `list_cron_jobs` | `restart_workers`, `set_scheduler` | `save_worker`, `delete_worker`, `save_cron_job`, `delete_cron_job` |
| PHP, MySQL, Valkey, Node.js | `get_software` | nothing | `install_software`, `uninstall_software`, `set_default_php` |
| Backups | `list_backup_plans`, `list_backup_runs` | `run_backup`, `create_backup_plan` | `edit_backup_plan`, `delete_backup_plan`, `restore_backup` |
| Notifications | `list_notification_channels` (no secrets) | nothing | `set_channel_events`, `test_channel` |
| Firewall, SSH, fail2ban, Cloudflare | `get_firewall`, `get_ssh`, `get_fail2ban`, `get_cloudflare` | nothing | `set_firewall_rules`, `set_ssh`, `set_fail2ban`, `unban_address`, `set_cloudflare` |
| OS updates and reboot | `get_os_updates` | nothing | `install_os_updates`, `set_auto_updates`, `reboot`, `cancel_reboot` |
| Zimam updates | `get_zimam_updates` | nothing | `upgrade_zimam`, `rollback_zimam`, `set_auto_patch`, `set_release_channel` |

Every connected tool also has `get_request`, for its own approval requests, and `get_job`, for jobs it started itself.

Things to know before you tick:

- **Read also shows deploy scripts, worker commands and cron commands.** Keep passwords out of them.
- **Logs, job errors, deploy scripts, worker commands and cron commands can hold passwords** that a program or you wrote there. Zimam masks only the tokens in setup links and deploy URLs, and the SMTP username where a mail server's refusal names it. Everything else reaches the AI app as it stands.
- **Write for Repository and deploys lets a tool read a site's `.env`** through the code it deploys, although no tool returns the values. The same holds for anything else the site's user can read. If the tool can also push to your GitHub repository, leave this **Write** off.
- **Read for GitHub repositories shows the tool the names of all repositories you allowed on GitHub**, the private ones too, with their default branches. It shows no code. Without this row, a tool that has **Write** for **Repository and deploys** can still try a name with `connect_repository`, and learns whether the connection can read it.
- **`cancel_job` works on every job**, also one that you approved, such as a restore. It runs at once.
- **`run_backup` runs at once**, up to once an hour for each plan, and each run deletes what the plan no longer keeps. With **Keep the last** 7 and no daily, weekly or monthly keeps, seven hours of runs can push out every older backup. Give the plan such keeps, or leave **Write** for Backups off.
- A backup plan that a tool makes gets `-` and four random characters after its name. A deleted plan's backups stay on the destination under its name, and a new plan with the same name that keeps fewer would delete them.
- `test_channel` and `set_channel_events` never show a channel's address or token. Adding channels, backup destinations and password-protection users stays in the panel, because they need secrets.
- No tool can connect or disconnect a GitHub account.
- No tool can change your sign-in, two-factor authentication, the IP allowlist, panel settings, AI access or setup links, or restore the panel's database.

### Full access

**Full access** ticks every box: **Read** in every row, and **Write** where the row has one. The button is on the page where a tool asks to connect and, for a connected tool, under **What it may do** on the **AI access** page. **Read only** and **Clear** stand beside it.

- A button only ticks boxes. Nothing is saved until you press **Connect** or **Save access**. Saving more access for a connected tool asks for your password, and the window lists every box that is added.
- It does not skip approvals. What the table marks as asking you each time still asks, except on a [site that the tool is setting up](#while-the-site-is-being-set-up).
- It ticks the boxes there are now. A row that a later release adds stays off until you tick it.

### Approve a request

Actions in the middle column of the table, such as `deploy`, `run_backup` and `cancel_job`, run at once. For an action in the last column, the tool answers with a link to `https://<your panel's domain>/admin/ai-requests/<id>`. Open it from the AI app, or from **Waiting for you** on the **AI access** page. The menu shows how many requests wait.

1. Sign in, if you aren't already.
2. Read **What will change**. It shows the old and the new values where something is replaced. Zimam writes this page. Text in a box may be the AI tool's own.
3. Enter your password and press **Approve**, or press **Refuse**. Nothing changes until you approve.

- A request ends after 1 hour, when you disconnect the tool, or when you take away its **Write** for that row. Each runs at most once.
- If the server changed since the page was drawn, nothing runs, and the page shows what would happen now. Read it again.
- For `connect_repository` through the GitHub connection, the page names the GitHub account and says whether the repository is private. If another repository has that name by the time you approve, nothing is connected.
- For `set_env_values`, the tool sends only the key names. You type the values on the page. They go straight to the site, and Zimam doesn't keep them or show them to the tool.
- A firewall, SSH or Cloudflare change that has a countdown keeps it. After you approve, you land on **Server security**, and only you can press **Keep**. Without that, the change goes back. `get_request` tells the tool whether it still waits, was kept, or wasn't recorded as kept in time. See [Server security](server-security.md).

### Set up a new site from a repository

With **Write** for **Sites and PHP version**, **Domains and HTTPS**, **Repository and deploys** and **Databases and cache**, you can ask, for example:

> Put my GitHub repository `acme/blog` on Zimam at `blog.example.com`.

The domain must already point at the server, and MySQL must be installed if the site needs a database. The tool works roughly like this:

1. `create_site` creates the site.
2. `create_database` and `connect_database` create the database and write a new password into the site's `.env`. The password is never returned.
3. `connect_repository` connects `acme/blog`. When its job has ended, `get_repository` gives the site's public deploy key and the link to the repository's deploy key page.
4. **You add the key on GitHub** (**Settings**, then **Deploy keys**), leave write access off, and tell the tool that you did. Every repository needs the key, public ones too, because Zimam fetches over SSH.
5. `deploy` deploys it, and the tool reads the log.
6. `issue_certificate` gets the certificate.

If your panel has the **GitHub** page and `acme` is an account you connected there, with `acme/blog` among the repositories you allowed, step 4 falls away: Zimam reads the repository through that connection, without a deploy key. If the connection can't read the repository, the site gets a deploy key as above. If GitHub doesn't answer or refuses the connection, the tool gets an error and connects nothing.

If `acme/blog` is private, step 3 then waits for your approval, unless you turned on [**Connect private repositories without asking**](#private-repositories-over-the-github-connection). Approving it ends the site's setup, so from then on `set_deploy_script`, `connect_database` and `connect_cache` ask you too.

A site that is connected already keeps its way. A tool can choose another repository for it, but it can't move a site from a deploy key to the GitHub connection or back. You do that on the site's **Deployments** tab. For a site on the GitHub connection, the other repository must be one that the same connection can read. If the panel and the server don't agree on how a site is connected, the tool gets an error that sends you to that tab.

The webhook secret and the deploy URL are never returned. For deploy on push, use **Regenerate secret** on the site's **Deployments** tab. See [Deploys](deploys.md).

#### While the site is being set up

A site that a tool created is **in setup** for that tool. On that site, four tools run without asking you, as long as the tool has **Write** for their rows:

- `connect_repository`
- `set_deploy_script`
- `connect_database`
- `connect_cache`

One case still asks: `connect_repository` for a private repository that Zimam would read through the GitHub connection (see [below](#private-repositories-over-the-github-connection)).

Until setup ends, the site's `.env` holds only what Zimam made, such as `APP_KEY` and the site's own database and cache passwords. A deploy script can still print those into a log that the tool can read.

Setup ends for good at the first of:

- a release goes live, also when that deploy fails afterwards, or a release is there, was there, or can't be accounted for when the tool calls;
- a deploy or a repository change whose outcome nobody heard;
- you open or save the site's `.env` in the panel;
- you save the repository form, or a changed deploy script, in the panel;
- you approve a request for one of the four tools above, or for `set_env_values`, on this site;
- a backup is restored into the site, by you or by a request you approved;
- you press **I checked it** (below);
- the tool is disconnected, also by turning AI access off, an account recovery or a panel restore.

#### Private repositories over the GitHub connection

This is for panels that have the **GitHub** page. With a deploy key, a tool can't put a private repository on a site alone, because you have to add the key on GitHub. Through the GitHub connection that step is gone. So a private repository always waits for your approval, also on a site that is being set up. Zimam asks GitHub at that moment whether the repository is private. A public one is connected without asking during setup.

**Connect private repositories without asking**, on the **AI access** page, turns that question off for sites that are being set up. It is off until you turn it on, which needs your password. **While it is on, an AI tool can put the code of any private repository you allowed on a public site, without asking you.** Turning it off works at once. It also goes off when you turn AI access off, at an account recovery, and at a panel restore.

#### After setup: check the code

A repository or deploy script that a tool set without asking stays, runs at every later deploy, and can read the `.env`. So the site's **Environment** tab, and the page of a `set_env_values` request, show **Code that an AI tool chose**: the repository, the branch and the whole script. It also shows the 10 newest other versions that the site's deploys ran before, and counts the rest. Read it before you put a password or key into the `.env`.

Press **I checked it** when you have read it. The note goes away, and from then on tools ask before they change this site's repository or deploy script.

- Code that already ran may have left something in the site's folders that later deploys run, whatever the script says now. Zimam can't find it. If you don't trust it, delete the site and create it again. That is the only sure way.
- Zimam also can't see a script that points `site/current` at its own copy of the code. Its releases list then doesn't show what the site serves. Such a site can serve visitors while it is still in setup, and the tool goes on without asking. Opening the site's `.env` in the panel, or pressing **I checked it**, ends setup.

### Scheduled health checks

`get_health` answers "is anything wrong?" from what the panel knows: the Dashboard's warnings, an agent that doesn't answer, jobs that failed in the last 24 hours (or up to 7 days), backup plans whose newest run failed, and failing security checks. It covers only the rows you let the tool read. `not_checked` names the rows it would cover that you didn't tick. Security checks that were inconclusive aren't in its answer: `get_security_checks` shows them.

For a check on a schedule, connect the tool with **Read** only. Claude runs [scheduled tasks](https://support.claude.com/en/articles/13854387-schedule-recurring-tasks-in-claude-cowork) on paid plans. Describe the task and how often it should run, then press **Schedule**. If one of the connector's tools is set to **Always ask**, a run may wait for your answer or finish without it. A prompt to start from:

> Every morning, call Zimam's `get_health` and `get_security_checks`. If `ok` is true, `not_checked` is empty and no security check is inconclusive, answer only "All good". Otherwise list each problem with its severity and link, name the inconclusive checks, and say what was not checked. Don't change anything.

### Manage connected tools

Each tool is under **Connected tools**, with where it returns to, when it was last used and from which address, and when you approved it.

- **What it may do** opens its boxes, with the same three [buttons](#full-access). Press **Save access**. Adding access asks for your password; removing access works at once.
- **Rename** changes the name shown for it. **Jobs** shows that name beside the jobs it started.
- **Disconnect** works at once, with no password. It also ends the tool's open requests and the setup of its sites.
- **Turn off AI access** disconnects every tool. Turning it on again brings none of them back.

Disconnecting, turning AI access off and an account recovery don't undo anything. Jobs that already run, or still wait to start, go on: cancel them under **Jobs**. What a tool set up stays, such as a repository, a deploy script, workers, cron jobs and backup plans. If you don't trust the tool, check those.

A connected tool works from any address, without your panel's password or two-factor code, so protect your account at the AI provider and look at **Last used**.

Also disconnecting:

- **Account recovery.** Using a setup link from `zimam-agent panel setup-link` to reset your account disconnects every tool. AI access stays on. Only printing the link changes nothing. See [Recovery](recovery.md#get-a-new-setup-link).
- **A panel restore**, and **Undo restore**, disconnect every tool and end every open request. AI access is then on or off as in the database that was put in place. If the restore fails and the database from before comes back, its tools may stay connected, so check **Connected tools**. A restore [by hand](recovery.md#restore-the-panels-database-by-hand) disconnects them with a command in its steps.

## What Zimam changes on the server

- The first time you turn AI access on, the panel makes a signing key pair in `/home/zimam/panel/shared/storage`, readable only by `zimam`. Upgrades keep it.
- The panel's database stores each connected tool (name, return host, boxes, last use and address) and its requests. What the tool sent with a request, such as a script or a command, is stored as it stands. What you type on the request's page isn't stored.
- Jobs that a tool starts are ordinary jobs: the agent does them as it does the panel's, and its audit log records them as the panel's.
- The nightly clean-up deletes finished requests and disconnected tools after the audit log's retention. See [Settings](../reference/settings.md#ai-access).
- The addresses AI apps call are open to every address, also with the panel's IP allowlist on: `/mcp`, `/oauth/register`, `/oauth/token` and the three under `/.well-known/`. The page where you approve a connection, `/oauth/authorize`, and the request pages stay behind the allowlist.

## Limits and defaults

- 60 requests and 10 write calls a minute for each tool. 6 deploys a minute for each site, counted together with the deploy hooks. 2 calls at once across all tools.
- 20 connected tools. 10 open requests for each tool, each open for 1 hour.
- An access token lasts 1 hour. The app renews it by itself. A tool unused for 90 days must connect again.
- 10 new app registrations an hour for each address. Everyone who comes from the AI provider's addresses shares them.
- One `run_backup` an hour for each plan. Any run of the plan that left a backup counts, also a scheduled one or yours. A tool makes no new plan once there are 20.
- A log answer has at most 200 lines or 64 KiB. A search goes through at most the newest 2,000 lines of a log; long lines mean fewer. The site's Nginx access log, the kernel and SSH journals, and the Certbot, APT history and unattended-upgrades logs are searched whole; if such a search can't finish, it too covers only the newest lines. The answer's `stopped` says `recent` when older lines were not searched.

All limits, with where each is set, are on the [limits page](../reference/limits.md#ai-access).

## What to do when it fails

**The tool stopped working.** It may have been unused for 90 days, or disconnected: by you, by turning AI access off, by an account recovery or by a panel restore. Connect it again from the AI app. If that doesn't work, remove Zimam there and add it again.

**The app gets 404.** AI access is off, or the app isn't using `https`.

**The app gets 403, and the panel is behind Cloudflare.** Cloudflare may be asking the app to prove that it isn't a bot, which an app can't do. The answer then has the header `cf-mitigated: challenge`, and the request never reaches Zimam. In Cloudflare, **Security > Analytics > Events** shows under **Service** which of its products did it. Make an exception there for only the addresses AI apps call, if your plan allows one. Turning that protection off instead takes it away from every site on the domain.

**"Zimam can't use the link this tool opened."** The link is incomplete or more than a day old, comes from a tool you disconnected, or asks for something Zimam doesn't offer, such as any scope other than `mcp:use`. Start again in the AI app, or remove Zimam there and add it again.

**"This page is out of date."** The page was open too long, another tool opened one like it, or Zimam was open in another tab. Close other Zimam tabs and start again in the AI app.

**The connect page answers 403.** Your browser's address isn't on the panel's IP allowlist.

**Registration fails or takes long.** Someone else may have used up the hour's 10 registrations from the same address. Wait up to an hour.

**"Zimam connects at most 20 tools."** Disconnect one first.

**Too many calls.** Wait a minute, then try again.

**"AI tools can't connect until you turn AI access off and on again"** after a restore. The signing keys could not be made. Do what it says.

**A site lost its database connection after `connect_database` or `connect_cache`.** The new password may be in force without being in the `.env`. Run it again. A site with a cached config, which the Laravel preset makes, needs a deploy right after.

Last checked against v1.1.0.
