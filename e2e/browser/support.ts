// What the browser specs share: the run's work directory, the admin the
// setup spec creates, TOTP codes, and the panel's sign-in, sign-out and 2FA
// enrolment, the helpers for a Livewire round trip, a tab and a password
// dialog, and an AI app that connects over OAuth. The selectors are Filament's English strings and Zimam's own, from
// lang/en/zimam.php.
import { execFileSync } from 'node:child_process';
import { createHash, randomBytes } from 'node:crypto';
import { existsSync, readFileSync, writeFileSync } from 'node:fs';
import http from 'node:http';
import https from 'node:https';
import type { AddressInfo } from 'node:net';
import { fileURLToPath } from 'node:url';
import { test as base, expect, type Locator, type Page, type Response } from '@playwright/test';
import { generate } from 'otplib';

export const work = process.env.E2E_WORK ?? '/tmp/zimam-e2e';
// The domain the test names sit under, and where the panel runs: an LXD
// container, or a real server (E2E_TARGET=vps, e2e/scripts/common.sh).
export const domain = process.env.E2E_DOMAIN ?? 'zimam.test';
export const target = process.env.E2E_TARGET ?? 'lxd';
export const panel = `https://panel.${domain}`;

export function readState(): Record<string, string> {
  const text = readFileSync(`${work}/state.env`, 'utf8');
  return Object.fromEntries(text.trim().split('\n').map((line) => line.split('=', 2) as [string, string]));
}

export type PanelResponse = { status: number; headers: http.IncomingHttpHeaders; body: string };

// panelRequest sends one request to the server from this process, as an AI
// app would: to CIP, with the URL's host as the TLS server name and as Host,
// trusting the run's root (E2E_CA). Playwright's `request` can't: only the
// browser resolves the test names and trusts that root (setup.spec.ts). Not
// curl either, which would show a token in the process list. Its errors name
// the path, never the query, the headers or the body.
export function panelRequest(
  url: string,
  options: { method?: string; headers?: Record<string, string>; body?: string; timeout?: number } = {},
): Promise<PanelResponse> {
  const { protocol, hostname, pathname, search } = new URL(url);
  const secure = protocol === 'https:';
  const { CIP } = readState();
  const { method = 'GET', headers = {}, body, timeout = 60_000 } = options;
  return new Promise((resolve, reject) => {
    const fail = (why: string) => reject(new Error(`${method} ${pathname}: ${why}`));
    const request = (secure ? https : http).request(
      {
        host: CIP,
        port: secure ? 443 : 80,
        path: pathname + search,
        method,
        headers: { ...headers, host: hostname },
        ...(secure ? { servername: hostname, ca: readFileSync(process.env.E2E_CA ?? `${work}/pebble-root.pem`) } : {}),
        signal: AbortSignal.timeout(timeout),
      },
      (response) => {
        const parts: Buffer[] = [];
        response.on('data', (part: Buffer) => parts.push(part));
        response.on('error', () => fail('the answer broke off'));
        response.on('end', () =>
          resolve({ status: response.statusCode ?? 0, headers: response.headers, body: Buffer.concat(parts).toString('utf8') }),
        );
      },
    );
    request.on('error', (error: NodeJS.ErrnoException) => fail(error.code ?? 'no answer'));
    request.end(body);
  });
}

// settle waits until the page's Livewire components and its eagerly loaded
// Alpine components (Filament's x-load, such as the password field's
// reveal button) have started. Filament fetches those after the page's
// load event, and starting one resets its field: over a real server's
// latency (vps.yml), a field filled before then lost its value. It gives up
// after 15 s and lets the action run anyway.
export async function settle(page: Page): Promise<void> {
  await page
    .waitForFunction(
      () =>
        [...document.querySelectorAll('[wire\\:id]')].every((el) => '__livewire' in el) &&
        [...document.querySelectorAll('[x-load]')]
          .filter((el) => ['', 'eager'].includes(el.getAttribute('x-load') ?? ''))
          .every((el) => '_x_dataStack' in el),
      null,
      { timeout: 15_000 },
    )
    .catch(() => console.warn(`settle: the page at ${hideSetupLinks(page.url())} hadn't started within 15 s`));
}

// test is Playwright's, with every click, check, fill, selectOption and
// keyboard.type waiting for settle first. The specs import it from here.
let patched = false;
export const test = base.extend<{ settled: void }>({
  settled: [
    async ({ page }, use) => {
      if (!patched) {
        const proto = Object.getPrototypeOf(page.locator('body')) as Locator;
        for (const name of ['click', 'check', 'fill', 'selectOption', 'pressSequentially'] as const) {
          const original = proto[name] as (...args: unknown[]) => Promise<unknown>;
          Object.defineProperty(proto, name, {
            value: async function (this: Locator, ...args: unknown[]) {
              await settle(this.page());
              return original.apply(this, args);
            },
          });
        }
        patched = true;
      }
      const keyboard = page.keyboard;
      const type = keyboard.type.bind(keyboard);
      keyboard.type = async (text: string, options?: { delay?: number }) => {
        await settle(page);
        return type(text, options);
      };
      await use();
    },
    { auto: true },
  ],
});

export type Admin = { email: string; password: string; secret: string; recoveryCodes: string[] };

export function saveAdmin(admin: Admin): void {
  writeFileSync(`${work}/admin.json`, JSON.stringify(admin), { mode: 0o600 });
}

export function loadAdmin(): Admin {
  return JSON.parse(readFileSync(`${work}/admin.json`, 'utf8'));
}

// A setup link claims the panel until it is used, and a VPS run's job log
// is public (R08-D11). So nothing a spec prints holds one: text that may
// goes through hideSetupLinks, and an assertion on a link says only whether
// it held.
export function hideSetupLinks(text: string): string {
  return text.replace(/\/setup\/[A-Za-z0-9_-]+/g, '/setup/<token>');
}

// openSetupLink opens a setup link. A failed navigation's error names the
// URL ("navigating to ..."), so it is rethrown with the link hidden.
export async function openSetupLink(page: Page, link: string): Promise<Response | null> {
  try {
    return await page.goto(link);
  } catch (error) {
    if (error instanceof Error) {
      error.message = hideSetupLinks(error.message);
      error.stack = error.stack && hideSetupLinks(error.stack);
    }
    throw error;
  }
}

// newSetupLink runs `zimam-agent panel setup-link` in the container, as root
// over SSH would, and returns the link: its first line.
export function newSetupLink(): string {
  const asSh = fileURLToPath(new URL('../scripts/as.sh', import.meta.url));
  const out = execFileSync('bash', [asSh, 'root', 'zimam-agent', 'panel', 'setup-link'], { encoding: 'utf8' });
  const link = out.split('\n')[0];
  const pattern = new RegExp(`^${panel.replace(/[.]/g, '\\.')}/setup/[A-Za-z0-9_-]{43}$`);
  expect(pattern.test(link), 'the first line is a setup link to the panel').toBe(true);
  expect(out.includes('Panel IP allowlist: '), 'an allowlist line follows the link').toBe(true);
  return link;
}

// code waits for a 30-second period no earlier code came from, so the panel
// never sees one code twice, then returns that period's code. The last
// period is kept in the work directory, since each browser.sh run is a new
// process and the specs sign in again.
const periodFile = `${work}/totp-period`;
export async function code(secret: string): Promise<string> {
  const lastPeriod = existsSync(periodFile) ? Number(readFileSync(periodFile, 'utf8')) : 0;
  let period = Math.floor(Date.now() / 30_000);
  if (period <= lastPeriod) {
    await new Promise((resolve) => setTimeout(resolve, (lastPeriod + 1) * 30_000 - Date.now() + 1_000));
    period = Math.floor(Date.now() / 30_000);
  }
  writeFileSync(periodFile, String(period));
  return generate({ secret, epoch: period * 30 });
}

// enrol sets up the authenticator app on the page Filament forces after
// sign-in, and keeps the secret and the recovery codes.
export async function enrol(page: Page, password: string): Promise<{ secret: string; recoveryCodes: string[] }> {
  await page.getByRole('button', { name: 'Set up', exact: true }).click();
  // Filament's dialog element draws no box itself, so wait for its content.
  const dialog = page.getByRole('dialog', { name: 'Set up authenticator app' });
  await expect(dialog.getByText('Or enter this code manually:')).toBeVisible();
  const secret = (await dialog.innerText()).match(/Or enter this code manually:\s*([A-Z2-7]{16,})/)?.[1] ?? '';
  expect(secret).not.toBe('');
  await dialog.locator('input[autocomplete="one-time-code"]').first().click();
  await page.keyboard.type(await code(secret));
  await dialog.getByLabel('Current password').fill(password);
  await dialog.getByRole('button', { name: 'Next' }).click();
  const enable = dialog.getByRole('button', { name: 'Enable authenticator app' });
  await expect(enable).toBeVisible();
  const recoveryCodes = (await dialog.innerText()).match(/\b[A-Za-z0-9]{10}-[A-Za-z0-9]{10}\b/g) ?? [];
  expect(recoveryCodes).toHaveLength(8);
  await enable.click();
  await expect(page.getByText('Authenticator app has been enabled')).toBeVisible();
  await page.getByRole('button', { name: 'Continue' }).click();
  return { secret, recoveryCodes };
}

export async function signIn(page: Page, email: string, password: string): Promise<void> {
  await page.goto(`${panel}/admin/login`);
  await page.getByLabel('Email address').fill(email);
  await page.getByRole('textbox', { name: /^Password/ }).fill(password);
  await page.getByRole('button', { name: 'Sign in' }).click();
}

// signOut opens the user menu until it shows Sign out: over a real server's
// latency, a click that lands while the dashboard is still arriving leaves
// the menu shut.
export async function signOut(page: Page): Promise<void> {
  const signOutItem = page.getByRole('menuitem', { name: 'Sign out' });
  await expect(async () => {
    if (!(await signOutItem.isVisible())) {
      await page.getByRole('button', { name: 'User menu' }).click();
    }
    await expect(signOutItem).toBeVisible({ timeout: 3_000 });
  }).toPass({ timeout: 30_000 });
  await signOutItem.click();
  await expect(page.getByRole('button', { name: 'Sign in' })).toBeVisible();
}

// expectDashboard checks the panel's dashboard is showing: its URL, and the
// bulletin's headline, the page's one <h1>.
export async function expectDashboard(page: Page): Promise<void> {
  await expect(page).toHaveURL(`${panel}/admin`);
  await expect(page.getByRole('heading', { level: 1 })).toBeVisible();
}

// signInAsAdmin signs in as the admin the setup and recovery specs left,
// with a TOTP code, and lands on the dashboard. Filament allows 5 sign-in
// steps a minute, and the password and the code are one each, so specs
// that sign in one after another can meet "Too many login attempts": then
// it waits out the minute and starts again, once.
export async function signInAsAdmin(page: Page): Promise<void> {
  const admin = loadAdmin();
  const throttled = page.getByText('Too many login attempts');
  for (let attempt = 1; ; attempt++) {
    await signIn(page, admin.email, admin.password);
    const verify = page.getByRole('heading', { name: 'Verify your identity' });
    await expect(verify.or(throttled).first()).toBeVisible();
    if (!(await throttled.isVisible())) {
      await page.locator('input[autocomplete="one-time-code"]').first().click();
      await page.keyboard.type(await code(admin.secret));
      const outcome = await Promise.race([
        page.waitForURL(`${panel}/admin`, { timeout: 15_000 }).then(() => 'in', () => 'unknown'),
        throttled.waitFor({ timeout: 15_000 }).then(() => 'throttled', () => 'unknown'),
      ]);
      if (outcome !== 'throttled') {
        await expectDashboard(page);
        return;
      }
    }
    if (attempt === 2) {
      throw new Error('signing in was throttled twice');
    }
    await page.waitForTimeout(65_000);
  }
}

// scenario runs one of e2e/scenarios/*.sh on this host, its output shown
// with the test's. A non-zero exit fails the test.
export function scenario(name: string, ...args: string[]): void {
  const path = fileURLToPath(new URL(`../scenarios/${name}`, import.meta.url));
  execFileSync('bash', [path, ...args], { stdio: 'inherit' });
}

// untilText reloads the page until its main content matches want, and
// fails at once if it matches failed, with that content.
export async function untilText(page: Page, want: RegExp, failed: RegExp | null, timeout: number): Promise<void> {
  const end = Date.now() + timeout;
  for (;;) {
    const text = await page.locator('main').innerText();
    if (want.test(text)) {
      return;
    }
    if (failed?.test(text)) {
      throw new Error(`the page shows ${failed}:\n${text}`);
    }
    if (Date.now() > end) {
      throw new Error(`no ${want} within ${timeout / 1000} s:\n${text}`);
    }
    await page.waitForTimeout(3_000);
    await page.reload();
  }
}

export function password(): string {
  return `e2e-${Math.random().toString(36).slice(2)}-${Date.now()}`;
}

// livewireUpdate waits for the page's next Livewire round trip, such as the
// tab's 5-second poll.
export function livewireUpdate(page: Page, timeout = 20_000): Promise<Response> {
  return page.waitForResponse((r) => r.request().method() === 'POST' && /\/livewire[^/]*\/update/.test(r.url()), { timeout });
}

export async function openTab(page: Page, url: string, tab: string): Promise<void> {
  await page.goto(url);
  await page.getByRole('tab', { name: tab, exact: true }).click();
}

// livewireCall waits for the Livewire round trip that carries a call to
// method, such as Filament's mountAction.
export function livewireCall(page: Page, method: string, timeout = 30_000): Promise<Response> {
  return page.waitForResponse(
    (r) =>
      r.request().method() === 'POST' &&
      /\/livewire[^/]*\/update/.test(r.url()) &&
      (r.request().postData() ?? '').includes(`"method":"${method}"`),
    { timeout },
  );
}

// confirm clicks an action's trigger, fills the password dialog it opens and
// submits it. Filament shows the dialog at once and renders its form from
// the mountAction answer; Livewire morphs that answer in a moment after the
// response arrives, and the morph resets the field. Over a real server's
// latency (vps.yml) a password typed before the morph was wiped, even after
// waiting for the response, and the browser's required check then stopped
// the submit without a request. There is no event for "morphed", so the
// submit itself is the proof: it must send callMountedAction. When it
// doesn't, nothing reached the server, so the field is filled again and the
// submit retried; the dialog must then close, which a wrong password would
// prevent. method is the Livewire call the trigger sends: mountAction for an
// action's own button, or the component method that mounts the action
// itself, as Save settings does for a changed deploy script. fill, when
// given, sets the dialog's other fields; it runs before every submit, for
// the same reason as the password.
export async function confirm(
  page: Page,
  trigger: Locator,
  heading: string | RegExp,
  submit: string,
  method = 'mountAction',
  fill?: (dialog: Locator) => Promise<void>,
): Promise<void> {
  const password = loadAdmin().password;
  const mounted = livewireCall(page, method);
  await trigger.click();
  await mounted;
  const dialog = page.getByRole('dialog', { name: heading });
  const field = dialog.getByLabel('Current password');
  for (let attempt = 1; ; attempt++) {
    await fill?.(dialog);
    if ((await field.inputValue()) !== password) {
      await field.fill(password);
    }
    const called = livewireCall(page, 'callMountedAction', 10_000);
    await dialog.getByRole('button', { name: submit, exact: true }).click();
    try {
      await called;
      break;
    } catch (e) {
      if (attempt === 3) {
        throw new Error(`the ${submit} dialog sent nothing after 3 submits; its password field holds ${(await field.inputValue()).length} characters`, { cause: e });
      }
      console.warn(`confirm: the ${submit} submit sent no request (attempt ${attempt}); filling again`);
    }
  }
  await expect(dialog).toBeHidden();
}

// AiTool is an AI app made of this process: it registers, the owner connects it
// in the browser, and it calls the panel's tools through panelRequest(). Its
// tokens are never printed. `issued` holds every one it was given, for the
// search of the logs.
export class AiTool {
  clientId = '';
  token = '';
  refreshToken = '';
  readonly issued: string[] = [];
  private calls = 0;

  constructor(readonly name: string) {}

  mcp = (method: string, params: object, bearer = this.token) =>
    panelRequest(`${panel}/mcp`, {
      method: 'POST',
      headers: {
        accept: 'application/json, text/event-stream',
        'content-type': 'application/json',
        ...(bearer === '' ? {} : { authorization: `Bearer ${bearer}` }),
      },
      body: JSON.stringify({ jsonrpc: '2.0', id: ++this.calls, method, params }),
    });

  // offered is the names of the tools the app sees.
  offered = async (): Promise<string[]> => JSON.parse((await this.mcp('tools/list', {})).body).result.tools.map((t: { name: string }) => t.name);

  // tool calls one tool and returns its answer; a refusal fails the test with
  // the tool's own words.
  tool = async <T = Record<string, any>>(name: string, args: object = {}): Promise<T> => {
    const answer = await this.mcp('tools/call', { name, arguments: args });
    expect(answer.status, `${name}: ${answer.body}`).toBe(200);
    const { result, error } = JSON.parse(answer.body);
    if (error || result.isError) {
      throw new Error(`${name}: ${error?.message ?? result.content[0].text}`);
    }
    return result.structuredContent as T;
  };

  // job follows a job with get_job until it has ended, a call every 5 s, well
  // within the 60 a minute of a connection (D9).
  job = async (id: number, timeout = 600_000): Promise<void> => {
    const end = Date.now() + timeout;
    for (;;) {
      const state = await this.tool('get_job', { job: id });
      if (state.finished_at !== null) {
        expect(state.status, `job ${id} (${state.title}): ${state.error}\n${state.log.lines.join('\n')}`).toBe('succeeded');
        return;
      }
      expect(Date.now(), `job ${id} (${state.title}) is still ${state.status}`).toBeLessThan(end);
      await new Promise((resolve) => setTimeout(resolve, 5_000));
    }
  };

  // exchange asks the token address, as the app does for its code and for a new
  // pair. From a 200 the calls use the new tokens.
  exchange = async (form: Record<string, string>): Promise<{ status: number; error?: string; expiresIn?: number }> => {
    const answer = await panelRequest(`${panel}/oauth/token`, {
      method: 'POST',
      headers: { accept: 'application/json', 'content-type': 'application/x-www-form-urlencoded' },
      body: new URLSearchParams({ client_id: this.clientId, ...form }).toString(),
    });
    const body = JSON.parse(answer.body);
    if (answer.status === 200) {
      this.token = body.access_token ?? '';
      this.refreshToken = body.refresh_token ?? '';
      expect(this.token !== '' && this.refreshToken !== '', 'the answer holds both tokens').toBe(true);
      this.issued.push(this.token, this.refreshToken);
    }
    return { status: answer.status, error: body.error, expiresIn: body.expires_in };
  };

  // connect registers the app with a return address on this computer and
  // exchanges the code that comes back. consent opens the authorize link in
  // the owner's browser and presses Connect.
  connect = async (page: Page, consent: (authorize: string) => Promise<void>): Promise<{ status: number; expiresIn?: number }> => {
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
        body: JSON.stringify({ client_name: this.name, redirect_uris: [redirect] }),
      });
      expect(registered.status, registered.body).toBe(201);
      this.clientId = JSON.parse(registered.body).client_id;

      const verifier = randomBytes(48).toString('base64url');
      const state = randomBytes(16).toString('base64url');
      await consent(
        `${panel}/oauth/authorize?${new URLSearchParams({
          response_type: 'code',
          client_id: this.clientId,
          redirect_uri: redirect,
          scope: 'mcp:use',
          state,
          code_challenge: createHash('sha256').update(verifier).digest('base64url'),
          code_challenge_method: 'S256',
          resource: `${panel}/mcp`,
        })}`,
      );
      await page.waitForURL((url) => url.hostname === '127.0.0.1');

      // Not the addresses themselves: a failure would print the code.
      expect(returned.length).toBe(1);
      expect(returned[0].searchParams.get('state') === state, 'the state comes back').toBe(true);
      const grant = returned[0].searchParams.get('code') ?? '';
      expect(grant !== '', 'the return address got a code').toBe(true);

      return await this.exchange({ grant_type: 'authorization_code', redirect_uri: redirect, code: grant, code_verifier: verifier });
    } finally {
      listener.closeAllConnections();
      listener.close();
    }
  };
}

// approve answers the AI tool's request that the page shows, with the
// password. Approve is pressed twice: it must act once, which a caller checks
// by counting the calls.
export async function approve(page: Page): Promise<void> {
  await page.getByLabel('Password').fill(loadAdmin().password);
  await settle(page);
  const button = page.getByRole('button', { name: 'Approve', exact: true });
  await button.dblclick();
  await expect(button).toHaveCount(0);
}
