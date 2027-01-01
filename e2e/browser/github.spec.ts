// v1.2.0's GitHub page, end to end (--project v12-github): the owner connects
// an organization's account, installs the app, and disconnects it.
// e2e/scenarios/v12-github-page.sh runs it: there the Git host plays
// github.com for this browser and api.github.com for the panel, and the
// page's switch is on. It leaves no connection.
//
// The code that GitHub sends back stands for the app's private key. It and the
// state are looked for in the logs and the panel's database, on stdin, and an
// assertion about them says only whether it held.
//
// It takes screenshots at 400 and 1280 px into $E2E_WORK/screens, which
// aren't checked.
import { execFileSync } from 'node:child_process';
import { mkdirSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { expect, type Page } from '@playwright/test';
import { confirm, panel, panelRequest, signInAsAdmin, test, work } from './support.ts';

const organization = 'zimam-e2e';
const screens = `${work}/screens`;
const asSh = fileURLToPath(new URL('../scripts/as.sh', import.meta.url));

// search runs a command in the container that gets the values on stdin, and
// returns the numbers it prints.
function search(user: string, command: string[], values: string[]): number[] {
  const found = execFileSync('bash', [asSh, user, ...command], { encoding: 'utf8', input: `${values.join('\n')}\n` });
  return found.trim().split(' ').map(Number);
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

test('a GitHub account is connected through an app of its own, and disconnected', async ({ page }) => {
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
  const account = page.getByRole('listitem').filter({ has: page.getByRole('heading', { name: organization, exact: true }) });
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
  const [inLogs, masked] = search(
    'root',
    [
      'bash',
      '-c',
      `patterns=$(cat)
      logs() { zcat -f /var/log/nginx/*log* /home/zimam/panel/shared/storage/logs/* 2>/dev/null; journalctl -a --no-pager; }
      echo "$(logs | grep -c -F -f <(printf '%s\\n' "$patterns")) $(logs | grep -c -F '/github/callback?[redacted]')"`,
    ],
    kept,
  );
  expect(masked, "Nginx's log has the callback and the referrer, both masked").toBeGreaterThanOrEqual(2);
  expect(inLogs, 'lines with the code or the state in the logs').toBe(0);
  // The panel's sessions are Base64 in its database.
  const [inDatabase, sessions] = search(
    'zimam',
    [
      'python3',
      '-I',
      '-c',
      `import base64, sqlite3, sys
values = sys.stdin.read().split()
db = sqlite3.connect("/home/zimam/panel/shared/database.sqlite")
sessions = [base64.b64decode(payload).decode() for (payload,) in db.execute("select payload from sessions")]
rest = [str(row) for table in ("cache", "github_connections", "jobs", "failed_jobs", "agent_actions") for row in db.execute(f"select * from {table}")]
print(sum(value in text for value in values for text in sessions + rest), len(sessions))`,
    ],
    kept,
  );
  expect(sessions, "the search reads the panel's sessions").toBeGreaterThan(0);
  expect(inDatabase, "rows with the code or the state in the panel's database").toBe(0);

  await confirm(page, account.getByRole('button', { name: `Disconnect ${organization}` }), `Disconnect ${organization}?`, 'Disconnect');
  await expect(page.getByText(`${organization} is disconnected`, { exact: true })).toBeVisible();
  await expect(account).toHaveCount(0);
});
