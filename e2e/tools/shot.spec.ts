import { mkdirSync, writeFileSync } from 'node:fs'
import { expect, test } from '@playwright/test'
import { type Account, accounts, NOW, PASSWORD } from '../support/data'

// SHOT_PATH: one path or several, separated by commas. SHOT_CLICK: selectors clicked in order before the picture
// (`;` between them), to show a menu or a dialog. SHOT_FULL=1: the whole scrolled page instead of the screen.
const paths = (process.env.SHOT_PATH || '/').split(',').map((path) => path.trim())
const theme = process.env.SHOT_THEME === 'dark' ? 'dark' : 'light'
const clicks = (process.env.SHOT_CLICK ?? '').split(';').map((selector) => selector.trim()).filter(Boolean)
// the development stack has its own account (make api-fixtures) and lives at the real time
const dev = process.env.SHOT_STACK === 'dev'
const account = (process.env.SHOT_USER || 'user') as Account | 'none'
const credentials = dev
  ? { email: process.env.SHOT_EMAIL || 'demo@example.com', password: process.env.SHOT_PASSWORD || 'password' }
  : { email: accounts[account as Account], password: PASSWORD }

const slug = (path: string): string => path.replace(/^\/+|\/+$/g, '').replace(/[^a-z0-9]+/gi, '-') || 'home'

test('shot', async ({ page }, testInfo) => {
  mkdirSync('shots', { recursive: true })
  await page.emulateMedia({ colorScheme: theme })
  if (!dev) await page.clock.setFixedTime(new Date(NOW))

  if (account !== 'none') {
    await page.goto('/login')
    await page.getByLabel('Email').fill(credentials.email)
    await page.getByLabel('Password').fill(credentials.password)
    await page.getByRole('button', { name: 'Sign in', exact: true }).click()
    await page.waitForURL((url) => url.pathname !== '/login')
    await page.evaluate(() => localStorage.setItem('ada:passkey-prompt-dismissed', '1'))
  }

  for (const path of paths) {
    await page.goto(path)
    await page.waitForLoadState('networkidle')
    await expect(page.locator('[aria-busy="true"]:visible')).toHaveCount(0)
    for (const selector of clicks) await page.locator(selector).first().click()
    if (clicks.length > 0) await page.waitForTimeout(400)

    if (process.env.SHOT_FULL === '1') {
      // the page scrolls inside the shell: let it grow to its content for the picture
      await page.addStyleTag({ content: 'html, body, #app, .h-app { height: auto !important; min-height: 100dvh; } * { overflow: visible !important; }' })
    }

    const file = `shots/${slug(path)}-${testInfo.project.name}-${theme}`
    await page.screenshot({ path: `${file}.png`, fullPage: process.env.SHOT_FULL === '1', animations: 'disabled' })
    writeFileSync(`${file}.aria.yml`, await page.locator('body').ariaSnapshot())
    console.log(`\nshot: e2e/${file}.png (and .aria.yml)`)
  }
})
