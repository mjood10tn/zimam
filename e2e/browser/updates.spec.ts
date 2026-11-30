// v0.7.0's Updates page (R07-D6, D7, D9), as the admin, driven by
// e2e/scenarios/v07-upgrade.sh, which sets E2E_UPGRADE_FROM and
// E2E_UPGRADE_TO and checks the server from outside the browser:
//   - upgrade: Check now lists the newer release, Upgrade (with the
//     password) starts it, and the progress, without a reload by the test,
//     follows the job through the agent's and the panel's own restart to
//     "installed"; the history shows it done;
//   - rolls back: Roll back (with the password) goes back to the kept
//     release, and the page shows it installed, with no rollback offered.
// Screenshots at 400 and 1280 px go to $E2E_WORK/screens.
import { mkdirSync } from 'node:fs';
import { expect, type Page } from '@playwright/test';
import { confirm, panel, signInAsAdmin, test, untilText, work } from './support.ts';

const minutes = 60_000;
const screens = `${work}/screens`;
const from = process.env.E2E_UPGRADE_FROM ?? '';
const to = process.env.E2E_UPGRADE_TO ?? '';
const escape = (s: string) => s.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');

async function shoot(page: Page, name: string): Promise<void> {
  mkdirSync(screens, { recursive: true });
  for (const width of [400, 1280]) {
    await page.setViewportSize({ width, height: 900 });
    await page.goto(`${panel}/admin/updates`);
    await page.waitForTimeout(1_000);
    await page.screenshot({ path: `${screens}/${name}-${width}.png`, fullPage: true });
  }
}

test('v0.7.0: an upgrade from the panel, across its own restart', async ({ page }) => {
  test.setTimeout(30 * minutes);
  expect(from).not.toBe('');
  expect(to).not.toBe('');
  await signInAsAdmin(page);
  await page.goto(`${panel}/admin/updates`);
  await expect(page.getByText(`Zimam ${from} is installed.`)).toBeVisible();

  await page.getByRole('button', { name: 'Check now', exact: true }).click();
  await untilText(page, new RegExp(`Available releases\\s+${escape(to)}`), null, 3 * minutes);

  // Count the page's own reloads: the progress reloads it once the new
  // panel answers /up, if a poll lands while the panel restarts.
  let reloads = 0;
  page.on('framenavigated', (frame) => {
    if (frame === page.mainFrame()) reloads++;
  });
  await confirm(page, page.getByRole('button', { name: 'Upgrade', exact: true }).first(), 'Upgrade Zimam', 'Upgrade');
  await expect(page.getByText(`Moving to ${to}`)).toBeVisible();
  await expect(page.getByText(new RegExp(`Zimam ${escape(to)} is installed`)).first()).toBeVisible({ timeout: 25 * minutes });
  console.log(`the page reloaded itself ${reloads} times during the upgrade`);

  await page.reload();
  await expect(page.getByText(`Zimam ${to} is installed.`)).toBeVisible();
  await expect(page.getByRole('listitem').filter({ hasText: `${from} to ${to}` }).first()).toContainText('Done');
  await expect(page.getByRole('button', { name: `Roll back to ${from}` })).toBeVisible();
  await shoot(page, 'updates-upgraded');
});

test('v0.7.0: a rollback from the panel', async ({ page }) => {
  test.setTimeout(20 * minutes);
  await signInAsAdmin(page);
  await page.goto(`${panel}/admin/updates`);
  await expect(page.getByText(`Zimam ${to} is installed.`)).toBeVisible();

  await confirm(page, page.getByRole('button', { name: `Roll back to ${from}` }), 'Roll back Zimam', 'Roll back');
  await expect(page.getByText(`Moving to ${from}`)).toBeVisible();
  await expect(page.getByText(new RegExp(`Zimam ${escape(from)} is installed`)).first()).toBeVisible({ timeout: 15 * minutes });

  await page.reload();
  await expect(page.getByText(`Zimam ${from} is installed.`)).toBeVisible();
  await expect(page.getByRole('button', { name: /^Roll back to/ })).toHaveCount(0);
  await expect(page.getByRole('listitem').filter({ hasText: `${to} to ${from}` }).first()).toContainText('Done');
  await shoot(page, 'updates-rolled-back');
});
