// Chromium on this host drives the real panel in the container (design
// §14.2, D12), or on a real server (E2E_TARGET=vps). The test names resolve
// to it (CIP), and the run's root (Pebble's issuing root, or Let's Encrypt's
// staging roots) is trusted through the NSS database (e2e/scripts/browser.sh). The
// recovery spec reuses the admin the setup spec creates, and the milestone
// 2 specs the one recovery leaves, so they run in that order, one at a
// time.
import { existsSync, readFileSync } from 'node:fs';
import { defineConfig, devices } from '@playwright/test';
import { domain, readState, work } from './support.ts';

const { CIP } = readState();
const resolve = `MAP *.${domain} ${CIP}`;
// The Git host's address, once githost.sh up has run: github.com for v12-github.
const githost = `${work}/githost/githost.env`;
const github = existsSync(githost) ? readFileSync(githost, 'utf8').match(/^GIT_ADDRESS=(.+)$/m)?.[1] : undefined;

export default defineConfig({
  testDir: '.',
  outputDir: `${work}/playwright`,
  workers: 1,
  fullyParallel: false,
  retries: 0,
  timeout: 180_000,
  expect: { timeout: 15_000 },
  reporter: [['list']],
  use: {
    ...devices['Desktop Chrome'],
    actionTimeout: 15_000,
    navigationTimeout: 30_000,
    launchOptions: { args: [`--host-resolver-rules=${resolve}`] },
    trace: 'retain-on-failure',
    screenshot: 'only-on-failure',
  },
  // Milestone 1 runs setup and recovery (--project recovery). Milestone 2
  // runs the rest (--project m2-default), in order, as the admin recovery
  // left: install PHP 8.4, then the sites, their certificates and the
  // switch, then the new default, which needs the sites to exist.
  // Milestone 3 runs monitoring, php84's security and the log settings
  // (--project m3-settings), on the sites milestone 2 left. v0.2.0's deploys
  // (--project v02-deploy) need the Git host (e2e/githost) and PHP 8.4, and so do
  // v0.3.0's databases and cache users (--project v03-databases), which install
  // MySQL and Valkey. v1.1.0's AI access (--project v11-ai) needs the Git host
  // and the MySQL those leave. v0.4.0's workers, cron jobs and Node.js page (--project
  // v04-workers) use v0.2.0's site "laravel" and the Node.js that
  // e2e/scenarios/v04-workers.sh leaves installed. v0.5.0's Backups page
  // (--project v05-backups) needs the sinks (e2e/sinks). v0.6.0's Server
  // security page is --project v06-security. v0.7.0's upgrade and rollback
  // from the Updates page (--project v07-upgrade, then v07-rollback) run in
  // e2e/scenarios/v07-upgrade.sh's own container, after its setup project.
  // v0.9.0's panel restore (--project v09-restore) needs the sinks and the
  // backup e2e/scenarios/v09-panel-restore.sh prepares. v1.2.0's GitHub connection
  // (--project v12-github) runs in e2e/scenarios/v12-github-page.sh, which
  // lets the Git host play GitHub. The browser maps the name itself, since
  // Playwright's own routing doesn't see a redirect.
  projects: [
    { name: 'setup', testMatch: 'setup.spec.ts' },
    { name: 'recovery', testMatch: 'recovery.spec.ts', dependencies: ['setup'] },
    { name: 'm2-install', testMatch: 'php-versions.spec.ts', grep: /done-when 3/ },
    { name: 'm2-sites', testMatch: 'sites.spec.ts', dependencies: ['m2-install'] },
    { name: 'm2-default', testMatch: 'php-versions.spec.ts', grep: /done-when 6/, dependencies: ['m2-sites'] },
    { name: 'm3-monitoring', testMatch: 'monitoring.spec.ts' },
    { name: 'm3-security', testMatch: 'security.spec.ts', dependencies: ['m3-monitoring'] },
    { name: 'm3-settings', testMatch: 'settings.spec.ts', dependencies: ['m3-security'] },
    { name: 'v02-deploy', testMatch: 'deploy.spec.ts' },
    { name: 'v03-databases', testMatch: 'databases.spec.ts' },
    {
      name: 'v12-github',
      testMatch: 'github.spec.ts',
      use: { launchOptions: { args: [`--host-resolver-rules=${resolve}, MAP github.com ${github ?? '~NOTFOUND'}`] } },
    },
    { name: 'v11-ai', testMatch: 'ai-access.spec.ts' },
    { name: 'v04-workers', testMatch: 'workers.spec.ts' },
    { name: 'v05-backups', testMatch: 'backups.spec.ts' },
    { name: 'v06-security', testMatch: 'server-security.spec.ts' },
    { name: 'v07-upgrade', testMatch: 'updates.spec.ts', grep: /an upgrade from the panel/ },
    { name: 'v07-rollback', testMatch: 'updates.spec.ts', grep: /a rollback from the panel/ },
    { name: 'v09-restore', testMatch: 'panel-restore.spec.ts' },
  ],
});
