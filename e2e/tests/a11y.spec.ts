import AxeBuilder from '@axe-core/playwright'
import { authFile, conversations } from '../support/data'
import { expect, test } from '../support/test'

test.use({ storageState: authFile('user') })

const PAGES = ['/', `/chat/${conversations.rich}`, '/conversations', '/projects', '/projects/new', '/library', '/scheduled-tasks', '/scheduled-tasks/new', '/notifications', '/memory', '/settings/customize', '/profile/account', '/profile/security']

for (const path of PAGES) {
  test(`no serious accessibility violation on ${path}`, async ({ page }) => {
    await page.goto(path)
    await page.waitForLoadState('networkidle')
    await expect(page.locator('[aria-busy="true"]:visible')).toHaveCount(0)

    const { violations } = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa']).analyze()
    const serious = violations.filter((violation) => violation.impact === 'serious' || violation.impact === 'critical')
    expect(serious.map((violation) => `${violation.id}: ${violation.nodes.map((node) => node.target.join(' ')).join(', ')}`)).toEqual([])
  })
}

test('the sign-in page has no serious accessibility violation', async ({ browser }) => {
  const context = await browser.newContext({ ignoreHTTPSErrors: true, baseURL: 'https://localhost', storageState: { cookies: [], origins: [] } })
  const page = await context.newPage()
  await page.goto('/login')
  await page.getByRole('heading', { name: 'Sign in' }).waitFor()

  // the animated showcase is decoration, hidden from assistive tech
  const { violations } = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa']).exclude('[aria-hidden="true"]').analyze()
  const serious = violations.filter((violation) => violation.impact === 'serious' || violation.impact === 'critical')
  expect(serious.map((violation) => `${violation.id}: ${violation.nodes.map((node) => node.target.join(' ')).join(', ')}`)).toEqual([])
  await context.close()
})
