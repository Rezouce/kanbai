import { defineConfig, devices } from '@playwright/test'

/**
 * End-to-end suite (TASK 190): real browser, real Symfony backend, isolated test database.
 * Run it with `npm run e2e` (bin/e2e.ps1 creates the database and the accounts, builds the SPA,
 * starts the PHP server, runs this config, then cleans everything). See README.md.
 */
export default defineConfig({
  testDir: './e2e',
  // The scenarios share one database and follow one another (team, task, sprint...).
  fullyParallel: false,
  workers: 1,
  retries: 0,
  forbidOnly: true,
  // The PHP built-in server answers one request at a time: generous timeouts.
  timeout: 180_000,
  expect: { timeout: 20_000 },
  reporter: [['list']],
  outputDir: './test-results',
  use: {
    baseURL: process.env.E2E_BASE_URL ?? 'http://localhost:8123',
    locale: 'fr-FR',
    trace: 'retain-on-failure',
    screenshot: 'only-on-failure',
  },
  projects: [{ name: 'chromium', use: { ...devices['Desktop Chrome'] } }],
})
