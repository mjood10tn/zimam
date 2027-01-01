# Create your first site

## What it does

This page walks you through your first site, from DNS to a page served over HTTPS. The example is a static site at `demo.example.com`. A PHP or Laravel site goes through the same steps. They differ only in the **Type** you pick and in the PHP version.

You need a working install. See [Install Zimam](install.md).

## Panel steps

### 1. Point the domain at the server

Create an `A` record for the site's domain, and an `AAAA` record if the server has an IPv6 address:

```
demo.example.com.  A  203.0.113.10
```

Zimam checks that every name on the certificate resolves before it asks Let's Encrypt for a certificate, so do this first.

### 2. Create the site

1. Open **Sites** and press **New site**.
2. Fill in the form:
   - **Name**: names the site's folder and the site user. You can't change it later. Try `demo`. The name rules are in [Sites](sites.md#create-a-site).
   - **Domain**: `demo.example.com`.
   - **Also answer on www.\<domain\>**: adds the `www` name as an extra domain that redirects to the main one. It is ticked for you for a two-label domain such as `example.com`, and not for `demo.example.com`. If it is ticked, give the `www` name a DNS record too, or the certificate request fails. See [Sites](sites.md#create-a-site).
   - **Type**: **PHP**, **Laravel** or **Static**. Pick **Static** here.
   - **PHP version**: shown for **PHP** and **Laravel** only. It starts on the server's default version.
3. Press **Create**.

The panel opens the site's page. Its **Status** shows **Provisioning** and then **Active**. If it shows **Failed**, read the message at the top of the **Overview** tab and press **Retry**. See [What to do when it fails](#what-to-do-when-it-fails).

### 3. Look at the placeholder

On the **Overview** tab, the **Address** shows `http://demo.example.com`. Open it. A new site serves a placeholder page: "Zimam site demo is ready." A PHP or Laravel site also prints its PHP version.

### 4. Get a certificate

1. On the site's page, press **Issue certificate**.
2. Read the dialog and press **Issue certificate** again.
3. Watch **Certificate** on the **Overview** tab. It changes from **Issuing…** to **Issued, expires** and a date.

Once it is issued, the site redirects HTTP to HTTPS, and Zimam renews the certificate on its own. See [Certificates](certificates.md).

### 5. Put your content on the site

The site user can't sign in, so content arrives through a Git deploy.

1. Put your files in a `public/` folder in a GitHub repository. For a static site, include `index.html`.
2. Open the **Deployments** tab and connect the repository in one of two ways:
   - With a [connected GitHub account](github.md) (from v1.2.0): choose **From GitHub**, then the **Repository** and **Branch**, press **Connect repository** and confirm with your password.
   - With a deploy key: choose **With a deploy key**, enter **GitHub repository** (`owner/name`) and **Branch**, press **Connect repository** and confirm. Then add the deploy key the tab shows to the repository on GitHub, with write access off.
3. Press **Deploy now**.

See [Deploys](deploys.md) for the whole flow. For a Laravel app, see [Laravel sites](laravel.md).

## What Zimam changes on the server

For a site named `demo` on `demo.example.com`, Zimam creates:

- the site user `s_demo`, with the home `/home/s_demo`, and the files under `/home/s_demo/site/` (the placeholder and a `current` link to it);
- an Nginx vhost, `/etc/nginx/sites-available/zimam-demo.conf`, and its logs in `/var/log/zimam/sites/demo/`;
- a PHP-FPM pool, for PHP and Laravel sites;
- after you issue a certificate, the Certbot lineage `zimam-demo`.

See [Creating a site](sites.md#creating-a-site) for the full table and [Paths](../reference/paths.md) for every path.

## Limits and defaults

- A site has one main domain and up to 20 extra domains, and one certificate covers them all. See [Domains](sites.md#domains).
- Name, domain and security defaults: see [Sites](sites.md#limits-and-defaults).
- Creating a site, and getting a certificate, each run as a job that is stopped after 5 minutes.

See [Limits](../reference/limits.md).

## What to do when it fails

- **The form refuses the name or domain.** Read the message under the field. A domain needs at least two labels and no wildcard.
- **The site is Failed.** Open the **Jobs** tab for the log. Fix the cause and press **Retry**. Retrying continues where the last attempt stopped.
- **The certificate fails.** The most common causes are a DNS record (for the main domain or an extra one) that doesn't point at this server, and a closed port 80. Fix them and press **Retry certificate**. See [Certificates](certificates.md).
- **The page is not the placeholder.** DNS may not have reached your resolver yet. Wait and try again.
- **The panel says the agent isn't answering.** See [Troubleshooting](troubleshooting.md#the-panel-says-it-cant-reach-the-agent).

Last checked against v1.1.0.
