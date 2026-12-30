# Node.js

Zimam can install Node.js on your server, so that deploy scripts can run `node`, `npm` and `npx`. This is how a site builds its front end during a deploy.

## What it does

- Installs one Node.js major version from NodeSource, never from Ubuntu's own package.
- Updates it to the newest release of the same major.
- Switches to another major, or removes Node.js.
- Tells you when a major's security support is about to end, or has ended.

There is one Node.js on the server, and every site uses it.

## Panel steps

Open **Node.js** in the panel menu. The page says whether Node.js is installed and which version. For an installed major, it also says when the major's security support ends.

### Install Node.js

1. Press **Install Node.js**.
2. Pick the **Major version**. Each option reads "Node *major* (supported until *date*)". The recommended one is selected for you.
3. Press **Install**.
4. Follow the job under **Jobs**.

The page offers only majors that are still supported.

### Update

Press **Update**, then confirm. This installs the newest release of the major you have. Sites keep running. A deploy that runs while Node.js updates may fail.

### Change the major version

1. Press **Change major version**.
2. Pick the **New major version**.
3. Confirm with your panel password and press **Change**.

Zimam first downloads the major you picked. If that fails, the Node.js you have stays as it is. Then it removes the installed Node.js and installs the new one. Global npm packages are removed with it.

### Uninstall

Press **Uninstall** and confirm with your panel password. Node.js, npm and npx are removed from the server. Deploy scripts that use them will fail.

## What Zimam changes on the server

| What | Where |
|---|---|
| The package | `nodejs`, from NodeSource |
| The NodeSource signing key | `/etc/apt/keyrings/zimam-nodesource.gpg` |
| The APT source | `/etc/apt/sources.list.d/zimam-nodesource.sources` |
| The APT pin | `/etc/apt/preferences.d/zimam-nodesource.pref` |

The source points at `https://deb.nodesource.com/node_<major>.x`, suite `nodistro`.

Zimam downloads NodeSource's key and checks it before it trusts it. The download must hold exactly one key, and its fingerprint must be `6F71F525282841EEDAF851B42F59B5F99B1BE0B4`. Zimam writes the files, runs `apt-get update` as a test, and puts the old files back if that fails.

The pin makes APT take `nodejs` from NodeSource only. Ubuntu's own `nodejs` package is blocked, so a failed NodeSource update never falls back to it. Other packages from NodeSource are blocked too. After an install, Zimam checks that the version belongs to the major you asked for and comes from NodeSource.

Once Node.js is installed, the maintenance run that Zimam sets up (it starts every 15 minutes) refreshes the NodeSource key about once a week. A failed refresh is recorded and tried again later.

Uninstalling purges `nodejs` and removes the key, the source and the pin.

## Limits and defaults

See also [Limits](../reference/limits.md).

- Two majors are on offer: Node 24, supported until 30 April 2028, and Node 26, supported until 30 April 2029.
- A major past its end date cannot be installed. Zimam refuses it and names the date.
- One major at a time. Another major replaces the installed one.
- Install and update jobs may run for 900 seconds. An uninstall may run for 600 seconds.

## What to do when it fails

**"Node *major*'s support ended on *date*, so it can't be installed."**
Pick a major that is still supported.

**"A site job is running and may be using Node.js. Try again when it has finished."**
Zimam refuses to uninstall Node.js, or to switch to another major, while any site job is queued or running, because a deploy may be using it. Wait for the jobs under **Jobs** to finish and try again.

**"Node.js isn't installed."**
There is nothing to uninstall.

**A deploy script that calls `node`, `npm` or `npx` fails.**
Node.js may not be installed, or you uninstalled it. Install it from the **Node.js** page. See [Deploys](deploys.md).

**The install fails while downloading the key or running `apt-get update`.**
Common causes are that the server cannot reach `deb.nodesource.com`, or that NodeSource served a different key than Zimam expects. The install stops before it removes anything, so if you were changing majors, the old Node.js keeps working. Check the server's network and try again. Open the job under **Jobs** for the exact message.

**"apt installed nodejs ..., not a NodeSource ... package."**
APT chose a package that is not NodeSource's for the major you asked for. Zimam does not count that as installed. Open the job under **Jobs** and try again.

**The page says "Zimam could not read whether Node.js is installed."**
The agent did not answer. Try again in a moment. If it keeps happening, see [Troubleshooting](troubleshooting.md).

**The page says support for your major has ended.**
Press **Change major version** and pick a supported major. Update only works while the major is supported, so the **Update** button is hidden once it ends.

Last checked against v1.1.2.
