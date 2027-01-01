// v1.1.0's AI access, end to end (--project v11-ai): an AI app registers,
// signs in over OAuth with PKCE, sets up and deploys the Laravel site
// "aiblog" from the run's Git host, asks before it changes or deletes what is
// live, and is disconnected. The app is this process: its calls go through
// panelRequest(), and its return address is a small server it opens on
// 127.0.0.1. The owner is Chromium. It needs what v02-deploy and
// v03-databases leave (PHP 8.4, the Git host, MySQL) and leaves AI access
// off, no "aiblog", no database of it and no key on the Git host.
//
// No token, code verifier or code is printed, put in a command line or written
// to a file: an assertion about one says only whether it held. A failed run's
// trace holds the pages, and they never show a token. It can hold the return
// address with its code, exchanged or not: without the verifier, which stays
// in this process, the code is worth nothing.
//
// It takes screenshots of the connect and the approval page at 400 and 1280 px
// into $E2E_WORK/screens, which aren't checked.
import { execFileSync } from 'node:child_process';
import { createHash, randomBytes } from 'node:crypto';
import { mkdirSync } from 'node:fs';
import http from 'node:http';
import type { AddressInfo } from 'node:net';
import { fileURLToPath } from 'node:url';
import { expect, type BrowserContext, type Page, type Request } from '@playwright/test';
import {
  code,
  confirm,
  domain,
  livewireCall,
  loadAdmin,
  panel,
  panelRequest,
  readState,
  scenario,
  settle,
  signInAsAdmin,
  test,
  work,
} from './support.ts';

const minutes = 60_000;
const site = 'aiblog';
const host = `${site}.${domain}`;
const database = `s_${site}_app`;
const app = 'Zimam e2e app';
const screens = `${work}/screens`;

test.describe.configure({ mode: 'serial' });

// The owner's browser, one for the whole file, so it stays signed in.
let owner: BrowserContext;
let page: Page;
// What the AI app holds.
let clientId = '';
let token = '';
let refreshToken = '';
// Every token the app was given, which no log may hold.
const issued: string[] = [];
let calls = 0;

test.beforeAll(async ({ browser }) => {
  owner = await browser.newContext();
  page = await owner.newPage();
});

test.afterAll(async () => {
  await owner.close();
});

const asSh = fileURLToPath(new URL('../scripts/as.sh', import.meta.url));

// asRoot runs a command in the container, its input on stdin.
function asRoot(args: string[], input = ''): string {
  return execFileSync('bash', [asSh, 'root', ...args], { encoding: 'utf8', input });
}

// names points the site's name at the server, in the server's /etc/hosts and
// in challtestsrv's DNS, which Pebble asks, or takes it away again.
async function names(add: boolean): Promise<void> {
  const { CIP } = readState();
  asRoot(['sed', '-i', '/# zimam-e2e-v11$/d', '/etc/hosts']);
  if (add) {
    asRoot(['bash', '-c', 'echo "$1 $2 # zimam-e2e-v11" >>/etc/hosts', 'hosts', CIP, host]);
  }
  const answer = await fetch(`http://localhost:${process.env.E2E_CHALL_PORT ?? '8055'}/${add ? 'add-a' : 'clear-a'}`, {
    method: 'POST',
    body: JSON.stringify({ host: `${host}.`, addresses: [CIP] }),
  });
  expect(answer.status).toBe(200);
}

function mcp(method: string, params: object, bearer = token) {
  return panelRequest(`${panel}/mcp`, {
    method: 'POST',
    headers: {
      accept: 'application/json, text/event-stream',
      'content-type': 'application/json',
      ...(bearer === '' ? {} : { authorization: `Bearer ${bearer}` }),
    },
    body: JSON.stringify({ jsonrpc: '2.0', id: ++calls, method, params }),
  });
}

// offered is the names of the tools the app sees.
async function offered(): Promise<string[]> {
  return JSON.parse((await mcp('tools/list', {})).body).result.tools.map((t: { name: string }) => t.name);
}

// tool calls one tool and returns its answer; a refusal fails the test with
// the tool's own words.
async function tool<T = Record<string, any>>(name: string, args: object = {}): Promise<T> {
  const answer = await mcp('tools/call', { name, arguments: args });
  expect(answer.status, `${name}: ${answer.body}`).toBe(200);
  const { result, error } = JSON.parse(answer.body);
  if (error || result.isError) {
    throw new Error(`${name}: ${error?.message ?? result.content[0].text}`);
  }
  return result.structuredContent as T;
}

// job follows a job with get_job until it has ended, a call every 5 s, well
// within the 60 a minute of a connection (D9).
async function job(id: number, timeout = 10 * minutes): Promise<void> {
  const end = Date.now() + timeout;
  for (;;) {
    const state = await tool('get_job', { job: id });
    if (state.finished_at !== null) {
      expect(state.status, `job ${id} (${state.title}): ${state.error}\n${state.log.lines.join('\n')}`).toBe('succeeded');
      return;
    }
    expect(Date.now(), `job ${id} (${state.title}) is still ${state.status}`).toBeLessThan(end);
    await new Promise((resolve) => setTimeout(resolve, 5_000));
  }
}

// exchange asks the token address, as the app does for its code and for a new
// pair. From a 200 the calls use the new tokens.
async function exchange(form: Record<string, string>): Promise<{ status: number; error?: string; expiresIn?: number }> {
  const answer = await panelRequest(`${panel}/oauth/token`, {
    method: 'POST',
    headers: { accept: 'application/json', 'content-type': 'application/x-www-form-urlencoded' },
    body: new URLSearchParams({ client_id: clientId, ...form }).toString(),
  });
  const body = JSON.parse(answer.body);
  if (answer.status === 200) {
    token = body.access_token ?? '';
    refreshToken = body.refresh_token ?? '';
    expect(token !== '' && refreshToken !== '', 'the answer holds both tokens').toBe(true);
    issued.push(token, refreshToken);
  }
  return { status: answer.status, error: body.error, expiresIn: body.expires_in };
}

const listed = async () => (await tool<{ sites: any[] }>('list_sites')).sites.find((s) => s.name === site);

// served asks the site itself, over HTTP or HTTPS.
const served = (scheme: 'http' | 'https') => panelRequest(`${scheme}://${host}/`, { timeout: 15_000 });

async function shoot(name: string): Promise<void> {
  mkdirSync(screens, { recursive: true });
  for (const width of [400, 1280]) {
    await page.setViewportSize({ width, height: 900 });
    await page.waitForTimeout(1_000);
    await page.screenshot({ path: `${screens}/${name}-${width}.png`, fullPage: true });
  }
  await page.setViewportSize({ width: 1280, height: 720 });
}

test('AI access is turned on, and /mcp without a token says where to sign in', async () => {
  const addresses: [string, string][] = [
    ['POST', '/mcp'],
    ['GET', '/.well-known/oauth-protected-resource'],
    ['GET', '/.well-known/oauth-protected-resource/mcp'],
    ['GET', '/.well-known/oauth-authorization-server'],
    ['POST', '/oauth/register'],
    ['POST', '/oauth/token'],
    ['GET', '/oauth/authorize'],
  ];
  for (const [method, path] of addresses) {
    expect((await panelRequest(`${panel}${path}`, { method })).status, `${method} ${path} while AI access is off`).toBe(404);
  }

  await signInAsAdmin(page);
  await page.goto(`${panel}/admin/ai-access`);
  await confirm(page, page.getByRole('button', { name: 'Turn on AI access', exact: true }), 'Turn on AI access', 'Turn on AI access');
  await expect(page.getByText('AI access is on.')).toBeVisible();

  const refused = await mcp('tools/list', {});
  expect(refused.status).toBe(401);
  const metadata = String(refused.headers['www-authenticate']).match(/resource_metadata="([^"]+)"/)?.[1] ?? '';
  expect(metadata).toBe(`${panel}/.well-known/oauth-protected-resource/mcp`);
  const resource = JSON.parse((await panelRequest(metadata)).body);
  expect(resource.resource).toBe(`${panel}/mcp`);
  const server = JSON.parse((await panelRequest(`${resource.authorization_servers[0]}/.well-known/oauth-authorization-server`)).body);
  expect(server.registration_endpoint).toBe(`${panel}/oauth/register`);
  expect(server.code_challenge_methods_supported).toEqual(['S256']);
});

test('an AI app registers, the owner signs in with 2FA and connects it, and the app exchanges the code', async () => {
  // The app's return address, on this computer.
  const returned: URL[] = [];
  const listener = http.createServer((request, response) => {
    const url = new URL(request.url ?? '/', 'http://127.0.0.1');
    if (url.pathname === '/callback') {
      returned.push(url);
    }
    response.end('Connected. You can close this page.');
  });
  await new Promise<void>((resolve) => listener.listen(0, '127.0.0.1', resolve));
  try {
    const redirect = `http://127.0.0.1:${(listener.address() as AddressInfo).port}/callback`;
    const registered = await panelRequest(`${panel}/oauth/register`, {
      method: 'POST',
      headers: { 'content-type': 'application/json' },
      body: JSON.stringify({ client_name: app, redirect_uris: [redirect] }),
    });
    expect(registered.status, registered.body).toBe(201);
    clientId = JSON.parse(registered.body).client_id;

    const verifier = randomBytes(48).toString('base64url');
    const state = randomBytes(16).toString('base64url');
    const authorize = `${panel}/oauth/authorize?${new URLSearchParams({
      response_type: 'code',
      client_id: clientId,
      redirect_uri: redirect,
      scope: 'mcp:use',
      state,
      code_challenge: createHash('sha256').update(verifier).digest('base64url'),
      code_challenge_method: 'S256',
      resource: `${panel}/mcp`,
    })}`;

    // Signed out, the link leads to the sign-in page and, after 2FA, back.
    await page.context().clearCookies();
    await page.goto(authorize);
    await expect(page).toHaveURL(`${panel}/admin/login`);
    const admin = loadAdmin();
    await page.getByLabel('Email address').fill(admin.email);
    await page.getByRole('textbox', { name: /^Password/ }).fill(admin.password);
    await page.getByRole('button', { name: 'Sign in' }).click();
    await expect(page.getByRole('heading', { name: 'Verify your identity' })).toBeVisible();
    await page.locator('input[autocomplete="one-time-code"]').first().click();
    await settle(page);
    await page.keyboard.type(await code(admin.secret));
    await expect(page.getByRole('heading', { name: `${app} wants to connect to panel.${domain}` })).toBeVisible();
    await expect(page.locator('[data-ai-host]')).toHaveText('127.0.0.1');

    const box = (row: string, access: 'read' | 'write') => page.locator(`input[name="permissions[${row}][${access}]"]`);
    const button = (name: string) => page.getByRole('button', { name, exact: true });

    await button('Full access').click();
    await expect(box('server_security', 'write')).toBeChecked();
    await button('Read only').click();
    await expect(box('sites', 'read')).toBeChecked();
    await expect(page.locator('input[data-access="write"]:checked')).toHaveCount(0);
    await button('Clear').click();
    await expect(page.locator('input[data-access]:checked')).toHaveCount(0);

    await box('sites', 'write').check();
    await expect(box('sites', 'read'), 'ticking Write ticks Read').toBeChecked();
    await box('sites', 'read').uncheck();
    await expect(box('sites', 'write'), 'unticking Read unticks Write').not.toBeChecked();
    const rows = ['sites', 'domains', 'deploys', 'databases', 'jobs'];
    for (const row of rows) {
      await box(row, 'write').check();
      await expect(box(row, 'read')).toBeChecked();
    }
    await shoot('ai-connect');

    await page.getByLabel('Password').fill(admin.password);
    let posts = 0;
    const count = (request: { method(): string; url(): string }) => {
      posts += request.method() === 'POST' && request.url() === `${panel}/oauth/authorize` ? 1 : 0;
    };
    page.on('request', count);
    await settle(page);
    await button('Connect').dblclick();
    await page.waitForURL((url) => url.hostname === '127.0.0.1');
    page.off('request', count);
    expect(posts, 'Connect pressed twice sends one form').toBe(1);

    // Not the addresses themselves: a failure would print the code.
    expect(returned.length).toBe(1);
    expect(returned[0].searchParams.get('state') === state, 'the state comes back').toBe(true);
    const grant = returned[0].searchParams.get('code') ?? '';
    expect(grant !== '', 'the return address got a code').toBe(true);

    const exchanged = await exchange({
      grant_type: 'authorization_code',
      redirect_uri: redirect,
      code: grant,
      code_verifier: verifier,
    });
    expect(exchanged.status).toBe(200);
    expect(exchanged.expiresIn).toBeLessThanOrEqual(3600);
  } finally {
    listener.closeAllConnections();
    listener.close();
  }

  const tools = await offered();
  expect(tools).toContain('create_site');
  expect(tools).not.toContain('set_firewall_rules');
});

test('the app sets up a new site, with a database and a certificate, and deploys it without asking', async () => {
  test.setTimeout(45 * minutes);
  await names(true);

  await job((await tool('create_site', { name: site, domain: host, type: 'laravel', php_version: '8.4' })).job);
  expect((await listed()).setup).toBe(true);
  await job((await tool('create_database', { site, suffix: 'app' })).job);
  const connected = await tool('connect_database', { site, database });
  expect(connected.status, 'a new site is connected without asking').not.toBe('waiting_for_approval');
  await job(connected.job);
  const repository = await tool('connect_repository', { site, repository: 'zimam-e2e/laravel-app' });
  expect(repository.status, 'a new site gets its repository without asking').not.toBe('waiting_for_approval');
  await job(repository.job);

  process.env.V02_SITE = site;
  try {
    scenario('v02-deploy.sh', 'authorize');
    await job((await tool('deploy', { site })).job, 20 * minutes);
    // The Git host forgets the key: nothing fetches with it again.
    scenario('v02-deploy.sh', 'revoke');
  } finally {
    delete process.env.V02_SITE;
  }

  const plain = await served('http');
  expect(plain.status).toBe(200);
  expect(plain.body).toContain(`${app} release=`);
  // The connection connect_database wrote works: the app keeps a row with it.
  const word = `ai-${Date.now()}`;
  const row = await panelRequest(`http://${host}/?db=${word}`, { timeout: 15_000 });
  expect(row.status, row.body).toBe(200);
  expect(row.body).toBe(`database=${database} user=s_${site} row=${word}\n`);

  await job((await tool('issue_certificate', { site })).job);
  const secure = await served('https');
  expect(secure.status).toBe(200);
  expect(secure.body).toContain(`${app} release=`);
  expect(await listed()).toMatchObject({ https: true, setup: false });
});

test('once a release is live, changing the repository asks the owner', async () => {
  const asked = await tool('connect_repository', { site, repository: 'zimam-e2e/laravel-app' });
  expect(asked.status).toBe('waiting_for_approval');
  expect(asked.url.startsWith(`${panel}/admin/ai-requests/`), asked.url).toBe(true);
  expect((await tool('get_request', { request: asked.request })).status).toBe('open');
});

test('deleting the site asks, and happens when the owner approves in the browser', async () => {
  test.setTimeout(15 * minutes);
  const asked = await tool('delete_site', { site, drop_databases: true });
  expect(asked.status).toBe('waiting_for_approval');
  expect((await served('https')).status, 'the site still answers').toBe(200);

  await page.goto(asked.url);
  await expect(page.getByText(database, { exact: true }).first()).toBeVisible();
  await shoot('ai-request');

  await page.getByLabel('Password').fill(loadAdmin().password);
  let approvals = 0;
  // The calls themselves: one request can carry two.
  const count = (request: Request) => {
    if (request.method() === 'POST' && /\/livewire[^/]*\/update/.test(request.url())) {
      const { components } = request.postDataJSON() as { components: { calls: { method: string }[] }[] };
      approvals += components.flatMap((c) => c.calls).filter((c) => c.method === 'approve').length;
    }
  };
  page.on('request', count);
  await settle(page);
  await page.getByRole('button', { name: 'Approve', exact: true }).dblclick();
  await expect(page.getByRole('button', { name: 'Approve', exact: true })).toHaveCount(0);
  page.off('request', count);
  expect(approvals, 'Approve pressed twice acts once').toBe(1);

  const approved = await tool('get_request', { request: asked.request });
  expect(approved).toMatchObject({ status: 'approved', error: null });
  await job(approved.job);
  expect(await listed()).toBeUndefined();
  expect((await tool<{ databases: { name: string }[] }>('list_databases')).databases.map((d) => d.name)).not.toContain(database);
  // Over HTTPS: port 80 only redirects, so its answer never held the app.
  const gone = await served('https').then((answer) => answer.body, () => '');
  expect(gone).not.toContain(app);
  scenario('v03-databases.sh', 'gone', site);
  await names(false);
});

test('the owner gives the connected tool full access, with the password, and takes it back', async () => {
  await page.goto(`${panel}/admin/ai-access`);
  const entry = page.locator('.zimam-entries > li').filter({ hasText: app });
  // Each button's name ends with the tool's.
  const button = (name: string) => entry.getByRole('button', { name: `${name} for ${app}`, exact: true });
  const save = button('Save access');
  const ticked = entry.locator('input[data-access]:checked');
  await entry.locator('summary').click();
  // The five rows ticked when it connected, Read and Write each.
  await expect(ticked).toHaveCount(10);

  await button('Full access').click();
  await expect(entry.locator('input[data-access]:not(:checked)')).toHaveCount(0);
  await confirm(page, save, `Add access for ${app}`, 'Add access', 'save');
  await expect(page.getByText('Access saved')).toBeVisible();
  expect(await offered()).toContain('set_firewall_rules');

  // Back to what it had, at once: taking access away asks for no password.
  await button('Clear').click();
  await expect(ticked).toHaveCount(0);
  for (const row of ['Sites and PHP version', 'Domains and HTTPS', 'Repository and deploys', 'Databases and cache', 'Jobs']) {
    await entry.getByRole('checkbox', { name: `Write: ${row}`, exact: true }).check();
  }
  await expect(ticked).toHaveCount(10);
  // The first notice may still be up, so it is the call that is waited for.
  const saved = livewireCall(page, 'save');
  await save.click();
  await saved;
  expect(await offered()).not.toContain('set_firewall_rules');
});

test('Disconnect ends the tokens at once, and no log holds one', async () => {
  // A new pair for the refresh token, as after an hour.
  const first = refreshToken;
  expect((await exchange({ grant_type: 'refresh_token', refresh_token: first })).status).toBe(200);
  expect(refreshToken !== first, 'the refresh token is new').toBe(true);

  await page.goto(`${panel}/admin/ai-access`);
  expect((await mcp('tools/list', {})).status).toBe(200);
  await page.getByRole('button', { name: `Disconnect ${app}`, exact: true }).click();
  await expect(page.getByText('Tool disconnected')).toBeVisible();
  expect((await mcp('tools/list', {})).status).toBe(401);
  // The app itself is refused now, before its newest refresh token is read.
  expect(await exchange({ grant_type: 'refresh_token', refresh_token: refreshToken })).toMatchObject({
    status: 401,
    error: 'invalid_client',
  });

  // The panel's log, Nginx's logs and the journal. The tokens go in on stdin,
  // to a shell builtin, so they are in no command line. The panel may have
  // logged nothing, but its log folder is there and the journal has lines.
  expect(issued.length === 4 && issued.every((t) => t !== ''), 'both pairs are searched for').toBe(true);
  const found = asRoot(
    [
      'bash',
      '-c',
      `patterns=$(cat)
      folder=/home/zimam/panel/shared/storage/logs
      journal() { journalctl -a --no-pager; }
      logs() { zcat -f /var/log/nginx/*log* "$folder"/* 2>/dev/null; journal; }
      there=0; [[ -d $folder ]] && there=1
      echo "$(logs | grep -c -F -f <(printf '%s\\n' "$patterns")) $(logs | grep -c -F /oauth/token) $there $(journal | wc -l)"`,
    ],
    `${issued.join('\n')}\n`,
  );
  const [leaked, seen, folder, journal] = found.trim().split(' ').map(Number);
  expect(folder, "the panel's log folder is there").toBe(1);
  expect(journal, 'the journal gave lines').toBeGreaterThan(1);
  expect(seen, 'the search reads the logs of these calls').toBeGreaterThan(0);
  expect(leaked, 'lines with a token in the logs').toBe(0);

  await page.getByRole('button', { name: 'Turn off AI access', exact: true }).click();
  await page.getByRole('alertdialog').getByRole('button', { name: 'Turn off AI access', exact: true }).click();
  await expect(page.getByText('AI access is off. No AI tool can reach this server.')).toBeVisible();
  expect((await mcp('tools/list', {})).status).toBe(404);
});
