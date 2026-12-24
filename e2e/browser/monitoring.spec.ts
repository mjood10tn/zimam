// Milestone 3's monitoring (design §2 done-when 8, §7.5), through the panel
// as the admin: the Monitoring page shows live values from system.metrics,
// read again every 5 seconds. The checks of the stored samples and their
// pruning are e2e/scenarios/m3-monitoring.sh's.
import { expect } from '@playwright/test';
import { panel, scenario, signInAsAdmin, test } from './support.ts';

test('done-when 8: metric samples, their pruning, and live values on the Monitoring page', async ({ page }) => {
  test.setTimeout(10 * 60_000);
  scenario('m3-monitoring.sh', 'samples');
  scenario('m3-monitoring.sh', 'prune');

  await signInAsAdmin(page);
  await page.goto(`${panel}/admin/monitoring`);
  // Blade's whitespace surrounds the texts, so the patterns aren't anchored.
  const readAt = page.getByText(/Read at \d\d:\d\d:\d\d, every 5 seconds\./);
  await expect(readAt).toBeVisible();
  const first = await readAt.innerText();
  // The CPU and network rates come from the stored sample, or from the
  // second reading.
  await expect(page.getByText(/\d+% busy/)).toBeVisible({ timeout: 30_000 });
  await expect(page.getByText(/ available of /)).toBeVisible();
  await expect(page.getByText(/ in · .* out/)).toBeVisible();
  await expect(page.getByText(/% used, .* free of /).first()).toBeVisible();
  const services = page.getByRole('region', { name: 'Services' });
  await expect(services.locator('dt:has-text("nginx.service") + dd')).toHaveText('Active');
  // The charts load as they scroll into view, and each draws at least its axes.
  const chart = page.locator('.fi-wi-chart canvas').first();
  await chart.scrollIntoViewIfNeeded();
  await expect
    .poll(() =>
      chart.evaluate((el) => {
        const canvas = el as HTMLCanvasElement;
        return canvas.getContext('2d')!.getImageData(0, 0, canvas.width, canvas.height).data.some((value) => value > 0);
      }),
    )
    .toBe(true);
  // Live: the reading's time moves on without a reload.
  await expect(readAt).not.toHaveText(first, { timeout: 20_000 });
});

test('on a phone the top bar keeps the logo and the panel name clear of the search', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 });
  await signInAsAdmin(page);
  await page.goto(`${panel}/admin/monitoring`);
  const box = async (selector: string) => (await page.locator(selector).first().boundingBox())!;
  const logo = await box('.fi-topbar .zimam-logo-reversed');
  const host = await box('.zimam-topbar-host');
  const search = await box('.fi-global-search-field');
  expect(logo.x + logo.width).toBeLessThanOrEqual(host.x);
  expect(host.width).toBeGreaterThanOrEqual(60);
  expect(host.x + host.width).toBeLessThanOrEqual(search.x);
  expect(search.height).toBeGreaterThanOrEqual(44);
  // A tap on the icon opens the search over the bar.
  await page.mouse.click(search.x + search.width / 2, search.y + search.height / 2);
  await expect(page.getByRole('searchbox')).toBeFocused();
  expect((await box('.fi-global-search-field')).width).toBeGreaterThan(300);
});
