// v0.9.0's panel restore through the panel as the admin (design D7): from the
// Backups page, the progress page follows the job and, when the database is
// swapped, ends on the login page once the panel answers, with no error
// dialog of Livewire's and no "page expired" prompt on the way; the admin
// logs in with the password and the TOTP seed the setup spec made (the backup holds the same ones); the banner names the
// backup and Undo restore; a tab left open on the old session ends on the
// login page when it next talks to the panel; the undo does the same walk
// the other way; and a restore whose after-restore step fails leaves the
// panel as it was, which the owner reads. What the panel holds is checked
// from outside by e2e/scenarios/v09-panel-restore.sh, which prepared the
// backup. LXD only, like the sinks.
import { readFileSync } from 'node:fs';
import { expect, type Page } from '@playwright/test';
import { code, confirm, loadAdmin, panel, scenario, signIn, signInAsAdmin, target, test, work } from './support.ts';

const minutes = 60_000;
const backup = () => readFileSync(`${work}/v09/backup`, 'utf8').trim();

// watch records what the page shows the owner that it shouldn't: a native
// dialog (Livewire's "page expired" prompt is a confirm) and Livewire's own
// error modal, until stop() is called. It dismisses a dialog, as an owner
// would not accept one in the middle of a restore.
function watch(page: Page): { seen: string[]; stop: () => void } {
  const seen: string[] = [];
  let running = true;
  page.on('dialog', (dialog) => {
    seen.push(`dialog: ${dialog.message()}`);
    void dialog.dismiss();
  });
  void (async () => {
    while (running) {
      try {
        if ((await page.locator('#livewire-error').count()) > 0) {
          seen.push('a Livewire error modal');
          running = false;
        }
      } catch {
        // The page is navigating.
      }
      await page.waitForTimeout(250);
    }
  })();
  return { seen, stop: () => { running = false; } };
}

// restartFrom presses a restore action's trigger and follows the panel
// through the restart: the progress page and the login page. It doesn't wait
// for "The panel is restarting…": when the swap fits between two polls, PHP-FPM
// holds them through its reload and the new database sends them to the login
// page, so the page never meets an outage to announce.
async function restartThrough(page: Page, press: () => Promise<void>): Promise<string[]> {
  const watched = watch(page);
  await press();
  await expect(page).toHaveURL(/\/admin\/panel-restoring\?job=\d+/);
  await page.waitForURL(`${panel}/admin/login`, { timeout: 10 * minutes });
  watched.stop();
  return watched.seen;
}

// logInAgain signs in on the login page the restart ends on, with the TOTP
// seed the setup spec made, and waits for the panel to open whatever page
// the old session was on: the session remembers where the owner was going.
async function logInAgain(page: Page): Promise<void> {
  const admin = loadAdmin();
  await signIn(page, admin.email, admin.password);
  await expect(page.getByRole('heading', { name: 'Verify your identity' })).toBeVisible();
  await page.locator('input[autocomplete="one-time-code"]').first().click();
  await page.keyboard.type(await code(admin.secret));
  await page.waitForURL((url) => !url.pathname.includes('login'), { timeout: 30_000 });
  await expect(page.getByRole('heading', { level: 1 })).toBeVisible();
}

test.describe.configure({ mode: 'serial' });

test('v0.9.0: restoring the panel from the Backups page, the restart, the login and a stale tab', async ({ page, context, browser }) => {
  test.skip(target !== 'lxd', 'the sinks run in LXD only');
  test.setTimeout(30 * minutes);
  const id = backup();
  await signInAsAdmin(page);

  // A tab with the old session, in a context of its own so that the login
  // below doesn't renew its cookie.
  const staleContext = await browser.newContext({ storageState: await context.storageState() });
  const stale = await staleContext.newPage();
  const staleDialogs: string[] = [];
  stale.on('dialog', (dialog) => {
    staleDialogs.push(dialog.message());
    void dialog.accept();
  });
  await stale.goto(`${panel}/admin/backups`);
  await expect(stale.getByRole('button', { name: 'Restore the panel' }).first()).toBeVisible();

  await page.goto(`${panel}/admin/backups`);
  const seen = await restartThrough(page, () =>
    confirm(page, page.getByRole('button', { name: 'Restore the panel' }).first(), new RegExp(`Restore the panel’s database from ${id}\\?`), 'Restore the panel'),
  );
  expect(seen, 'nothing but the restart page between the press and the login page').toEqual([]);

  // The backup's password and 2FA still open the panel, and the banner says what happened.
  await logInAgain(page);
  await expect(page.getByText(new RegExp(`The panel’s database was restored from ${id} on `))).toBeVisible();
  await expect(page.getByText('Site pr-new added from the server', { exact: false })).toBeVisible();
  await expect(page.getByRole('button', { name: 'Undo restore' })).toBeVisible();
  scenario('v09-panel-restore.sh', 'assert-restored');

  // The tab that was open on the old session talks to the panel: it ends on the login page.
  // A tab that polls may already have been sent to the login page: then the call has nothing left to talk to.
  await stale.evaluate(() => (window as unknown as { Livewire: { all(): { $wire: { $refresh(): Promise<void> } }[] } }).Livewire.all()[0].$wire.$refresh()).catch(() => undefined);
  await expect(stale).toHaveURL(`${panel}/admin/login`, { timeout: 30_000 });
  console.log(`the stale tab met: ${staleDialogs.length ? staleDialogs.map((d) => JSON.stringify(d)).join(', ') : 'no dialog'}, and ended on the login page`);
  await staleContext.close();
});

test('v0.9.0: undoing the restore from its banner', async ({ page }) => {
  test.skip(target !== 'lxd', 'the sinks run in LXD only');
  test.setTimeout(30 * minutes);
  await signInAsAdmin(page);
  await page.goto(`${panel}/admin`);
  const seen = await restartThrough(page, () =>
    confirm(page, page.getByRole('button', { name: 'Undo restore' }), 'Undo the restore?', 'Undo restore'),
  );
  expect(seen, 'nothing but the restart page between the press and the login page').toEqual([]);

  // After an undo the password and 2FA are the ones from before the restore: the same here.
  await logInAgain(page);
  await expect(page.getByText('The panel’s database was put back to how it was before the last restore, on ')).toBeVisible();
  await expect(page.getByRole('button', { name: 'Undo restore' })).toBeVisible();
  scenario('v09-panel-restore.sh', 'assert-original');
});

test('v0.9.0: a restore whose after-restore step fails leaves the panel as it was, and says so', async ({ page }) => {
  test.skip(target !== 'lxd', 'the sinks run in LXD only');
  test.setTimeout(30 * minutes);
  const id = backup();
  scenario('v09-panel-restore.sh', 'tamper');
  try {
    await signInAsAdmin(page);
    await page.goto(`${panel}/admin/backups`);
    const watched = watch(page);
    await confirm(page, page.getByRole('button', { name: 'Restore the panel' }).first(), new RegExp(`Restore the panel’s database from ${id}\\?`), 'Restore the panel');
    await expect(page).toHaveURL(/\/admin\/panel-restoring\?job=\d+/);
    // A tab that reloads while the panel is down tries again by itself.
    await expect(page.getByText('The panel is restarting…')).toBeVisible({ timeout: 2 * minutes });
    expect(await page.evaluate(async () => (await fetch('/admin')).headers.get('refresh'))).toBe('5');
    // The database just put in may not allow this address: the page says so and stays.
    await expect(page.getByText('The panel answers, but it doesn’t let your address in.')).toBeVisible({ timeout: 2 * minutes });
    // The panel answers again with the database from before and the page
    // reloads, still signed in: the owner reads why the restore stopped.
    await expect(page.getByText(/The restore stopped and the panel stays as it was: .*e2e: forced failure/)).toBeVisible({ timeout: 10 * minutes });
    watched.stop();
    expect(watched.seen).toEqual([]);
    await expect(page.getByText('The panel is restarting…')).toBeHidden();
  } finally {
    scenario('v09-panel-restore.sh', 'untamper');
  }
  // Still signed in, with the database from before.
  await page.goto(`${panel}/admin`);
  await expect(page.getByRole('button', { name: 'Undo restore' })).toBeVisible();
  scenario('v09-panel-restore.sh', 'assert-original');
});
