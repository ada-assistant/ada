import { test as base, expect, type Page } from '@playwright/test'
import { type Account, accounts, authFile, PASSWORD, writer, WRITERS } from './data'

// what a page may log without being broken
const IGNORED_CONSOLE = [
  // a refused request is the subject of several tests
  /Failed to load resource/,
  // the frame of an artifact forbids WebRTC, with a directive Chromium does not know yet
  /Unrecognized Content-Security-Policy directive 'webrtc'/,
]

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

/** Signed in as one of the writer accounts, chosen from the title so a retry meets the same one. */
export const writing = test.extend({
  storageState: async ({}, use, testInfo) => {
    let hash = 0
    for (const char of testInfo.titlePath.join(' ')) hash = (hash * 31 + char.charCodeAt(0)) >>> 0
    await use(authFile(`writer${(hash % WRITERS) + 1}`))
  },
})

export async function signIn(page: Page, email: string): Promise<void> {
  await page.goto('/login')
  // the dialog offering a passkey would cover the page a first sign-in lands on
  await page.evaluate(() => localStorage.setItem('ada:passkey-prompt-dismissed', '1'))
  await page.getByLabel('Email').fill(email)
  await page.getByLabel('Password').fill(PASSWORD)
  await page.getByRole('button', { name: 'Sign in', exact: true }).click()
  await page.waitForURL((url) => url.pathname !== '/login')
}

export { writer }

export async function login(page: Page, account: Account, options: { redirect?: string } = {}): Promise<void> {
  if (!options.redirect) return signIn(page, accounts[account])

  await page.goto(`/login?redirect=${encodeURIComponent(options.redirect)}`)
  await page.evaluate(() => localStorage.setItem('ada:passkey-prompt-dismissed', '1'))
  await page.getByLabel('Email').fill(accounts[account])
  await page.getByLabel('Password').fill(PASSWORD)
  await page.getByRole('button', { name: 'Sign in', exact: true }).click()
  await page.waitForURL((url) => url.pathname !== '/login')
}

/** A name no other test, nor another try of this one, has used: a retry must not meet its own leftovers. */
export const unique = (name: string): string => `${name} ${Date.now().toString(36)}${Math.floor(Math.random() * 1296).toString(36)}`
