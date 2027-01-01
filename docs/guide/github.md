# GitHub

From v1.2.0.

## What it does

You connect your GitHub account to the panel once. After that, a site's repository is chosen from a list, and pushes to it can deploy the site. You add no key and no webhook on GitHub.

For each account you connect, GitHub makes a small private app, a GitHub App, in that account. Only your panel has the app's private key. The app can read the repositories you allow and tells the panel about pushes.

The other way, a [deploy key](deploys.md#connect-with-a-deploy-key) for each site, still works. Each site uses one of the two.

| | GitHub connection | Deploy key |
| --- | --- | --- |
| What you do on GitHub for a new site | Nothing, if its repository is allowed already | Add the site's key to the repository |
| Deploy on push | One webhook, on the app, for all its repositories | One webhook for each site, added by you |
| What the server keeps for the site | No permanent credential. Each deploy gets a token for that one repository | A private key in the site's home |
| What someone who breaks into the panel can read | Every repository you allowed the app | The repositories connected to sites, through those sites |

## What you need

- The panel open over **HTTPS**. Without it, **Connect GitHub** is disabled and the page says why.
- GitHub must reach the panel from the internet, to report pushes. The address is `https://<your panel's domain>/hooks/github-app`. An IP allowlist doesn't block it.
- The server must reach `github.com` and `api.github.com` over HTTPS.
- A GitHub account that has the repositories. For an organization, you need the right to create a GitHub App in it, and an owner of the organization may have to approve the installation.

## Panel steps

### Connect a personal account

1. Sign in to GitHub in the same browser, as the account that has the repositories. GitHub makes the app in the account you are signed in to.
2. In the panel, open **GitHub** (in the **Panel** group) and press **Connect GitHub**.
3. Under **Which account has the repositories?**, choose **My personal account**. Enter your **Current password** and press **Continue to GitHub**.
4. GitHub opens and asks you to create the app. The name it offers is `Zimam`, your panel's domain and four random characters, cut to GitHub's limit. You can change it there. Confirm.
5. GitHub sends you back to the panel, which gets the app's key and sends you on to GitHub again.
6. On GitHub, choose **Only select repositories**, pick the repositories you deploy, and install the app.
7. GitHub sends you to the panel's **GitHub** page. The account shows as **Connected**.

Do steps 3 to 5 within an hour, in the same browser and without signing out of the panel. Installing the app (step 6) can wait. If the attempt expires, delete any app GitHub created for it and start again.

### Connect an organization

The steps are the same, with these differences:

1. At step 3, choose **An organization** and enter **Name of the organization** as in its address, `github.com/name`. GitHub then makes the app in the organization.
2. At step 6, if you aren't allowed to install apps in the organization, GitHub asks an owner to approve. The panel shows the account as **Waiting for approval on GitHub**.
3. When the owner has approved, open the **GitHub** page or press **Check again**. GitHub also tells the panel by itself.

To connect another account, use **Connect GitHub** again, under **Connect another account**. Each account gets an app of its own, so two accounts mean two apps. A private app can be installed only on the account that owns it. An account has one connection at a time.

### Choose the repositories on GitHub

The panel can't add or remove a repository. You do that on GitHub.

1. On the **GitHub** page, press **Manage on GitHub** on the account.
2. Change which repositories the app may read, and save.

Under **Repositories**, the page shows how many are allowed. Allow only the repositories you deploy: someone who breaks into the panel could read every repository you allow. With **All repositories**, the app can read new ones too as you create them.

### Connect a repository to a site

1. Open the site's **Deployments** tab.
2. Under **How the server reads the repository**, choose **From GitHub**. It is chosen already when an account is connected. Without one, the tab has **Open the GitHub page**.
3. Choose the **Repository**. A private one is marked **(private)**. A name Zimam can't use is marked and can't be chosen. To find one, type in the field. If you allowed it on GitHub just now, press **Refresh the list**.
4. Choose the **Branch**. The repository's default branch is chosen for you. A name that isn't in the list can be typed.
5. Press **Connect repository**, enter your **Current password** and confirm. The repository's code runs as the site's user and can read the site's `.env`.
6. Press **Deploy now**.

The tab then shows the **Repository**, the **Branch** and, under **Read through**, the account. To change the repository or branch, press **Choose another repository or branch**, or **Keep the current one** to close the list again. The new repository must be readable by a connected account.

### Turn on Auto-deploy

1. On the **Deployments** tab, under **Deploy settings**, turn on **Auto-deploy**.
2. Press **Save settings**.

A push to the site's branch then deploys. There is no webhook to add: the app has one webhook for all its repositories, and the panel sends each push to every site that uses that repository and branch with **Auto-deploy** on. The **Deploy URL** works as before.

### Move a live site from a deploy key

The live site keeps serving while you do this.

1. Connect the account, and allow the site's repository.
2. On the site's **Deployments** tab, press **Use the GitHub connection**. The site's repository and branch are chosen already when the list has them.
3. Press **Connect repository**. The dialog asks **Use the GitHub connection for …?** Enter your password and press **Use the GitHub connection**.
4. Press **Deploy now**.

What happens:

- From the switch on, pushes come through the app. The site's old webhook answers that it is ignored and deploys nothing.
- **Auto-deploy**, the deploy script and the other settings stay.
- The deploy key stays on the server until a deploy through the connection succeeds as a whole. That deploy deletes it.
- The tab then says that the old key is gone from the server, with links to the repository's deploy keys and webhooks.

Then, on GitHub:

1. In the repository, open **Settings**, then **Deploy keys**, and delete the site's key.
2. Open **Settings**, then **Webhooks**, and delete the webhook whose address ends in `/hooks/github/<site>`. Leave any other webhook.

A push that reaches GitHub at the moment of the switch can deploy twice or not at all. See [Known issues](../known-issues.md#the-github-connection).

### Go back to a deploy key

1. On the **Deployments** tab, press **Go back to the deploy key**.
2. Read the dialog, enter your password and confirm.

Before the first successful deploy through the connection, the server still has the old key, and the tab shows it again. After that, the server makes a new one. Either way:

1. Check that the key shown on the tab is a deploy key of the repository on GitHub, with write access off. GitHub lets a key serve only one repository.
2. If the repository doesn't have the site's webhook, add it with the **Payload URL** shown. Press **Regenerate secret** to get a secret for it. See [Deploy on push](deploys.md#deploy-on-push).
3. Press **Deploy now**.

### Account states

The **GitHub** page asks GitHub about each account when you open it. **Check again** asks once more.

| State | What it means | What to do |
| --- | --- | --- |
| **Connected** | Deploys and pushes work. | Nothing. |
| **Not finished** | The app is made, but it was never installed. | Press **Continue on GitHub** and choose the repositories. If you deleted the app on GitHub, press **Remove** and start again. |
| **Waiting for approval on GitHub** | An organization's app was never installed. An owner may have to approve it. | Wait for the approval, then press **Check again**. If GitHub sent no request, press **Continue on GitHub**. |
| **Suspended** | The app is suspended on GitHub. New deploys fail. | Unsuspend it on GitHub (**Manage on GitHub**), then press **Check again**. |
| **Not connected any more** | The app was uninstalled or deleted on GitHub. New deploys fail. | Press **Connect again**, or **Remove**. |
| **Key refused** | GitHub refuses the app's key. New deploys fail. | Check the server's clock (`timedatectl`), then **Check again**. If it stays, press **Disconnect** and connect again. |

Live sites keep serving in every state. Only new deploys are affected.

### Suspend, remove and reconnect

- **Suspend** an app on GitHub to stop it for a while without losing the connection. Unsuspend it to go on.
- **Uninstall** or delete the app on GitHub, and the account becomes **Not connected any more**.
- **Connect again** makes a new app for the account and asks you to choose the repositories again. Sites are tied to the account's and the repository's GitHub numbers, so they deploy again with no other step, if you allow the same repositories. The old app can still be registered on GitHub: delete it there.

### Disconnect

1. On the **GitHub** page, press **Disconnect** on the account (**Remove** for one that isn't installed).
2. The dialog names the sites that deploy from it. Enter your password and confirm.

Zimam uninstalls the app and deletes its private key. The sites stay online, but can't deploy until you connect the account again. You can also switch each to a deploy key.

GitHub has no way for Zimam to delete the app's registration. Open the app (the message has **Open on GitHub**) and delete it under **Advanced**. If GitHub couldn't be reached, the message says the account is disconnected here only: uninstall and delete the app on GitHub yourself.

### Renamed repositories and accounts

Zimam knows a repository and an account by GitHub's number, not by name. A renamed repository keeps deploying, and the panel takes its new name at the next deploy. A renamed account keeps working too; the **GitHub** page shows the new name once it has asked GitHub. A repository moved to another account, or deleted, can't be read any more: allow it on a connected account, or choose another one. A new repository under an old name is not the same repository, and isn't deployed by mistake.

### What the app may read

The app asks for **Contents**, read only, and **Metadata**, read only, and for the push event. It can't change anything on GitHub.

For each repository you allow, the panel can read its code, all its branches and its history. The panel uses this to list repositories and branches and to fetch a site's code. Each deploy gets a token for one repository, read only and valid for an hour. The server asks GitHub to revoke it as soon as the fetch is over, before Composer and your deploy script run.

Zimam never signs in to GitHub as you, and doesn't keep the app's client secret. More: [Security model](../security/model.md).

### Restore and undo

A [panel restore](backups.md#restore-the-panel) keeps the GitHub accounts connected just before it, and an [undo](backups.md#restore-the-panel) puts back those in the database it restores. So one you connected or disconnected in between can differ after an undo. Read the banner, and look at the **GitHub** page.

## What Zimam changes on the server

- The panel's database holds, for each account, the app's numbers, its private key and its webhook secret, both encrypted with the panel's key. Panel backups hold them too.
- A site that uses the connection has no deploy key. Its copy of the repository is fetched over HTTPS. See [Deploys](deploys.md#what-zimam-changes-on-the-server).
- A deploy's token waits in `/run/zimam/job-secrets/`, in memory, until the job starts. See [Paths](../reference/paths.md).
- Nginx's access log leaves out the query of `/github/callback`, which holds GitHub's one-time code.

## Limits and defaults

| What | Value |
| --- | --- |
| Repositories listed | At most 2,000 for each account. The list shows 50 at a time; type to find others. |
| Branches listed | At most 1,000. Type a name that isn't listed. |
| The list of repositories | Kept for 5 minutes. **Refresh the list** asks GitHub again. |
| Connecting an account | One hour from **Continue to GitHub** until GitHub sends you back. Installing can wait. |
| A deploy while GitHub doesn't answer | Waits and tries again for up to 35 minutes. |
| Webhook payload | At most 1 MiB, as for a site's own webhook. |

See [Limits](../reference/limits.md).

## What to do when it fails

- **The GitHub account … is connected already**, or **has a connection already**. The old connection stays. Delete the new app on GitHub: open it and choose **Advanced**.
- **No repositories are allowed yet.** Press **Allow repositories on GitHub**, then **Refresh the list**.
- **Connect GitHub is disabled, the connection fails, or a deploy fails.** See [the GitHub messages](troubleshooting.md#github-connection).
- **A push doesn't deploy.** Check that **Auto-deploy** is on and the push is to the site's branch. On GitHub, open the app's settings, then **Advanced**, and read **Recent Deliveries**: each reply says why.

More: [Troubleshooting](troubleshooting.md), [Known issues](../known-issues.md#the-github-connection).
