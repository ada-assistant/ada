import { authFile, conversations } from '../support/data'
import { expect, test } from '../support/test'

test.use({ storageState: authFile('user') })

test('the navigation is a drawer, opened from the header and closed by a choice', async ({ page }) => {
  await page.goto('/')
  const nav = page.getByRole('navigation', { name: 'Navigation' })
  await expect(nav).not.toBeInViewport()

  await page.getByRole('button', { name: 'Open navigation' }).click()
  await expect(nav).toBeInViewport()
  await nav.getByRole('link', { name: 'Projects' }).click()

  await expect(page).toHaveURL('/projects')
  await expect(page.getByRole('heading', { name: 'Projects', level: 1 })).toBeVisible()
  await expect(nav).not.toBeInViewport()
})

test('the profile is a list of pages, each with a way back', async ({ page }) => {
  await page.goto('/profile')
  await expect(page).toHaveURL('/profile')
  await page.getByRole('link', { name: 'Security' }).click()
  await expect(page).toHaveURL('/profile/security')
  await expect(page.getByRole('heading', { name: 'Security', level: 1 })).toBeVisible()

  await page.getByRole('banner').getByRole('link', { name: 'Back' }).click()
  await expect(page).toHaveURL('/profile')
})

test('a conversation is read on a phone', async ({ page }) => {
  await page.goto(`/chat/${conversations.rich}`)
  await expect(page.getByRole('heading', { name: 'Sourdough in three steps' })).toBeVisible()
  await expect(page.getByRole('cell', { name: 'Cold proof' })).toBeVisible()
})

test('a message is sent and answered on a phone', async ({ page }) => {
  await page.goto('/')
  await page.getByRole('textbox', { name: 'How can I help you?' }).fill('Asked from a phone')
  await page.getByRole('button', { name: 'Send', exact: true }).click()
  await expect(page.getByRole('main')).toContainText('Scripted answer to: Asked from a phone', { timeout: 45_000 })
})

test('the model picker is a sheet from the bottom', async ({ page }) => {
  await page.goto('/')
  await page.getByRole('button', { name: 'Model and reasoning' }).click()
  await expect(page.getByRole('dialog')).toBeVisible()
  await page.getByRole('dialog').getByText('Smart').first().click()
  await expect(page.getByRole('button', { name: 'Model and reasoning' })).toContainText('Smart')
})

test('nothing overflows the screen sideways', async ({ page }) => {
  for (const path of ['/', '/conversations', '/projects', '/library', '/scheduled-tasks', '/notifications', '/memory', '/settings/customize', '/profile/security', `/chat/${conversations.rich}`]) {
    await page.goto(path)
    await page.waitForLoadState('networkidle')
    const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)
    expect(overflow, `${path} is wider than the screen`).toBeLessThanOrEqual(0)
  }
})
