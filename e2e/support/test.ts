import { test as base, expect, type Page } from '@playwright/test'
import { type Account, accounts, PASSWORD } from './data'

// what a page may log without being broken: a refused request is the subject of several tests
const IGNORED_CONSOLE = [/Failed to load resource/]

type Fixtures = {
  // every test fails on an uncaught exception, a console error or a CSP violation it did not expect
  pageErrors: string[]
}

export const test = base.extend<Fixtures>({
  pageErrors: [
    async ({ page }, use) => {
      const errors: string[] = []
      page.on('pageerror', (error) => errors.push(`uncaught: ${error.message}`))
      page.on('console', (message) => {
        if (message.type() !== 'error') return
        if (IGNORED_CONSOLE.some((pattern) => pattern.test(message.text()))) return
        errors.push(`console: ${message.text()}`)
      })
      await use(errors)
      expect(errors, 'the page logged errors').toEqual([])
    },
    { auto: true },
  ],
})

export { expect }

export async function login(page: Page, account: Account, options: { redirect?: string } = {}): Promise<void> {
  await page.goto(options.redirect ? `/login?redirect=${encodeURIComponent(options.redirect)}` : '/login')
  await page.getByLabel('Email').fill(accounts[account])
  await page.getByLabel('Password').fill(PASSWORD)
  await page.getByRole('button', { name: 'Sign in', exact: true }).click()
  await page.waitForURL((url) => url.pathname !== '/login')
}
