import { defineConfig, devices } from '@playwright/test';

/**
 * Journeys through the built app: every test starts its own `kanbai serve --no-open` with
 * `KANBAI_FORGE=fake` and a seed of `tests/seeds.ts` (see `tests/fixtures.ts`). Run `pnpm build`
 * first.
 */
export default defineConfig({
  testDir: './tests',
  fullyParallel: true,
  forbidOnly: process.env.CI !== undefined,
  retries: process.env.CI === undefined ? 0 : 1,
  reporter: process.env.CI === undefined ? 'list' : [['list'], ['html', { open: 'never' }]],
  use: {
    colorScheme: 'light',
    trace: 'retain-on-failure',
    screenshot: 'only-on-failure',
  },
  projects: [{ name: 'chromium', use: { ...devices['Desktop Chrome'], colorScheme: 'light' } }],
});
