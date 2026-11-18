import { defineConfig, devices } from '@playwright/test'

/**
 * Demo video (frontend/e2e-demo): same backend setup as the end-to-end suite, run through
 * `pwsh bin/e2e.ps1 --config playwright.demo.config.ts`. The video is written to demo-results/video.
 */
export default defineConfig({
  testDir: './e2e-demo',
  fullyParallel: false,
  workers: 1,
  retries: 0,
  timeout: 180_000,
  expect: { timeout: 20_000 },
  reporter: [['list']],
  outputDir: './demo-results/test-results',
  use: {
    baseURL: process.env.E2E_BASE_URL ?? 'http://localhost:8123',
    locale: 'fr-FR',
    screenshot: 'only-on-failure',
    launchOptions: { slowMo: 120 },
  },
  projects: [{ name: 'chromium', use: { ...devices['Desktop Chrome'] } }],
})
