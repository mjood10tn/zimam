# Deploys

## What it does

A deploy takes the head of a branch in a GitHub repository and makes it live as a new release, with no downtime. Each site has its own repository settings.

- Each deploy fetches the branch, unpacks the commit into a new release folder, runs Composer and your deploy script as the site user, then switches the site's `current` link to the new release in one step.
- If anything fails before the switch, the new release is removed and the live release keeps serving.
- You can roll back to any release Zimam kept.

Zimam serves the site from the repository's `public/` folder. A release without a `public/` folder is refused. This is true for static, PHP and Laravel sites.

Only GitHub repositories are supported. The server can read a repository in two ways:

- through a [GitHub connection](github.md) (from v1.2.0): connect your account once, then choose repositories from a list. No key and no webhook to add;
- with a deploy key: a key for each site, fetched over SSH. You add it, and the webhook, on GitHub.

## Panel steps

Open the site and select the **Deployments** tab.

### Connect from GitHub

With a [connected account](github.md), choose **From GitHub** under **How the server reads the repository**, then the repository and branch. See [Connect a repository to a site](github.md#connect-a-repository-to-a-site). To move a site that has a key, see [Move a live site from a deploy key](github.md#move-a-live-site-from-a-deploy-key).

### Connect with a deploy key

Choose **With a deploy key** under **How the server reads the repository**. The choice is shown only while the site has no connected repository.

1. Under **Repository**, enter **GitHub repository** as `owner/name` and **Branch**.
2. Press **Connect repository** and confirm with your password. The repository's code runs as the site user and can read its `.env`.
3. Under **Deploy key**, copy the key. Open the repository's deploy keys on GitHub (**Settings**, then **Deploy keys**), add the key and leave write access off.

The key's private half never leaves the site's home folder. GitHub lets one key serve only one repository, so each site has its own.

To change the repository or branch, edit the fields, press **Save repository** and confirm with your password. To replace the key, turn on **Make a new deploy key**, save and confirm with your password. The old key stops working, so add the new one to the repository before the next deploy.

### Deploy now

Press **Deploy now**. It deploys the head of the branch with the saved settings. The **Deployments** list, at the top of the tab, names what started each deploy, when, how it ended, and its commit and release. Press **Show log** to read a deploy's log.

### Deploy settings

Under **Deploy settings**, change the settings and press **Save settings**:

- **Auto-deploy**: deploy when GitHub reports a push to the branch.
- **Deploy script**: shell commands to run in the new release before it goes live. Saving a changed script asks for your password, because the script runs as the site user and can read its `.env`.
- **Run Composer**: runs `composer install --no-dev` before your script, when the release has a `composer.json`. For PHP and Laravel sites only.
- **Releases kept**: from 1 to 20.
- **Use the Laravel preset**: for Laravel sites. See [Laravel sites](laravel.md).

### Deploy on push

A site that uses the GitHub connection needs no webhook: turn on **Auto-deploy**. See [Turn on Auto-deploy](github.md#turn-on-auto-deploy).

For a site with a deploy key, under **Deploy on push**:

1. In the repository on GitHub, open **Settings**, then **Webhooks**, and add a webhook.
2. Use the **Payload URL** shown, content type `application/json`, the **Secret** and only the push event.
3. Turn on **Auto-deploy**.

The secret is shown once, when it is made. **Regenerate secret** makes a new one and asks for your password. GitHub's deliveries fail until you enter it in the webhook.

Two sites can deploy from the same repository. Give each its own webhook, with its own **Payload URL** and **Secret**. One push then deploys both.

A [panel restore](backups.md#restore-the-panel) keeps the webhook secret and deploy URL that were in use just before it, also if you made the site, connected it or changed its repository after the backup. A site gets new ones only when Zimam can't tell which are in use. The banner after the restore names those sites and says what to do: connect the repository again if the banner asks for it, press **Regenerate secret** and **Regenerate URL** on the site's **Deployments** tab, then update GitHub, or whatever calls the URL. If Zimam can't read the database from just before the restore, it uses the backup's secrets and URLs, and the banner says so.

### Deploy URL

Under **Deploy URL**, a `POST` to the URL deploys the head of the branch, for example from a CI job. Keep it secret: anyone with it can start a deploy. It is shown once. **Regenerate URL** replaces it and asks for your password. The old URL stops working at once.

### Roll back

Under **Releases**, the releases kept on the server are listed newest first, and the live one is marked **Live**. Press **Roll back** on another release and confirm with your password. That release goes live again at once. Its code runs as it was, but database migrations made since aren't undone.

## What Zimam changes on the server

### The site's files

| Path | What it is |
| --- | --- |
| `/home/s_<site>/site/repo.git` | A bare copy of the repository, fetched as the site user. Mode `0700`. |
| `/home/s_<site>/site/releases/<id>/` | One folder per release. The id is the UTC time and the first 7 characters of the commit, for example `20261208101500-1a2b3c4`. |
| `/home/s_<site>/site/current` | A link to the live release. A deploy or rollback switches it in one step. |
| `/home/s_<site>/.ssh/zimam_deploy` | The deploy key's private half, in a folder with mode `0700`. Not for a site on the GitHub connection. |
| `/home/s_<site>/.ssh/known_hosts` | GitHub's SSH host keys, pinned by Zimam. SSH refuses any other host key. |
| `/home/s_<site>/.composer`, `.cache/composer` | Composer's home and cache, mode `0700`. |

Zimam installs `git` and `unzip` the first time you connect a repository, if they are missing.

The first deploy that runs Composer downloads Composer 2.11.2 from `getcomposer.org`, checks it against a SHA-256 value built into the agent, and keeps it as `/usr/local/lib/zimam/composer/composer-2.11.2.phar`. The server needs to reach `getcomposer.org` once.

### The steps of a deploy

Every program from the repository, and every change in the site's home, runs as the site user.

1. Fetch the branch into `repo.git`: over SSH with the site's key, or over HTTPS with a token for that one repository, which is revoked right after the fetch.
2. Pick the commit: the branch's head, or the commit a push named. A push that arrives while another deploy of the site waits deploys the head. A named commit must be on the branch, and it must not be older than the live release's commit. A push that waited while a newer one deployed is refused. To go back, roll back.
3. Export the commit's tree into a new `releases/<id>`.
4. Link the shared `.env` and `storage` into the release, where the site has them. Whatever the repository ships under those names gives way.
5. Run Composer: `install --no-dev --no-interaction --prefer-dist --optimize-autoloader --no-progress`, with the site's PHP version, when the release has a `composer.json`.
6. Run the deploy script.
7. Tighten `bootstrap/cache`: the folder to `0700` and its files to `0600`.
8. Check that the release has a `public/` folder.
9. Switch `current` to the release and record it.
10. Mark the site's PHP version for a graceful reload, and restart the site's workers.
11. Remove old releases beyond **Releases kept**. The live release and the one before it always stay.

A rollback only does steps 9 and 10.

### The deploy script

The script runs with `bash -eo pipefail`, in the new release's folder, as the site user, before the release goes live. Any failing command stops the deploy. On a PHP or Laravel site, `php` is the site's PHP version. The script gets no input, and background processes it starts are stopped when it ends. If Node.js is installed, `node`, `npm` and `npx` work in it. See [Node.js](node.md).

## Limits and defaults

| What | Value |
| --- | --- |
| Repository | `owner/name`. The owner is 1 to 39 letters, digits or hyphens, and doesn't start with a hyphen. The name is 1 to 100 letters, digits, dots, underscores or hyphens, and doesn't end in `.git`. |
| Branch | 1 to 200 letters, digits, dots, underscores, hyphens and slashes, as Git allows. |
| Releases kept | 5 by default, from 1 to 20. |
| Deploy script | UTF-8 text, at most 64 KiB (65,536 bytes), no NUL characters. |
| One release | At most 1 GiB and 200,000 files. |
| Run time | A deploy stops after 30 minutes and may use up to 2 GiB of memory. Connecting a repository stops after 10 minutes. |
| GitHub not answering | A deploy of a site on the GitHub connection waits and tries again for up to 35 minutes. |
| Deploys from hooks | At most 6 a minute for each site, for the webhook and the deploy URL together. Deploys by an [AI tool](ai-access.md) count towards it. |
| Authenticated hook requests | At most 60 a minute for each site. |
| Failed hook requests | At most 30 a minute for each address and site name, and 120 a minute for each address in all. Over either limit, a request with a wrong signature or token gets 429. A request with the right one is never held back by failures. |
| Webhook payload | At most 1 MiB. For a larger push, use **Deploy now** or the deploy URL. |
| Waiting deploys | A site runs one job at a time, and at most one deploy waits. A deploy that finds one waiting deploys the head of the branch: it takes the place of the waiting one, which ends as superseded, or joins it if that deploys the head already. |

Deploy-on-push uses `POST /hooks/github/<site>` for a site with a deploy key, and `POST /hooks/github-app` for the GitHub connection, each signed with HMAC-SHA256, and the deploy URL is `POST /hooks/deploy/<site>/<token>`. A request with a wrong signature or token, or for an unknown site, answers 404. Callers that fail too often are slowed down (see the table above). Hooks are open to every address even if you limit the panel to an IP allowlist. The access log shows the token as `[redacted]` for the URL as the panel shows it. Nginx's error log can still hold the token after an upstream error, and access log lines from before 0.8.1 keep it until they rotate. To be sure, make a new deploy URL. See the [known limits](../security/model.md#accepted-risks).

See [Limits](../reference/limits.md).

## What to do when it fails

Open **Show log** for the deploy, or the site's **Jobs** tab.

- **The release has no `public/` folder.** Put the files to serve in `public/`, with `index.html` or `index.php`, or have the deploy script build it. The live release keeps serving. What Composer and the deploy script already did, such as database migrations, stays.
- **`Branch … isn't in …`.** The branch name is wrong or the branch was deleted.
- **A GitHub message**, such as **Zimam can’t read … any more**. See [the GitHub messages](troubleshooting.md#github-connection).
- **Git can't read the repository** (deploy key). Add the deploy key to the repository with **Settings**, then **Deploy keys**. If you made a new key, check that the old one isn't the one on GitHub. The key's fingerprint is on the tab.
- **A command in the script failed.** The log shows its output and exit status. The new release is removed.
- **`release … is live, but …`.** The new release went live, and something after the switch failed, such as restarting workers or removing old releases. The log says what.
- **The deploy is older than the live release.** A push that arrived late was refused on purpose. Deploy the head of the branch with **Deploy now**.
- **GitHub shows a failed delivery.** The reply says why: use the content type `application/json`, check that **Auto-deploy** is on and that the push was to the site's branch, and check the secret.
- **A hook answers 429.** The site or the caller reached a hook limit (see Limits). Wait a minute.
- **A button is disabled.** The site has a job that isn't finished.

More: [Troubleshooting](troubleshooting.md), [Logs](logs.md).

Last checked against v1.1.0.
