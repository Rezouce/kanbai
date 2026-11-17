import { expect, type Browser, type Page } from '@playwright/test'

/** Accounts created by bin/e2e.ps1 (app:developer:create): keep both lists in sync. */
export const PASSWORD = process.env.E2E_PASSWORD ?? 'e2e-password-0123456789'

export const ALICE = { email: 'alice@e2e.test', name: 'Alice E2E' }
export const BOB = { email: 'bob@e2e.test', name: 'Bob E2E' }
export const CAROL = { email: 'carol@e2e.test', name: 'Carol E2E' }

export type Account = typeof ALICE

/** Opens a fresh browser context (own session cookie) and logs the account in. */
export async function loginAs(browser: Browser, account: Account): Promise<Page> {
  const context = await browser.newContext()
  const page = await context.newPage()
  await page.goto('/backlog')
  await page.getByTestId('login-email').fill(account.email)
  await page.getByTestId('login-password').fill(PASSWORD)
  await page.getByTestId('login-form').getByRole('button', { name: 'Se connecter' }).click()
  await expect(page.getByTestId('logout-button')).toBeVisible()
  return page
}

/** Selects the team in the header (the selection is stored on the server, per developer). */
export async function selectTeam(page: Page, teamName: string): Promise<void> {
  const switcher = page.getByTestId('team-switcher')
  await switcher.selectOption({ label: teamName })
  await expect(page.getByTestId('selected-team')).toHaveText(teamName)
}

/** Opens a section from the main navigation and waits for its title. */
export async function openSection(page: Page, key: string, title: string): Promise<void> {
  await page.getByTestId(`nav-${key}`).click()
  await expect(page.getByTestId('section-title')).toHaveText(title)
}
