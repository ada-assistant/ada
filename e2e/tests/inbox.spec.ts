import { authFile } from '../support/data'
import { expect, test } from '../support/test'

test.use({ storageState: authFile('user') })

test('the unread tab holds what was not read, the other one everything', async ({ page }) => {
  await page.goto('/notifications')
  await expect(page.getByRole('button', { name: /Morning weather failed/ })).toBeVisible()
  await expect(page.getByRole('button', { name: /Your monthly quota is at 80%/ })).toHaveCount(0)

  await page.getByRole('tab', { name: 'All' }).click()
  await expect(page).toHaveURL(/filter=all/)
  await expect(page.getByRole('button', { name: /Your monthly quota is at 80%/ })).toBeVisible()
  await expect(page.getByRole('button', { name: /A terminal was linked to your account/ })).toBeVisible()
})

test('the sidebar counts the unread notifications', async ({ page }) => {
  await page.goto('/')
  await expect(page.getByRole('link', { name: /Notifications \d+ unread/ })).toBeVisible()
})

test('a notification leads to what it is about', async ({ page }) => {
  await page.goto('/notifications?filter=all')
  await page.getByRole('button', { name: /Your train leaves in one hour/ }).click()

  await expect(page).toHaveURL(/\/chat\//)
  await expect(page.getByRole('main')).toContainText('The first direct train leaves at 06:04')
})
