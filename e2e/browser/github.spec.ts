// v1.2.0's GitHub connection, end to end (--project v12-github): the owner
// connects an organization's account and installs the app; a site takes its
// private repository from the list, deploys it without a deploy key,
// deploys again after GitHub failed once, deploys on a signed push to the
// app's webhook, and moves to a deploy key and back; an AI tool connects the
// same repository to a new site, asks first, and deploys it; the account is
// disconnected.
// e2e/scenarios/v12-github-page.sh runs it: there the Git host plays
// github.com for this browser and api.github.com for the panel. It leaves no
// connection, no site and AI access off.
//
// The code that GitHub sends back stands for the app's private key, and an
// access token reads the repository. The code, the state and the tokens are
// looked for in the logs and the panel's database, on stdin, and an assertion
// about them says only whether it held.
//
// It takes screenshots at 400 and 1280 px into $E2E_WORK/screens, which
// aren't checked.
import { execFileSync } from 'node:child_process';
import { mkdirSync, readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { expect, type Page } from '@playwright/test';
import { AiTool, approve, confirm, domain, loadAdmin, openTab, panel, panelRequest, scenario, settle, signInAsAdmin, test, untilText, work } from './support.ts';

const minutes = 60_000;
const organization = 'zimam-e2e';
const repository = `${organization}/laravel-app`;
const site = 'cloud';
const screens = `${work}/screens`;
const asSh = fileURLToPath(new URL('../scripts/as.sh', import.meta.url));
const githostSh = fileURLToPath(new URL('../githost/githost.sh', import.meta.url));

// v02-deploy.sh's steps are for this site.
process.env.V02_SITE = site;

const accountRow = (page: Page) => page.getByRole('listitem').filter({ has: page.getByRole('heading', { name: organization, exact: true }) });

// search runs a command in the container that gets the values on stdin, and
// returns the numbers it prints.
function search(user: string, command: string[], values: string[]): number[] {
  const found = execFileSync('bash', [asSh, user, ...command], { encoding: 'utf8', input: `${values.join('\n')}\n` });
  return found.trim().split(' ').map(Number);
}

// inLogs counts the lines with one of the values in Nginx's, the panel's and
// the journal's logs, and the lines with a masked callback.
function inLogs(values: string[]): number[] {
  return search(
    'root',
    [
      'bash',
      '-c',
      `patterns=$(cat)
      logs() { zcat -f /var/log/nginx/*log* /home/zimam/panel/shared/storage/logs/* 2>/dev/null; journalctl -a --no-pager; }
      echo "$(logs | grep -c -F -f <(printf '%s\\n' "$patterns")) $(logs | grep -c -F '/github/callback?[redacted]')"`,
    ],
    values,
  );
}

// inDatabase counts the values in the rows of every table of the panel's
// database, and its sessions, which are Base64 there.
function inDatabase(values: string[]): number[] {
  return search(
    'zimam',
    [
      'python3',
      '-I',
      '-c',
      `import base64, sqlite3, sys
values = sys.stdin.read().split()
db = sqlite3.connect("/home/zimam/panel/shared/database.sqlite")
sessions = [base64.b64decode(payload).decode() for (payload,) in db.execute("select payload from sessions")]
tables = [name for (name,) in db.execute("select name from sqlite_master where type = 'table'")]
rest = [str(row) for table in tables for row in db.execute(f'select * from "{table}"')]
print(sum(value in text for value in values for text in sessions + rest), len(sessions))`,
    ],
    values,
  );
}

// githost runs one of the Git host's commands, and returns what it prints.
function githost(...command: string[]): string {
  return execFileSync('bash', [githostSh, ...command], { encoding: 'utf8' });
}

// deployJobs counts the panel's deploy jobs, waiting ones included.
function deployJobs(): number {
  const count = `import sqlite3
print(sqlite3.connect("/home/zimam/panel/shared/database.sqlite").execute("select count(*) from agent_jobs where command = 'site.deploy'").fetchone()[0])`;
  return search('zimam', ['python3', '-I', '-c', count], [])[0];
}

// keyFiles counts the files of the deploy key in the home of the site.
function keyFiles(name: string): number {
  return search('root', ['bash', '-c', `find /home/s_${name} -name 'zimam_deploy*' | wc -l`], [])[0];
}

// noTokenStayed looks for every access token GitHub made, and for `more`, in
// the logs, the panel's database, the agent's folders and the site's home.
function noTokenStayed(name: string, more: string[] = []): void {
  // As v12-github.sh: the start of each token, and of its form in the HTTP header.
  const tokens = githost('made').trim().split('\n');
  // The list, the connection and four deploys each had one at least.
  expect(tokens.length, 'tokens that GitHub made').toBeGreaterThanOrEqual(5);
  const starts = tokens.map((token) => token.slice(0, 30));
  const values = [...starts, ...starts.map((start) => Buffer.from(start).toString('base64')), ...more];
  expect(inLogs(values)[0], 'lines with a token in the logs').toBe(0);
  expect(inDatabase(values)[0], "rows with a token in the panel's database").toBe(0);
  // A file that holds the first one shows that the search finds what is there.
  const [files] = search(
    'root',
    [
      'bash',
      '-c',
      `values=$(cat) canary=/home/s_${name}/e2e-canary
      head -n 1 <<<"$values" >"$canary"
      grep -rlaF -f - /var/lib/zimam /var/log/zimam /run/zimam /home/zimam/panel/shared /home/s_${name} <<<"$values" | wc -l
      rm -f "$canary"`,
    ],
    values,
  );
  expect(files, 'files with a token, with the one made here').toBe(1);
}

async function screenshots(page: Page, name: string): Promise<void> {
  mkdirSync(screens, { recursive: true });
  const size = page.viewportSize();
  for (const width of [400, 1280]) {
    await page.setViewportSize({ width, height: 900 });
    await page.screenshot({ path: `${screens}/${name}-${width}.png`, fullPage: true, animations: 'disabled' });
  }
  if (size !== null) {
    await page.setViewportSize(size);
  }
}

test('a GitHub account is connected through an app of its own', async ({ page }) => {
  await signInAsAdmin(page);
  await page.goto(`${panel}/admin/github`);
  await screenshots(page, 'github-empty');

  const callback = page.waitForRequest((request) => request.url().startsWith(`${panel}/github/callback?`));
  await confirm(
    page,
    page.getByRole('button', { name: 'Connect GitHub', exact: true }),
    'Connect GitHub',
    'Continue to GitHub',
    'mountAction',
    async (dialog) => {
      await dialog.getByRole('radio', { name: 'An organization' }).check();
      await dialog.getByLabel('Name of the organization').fill(organization);
    },
  );
  await page.getByRole('button', { name: `Create GitHub App for ${organization}` }).click();
  const sent = new URL((await callback).url()).searchParams;
  const kept = [sent.get('code') ?? '', sent.get('state') ?? ''];
  expect(kept.every((value) => value.length >= 40), 'GitHub sent a code and the state').toBe(true);
  await expect(page.getByRole('button', { name: 'Install', exact: true })).toBeVisible();

  // Anyone can write the address GitHub sends the owner back to: the page asks GitHub, which knows no installation yet.
  await page.goto(`${panel}/github/installed?installation_id=33000&setup_action=install`);
  await expect(page).toHaveURL(`${panel}/admin/github`);
  const account = accountRow(page);
  await expect(account.getByText('Waiting for approval on GitHub')).toBeVisible();
  await screenshots(page, 'github-waiting');

  await account.getByRole('link', { name: `Continue with ${organization} on GitHub` }).click();
  await page.getByRole('button', { name: 'Install', exact: true }).click();
  await expect(page).toHaveURL(`${panel}/admin/github`);
  await expect(account.getByText('Connected', { exact: true })).toBeVisible();
  await expect(account.getByText('One that you selected')).toBeVisible();
  await screenshots(page, 'github-connected');

  // An error page stays at the callback's address, and the browser then names it as the referrer.
  await panelRequest(`${panel}/admin/login`, { headers: { referer: `${panel}/github/callback?code=${kept[0]}&state=${kept[1]}` } });
  const [logged, masked] = inLogs(kept);
  expect(masked, "Nginx's log has the callback and the referrer, both masked").toBeGreaterThanOrEqual(2);
  expect(logged, 'lines with the code or the state in the logs').toBe(0);
  const [stored, sessions] = inDatabase(kept);
  expect(sessions, "the search reads the panel's sessions").toBeGreaterThan(0);
  expect(stored, "rows with the code or the state in the panel's database").toBe(0);
});

test('a site deploys a private repository from the list, without a deploy key', async ({ page }) => {
  test.setTimeout(30 * minutes);
  await signInAsAdmin(page);
  await page.goto(`${panel}/admin/sites/create`);
  await page.getByRole('textbox', { name: /^Name/ }).fill(site);
  await page.getByRole('textbox', { name: /^Domain/ }).fill(`${site}.${domain}`);
  await page.locator('label[for="form.type-laravel"]').click();
  await page.getByRole('combobox', { name: /^PHP version/ }).selectOption('8.4');
  await page.getByRole('button', { name: 'Create', exact: true }).click();
  await expect(page).toHaveURL(/\/admin\/sites\/\d+$/);
  const url = page.url();
  await untilText(page, /Status\s+Active/, /Status\s+Failed/, 5 * minutes);

  await test.step('the repository comes from the list, with its default branch', async () => {
    await openTab(page, url, 'Deployments');
    await page.getByRole('radio', { name: 'From GitHub' }).check();
    await expect(page.getByText('Asking GitHub for the repositories')).toHaveCount(0);
    await page.getByRole('button', { name: /^Repository/ }).click();
    await page.getByRole('combobox', { name: /^Repository.*: Search$/ }).fill('laravel');
    await page.getByRole('option', { name: `${repository} (private)` }).click();
    await expect(page.getByRole('button', { name: /^Branch/ })).toHaveText('main');
    await screenshots(page, 'github-repository');
    scenario('v02-deploy.sh', 'mark');
    // The list hands its choice to the tab with an event, and the tab asks for the password.
    await confirm(page, page.getByRole('button', { name: 'Connect repository', exact: true }), `Connect ${repository}, branch main?`, 'Connect repository', '__dispatch');
    scenario('v02-deploy.sh', 'wait', 'site.repo', 'succeeded');
    await openTab(page, url, 'Deployments');
    await expect(page.getByText(`The GitHub connection for ${organization}`)).toBeVisible();
    await expect(page.getByRole('heading', { name: 'Deploy key' })).toHaveCount(0);
    expect(keyFiles(site), 'files of a deploy key in the home of the site').toBe(0);
  });

  await test.step('it deploys', async () => {
    scenario('v02-deploy.sh', 'commit', 'cloud-1');
    scenario('v02-deploy.sh', 'mark');
    await page.getByRole('button', { name: 'Deploy now', exact: true }).click();
    await expect(page.getByText(`Deploying ${site}`)).toBeVisible();
    scenario('v02-deploy.sh', 'wait', 'site.deploy', 'succeeded', 'manual');
    scenario('v02-deploy.sh', 'serves', 'cloud-1');
  });

  await test.step('a deploy that GitHub answers with 503 waits, and then goes live', async () => {
    scenario('v02-deploy.sh', 'commit', 'cloud-2');
    await openTab(page, url, 'Deployments');
    githost('fail-once');
    scenario('v02-deploy.sh', 'mark');
    await page.getByRole('button', { name: 'Deploy now', exact: true }).click();
    await expect(page.getByText('Waiting for GitHub.').first()).toBeVisible();
    scenario('v02-deploy.sh', 'wait', 'site.deploy', 'succeeded', 'manual');
    scenario('v02-deploy.sh', 'serves', 'cloud-2');
  });

  await test.step('a signed push deploys its commit once', async () => {
    await openTab(page, url, 'Deployments');
    const auto = page.getByRole('switch', { name: 'Auto-deploy', exact: true });
    await auto.click();
    await expect(auto).toHaveAttribute('aria-checked', 'true');
    await page.getByRole('button', { name: 'Save settings', exact: true }).click();
    await expect(page.getByText('Deploy settings saved')).toBeVisible();

    scenario('v02-deploy.sh', 'commit', 'cloud-3');
    const commit = readFileSync(`${work}/v02/commit-cloud-3`, 'utf8').trim();
    const delivery = JSON.parse(githost('push', commit)) as { url: string; headers: Record<string, string>; body: string };
    expect(delivery.url).toBe(`${panel}/hooks/github-app`);
    const send = (headers: Record<string, string> = {}) =>
      panelRequest(delivery.url, { method: 'POST', headers: { ...delivery.headers, ...headers }, body: delivery.body });

    const before = deployJobs();
    expect((await send({ 'X-Hub-Signature-256': `sha256=${'0'.repeat(64)}` })).status, 'a push with a wrong signature').toBe(404);
    expect(deployJobs(), 'deploys after the refused push').toBe(before);

    scenario('v02-deploy.sh', 'mark');
    expect((await send()).status, 'a signed push').toBe(202);
    scenario('v02-deploy.sh', 'wait', 'site.deploy', 'succeeded', 'webhook');
    scenario('v02-deploy.sh', 'serves', 'cloud-3');

    expect((await send()).status, 'the same delivery again').toBe(202);
    expect(deployJobs(), 'deploys after the same delivery came twice').toBe(before + 1);
  });

  await test.step('it moves to a deploy key, and back to GitHub', async () => {
    const deployKey = page.getByRole('heading', { name: 'Deploy key', exact: true });
    await openTab(page, url, 'Deployments');
    scenario('v02-deploy.sh', 'mark');
    await confirm(page, page.getByRole('button', { name: 'Go back to the deploy key', exact: true }), 'Go back to the deploy key?', 'Go back to the deploy key');
    scenario('v02-deploy.sh', 'wait', 'site.repo', 'succeeded');
    await openTab(page, url, 'Deployments');
    await expect(deployKey).toBeVisible();

    await page.getByRole('button', { name: 'Use the GitHub connection', exact: true }).click();
    await expect(page.getByRole('button', { name: /^Branch/ })).toHaveText('main');
    await screenshots(page, 'github-switch');
    scenario('v02-deploy.sh', 'mark');
    await confirm(
      page,
      page.getByRole('button', { name: 'Connect repository', exact: true }),
      `Use the GitHub connection for ${repository}, branch main?`,
      'Use the GitHub connection',
      '__dispatch',
    );
    scenario('v02-deploy.sh', 'wait', 'site.repo', 'succeeded');
    expect(keyFiles(site), 'files of the deploy key before a deploy').toBe(2);

    scenario('v02-deploy.sh', 'commit', 'cloud-4');
    await openTab(page, url, 'Deployments');
    await expect(deployKey).toHaveCount(0);
    scenario('v02-deploy.sh', 'mark');
    await page.getByRole('button', { name: 'Deploy now', exact: true }).click();
    scenario('v02-deploy.sh', 'wait', 'site.deploy', 'succeeded', 'manual');
    scenario('v02-deploy.sh', 'serves', 'cloud-4');
    expect(keyFiles(site), 'files of the deploy key after the deploy').toBe(0);
    await openTab(page, url, 'Deployments');
    await expect(page.getByText('old deploy key is gone from the server')).toBeVisible();
    await screenshots(page, 'github-switched');
  });

  await test.step('no token stayed anywhere', async () => noTokenStayed(site));

  await page.goto(url);
  scenario('v02-deploy.sh', 'mark');
  await confirm(page, page.getByRole('button', { name: 'Delete', exact: true }), `Delete ${site}`, 'Delete');
  scenario('v02-deploy.sh', 'wait', 'site.destroy', 'succeeded');
});

test('an AI tool connects the private repository to a new site, once the owner approves, and deploys it', async ({ page }) => {
  test.setTimeout(30 * minutes);
  const aiSite = 'cloudai';
  const ai = new AiTool('Zimam e2e GitHub app');
  await signInAsAdmin(page);
  await page.goto(`${panel}/admin/ai-access`);
  await confirm(page, page.getByRole('button', { name: 'Turn on AI access', exact: true }), 'Turn on AI access', 'Turn on AI access');

  const exchanged = await ai.connect(page, async (authorize) => {
    await page.goto(authorize);
    const box = (row: string, access: 'read' | 'write') => page.locator(`input[name="permissions[${row}][${access}]"]`);
    await box('github_repositories', 'read').check();
    // Jobs for get_job, and the site has to be made before it gets a repository.
    for (const row of ['sites', 'deploys', 'jobs']) {
      await box(row, 'write').check();
    }
    await page.getByLabel('Password').fill(loadAdmin().password);
    await settle(page);
    await page.getByRole('button', { name: 'Connect', exact: true }).click();
  });
  expect(exchanged.status).toBe(200);

  const { repositories } = await ai.tool<{ repositories: { name: string; private: boolean }[] }>('list_github_repositories');
  expect(repositories).toContainEqual(expect.objectContaining({ name: repository, private: true }));

  await ai.job((await ai.tool('create_site', { name: aiSite, domain: `${aiSite}.${domain}`, type: 'laravel', php_version: '8.4' })).job);
  const asked = await ai.tool('connect_repository', { site: aiSite, repository });
  expect(asked.status, 'a private repository asks, also while the site is being set up').toBe('waiting_for_approval');
  await page.goto(asked.url);
  await expect(page.getByText('This repository is private.', { exact: false })).toBeVisible();
  await approve(page);
  const approved = await ai.tool('get_request', { request: asked.request });
  expect(approved).toMatchObject({ status: 'approved', error: null });
  await ai.job(approved.job);
  expect(await ai.tool('get_repository', { site: aiSite })).toMatchObject({
    connected: true,
    source: 'github_app',
    github_account: organization,
    public_key: null,
  });
  expect(keyFiles(aiSite), 'files of a deploy key in the home of the site').toBe(0);

  process.env.V02_SITE = aiSite;
  try {
    scenario('v02-deploy.sh', 'commit', 'cloud-ai');
    await ai.job((await ai.tool('deploy', { site: aiSite })).job, 20 * minutes);
    scenario('v02-deploy.sh', 'serves', 'cloud-ai');
    // The tool's tokens are searched for whole, not by their start as GitHub's are: all of them start alike.
    noTokenStayed(aiSite, ai.issued);

    const removal = await ai.tool('delete_site', { site: aiSite });
    expect(removal.status).toBe('waiting_for_approval');
    await page.goto(removal.url);
    await approve(page);
    await ai.job((await ai.tool('get_request', { request: removal.request })).job);
  } finally {
    process.env.V02_SITE = site;
  }

  // The next project, AI access, starts from off, which also disconnects this tool.
  await page.goto(`${panel}/admin/ai-access`);
  await page.getByRole('button', { name: 'Turn off AI access', exact: true }).click();
  await page.getByRole('alertdialog').getByRole('button', { name: 'Turn off AI access', exact: true }).click();
  await expect(page.getByText('AI access is off. No AI tool can reach this server.')).toBeVisible();
});

test('the GitHub account is disconnected', async ({ page }) => {
  await signInAsAdmin(page);
  await page.goto(`${panel}/admin/github`);
  const account = accountRow(page);
  await confirm(page, account.getByRole('button', { name: `Disconnect ${organization}` }), `Disconnect ${organization}?`, 'Disconnect');
  await expect(page.getByText(`${organization} is disconnected`, { exact: true })).toBeVisible();
  await expect(account).toHaveCount(0);
});
