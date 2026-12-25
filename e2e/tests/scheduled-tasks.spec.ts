import { authFile } from '../support/data'
import { expect, test } from '../support/test'

test.use({ storageState: authFile('user') })

async function create(page: import('@playwright/test').Page, name: string): Promise<void> {
  await page.goto('/scheduled-tasks/new')
  await page.getByRole('textbox', { name: 'Name' }).fill(name)
  await page.getByRole('textbox', { name: 'Instructions' }).fill('Say hello to the e2e suite.')
  await page.getByRole('button', { name: 'Create task' }).click()
  await expect(page.getByRole('heading', { name, level: 1 })).toBeVisible()
}

test('a daily task is created with its schedule', async ({ page }) => {
  await page.goto('/scheduled-tasks')
  await page.getByRole('link', { name: 'New task' }).click()
  await page.getByRole('textbox', { name: 'Name' }).fill('E2E daily hello')
  await page.getByRole('textbox', { name: 'Instructions' }).fill('Say hello to the e2e suite.')
  await page.getByRole('textbox', { name: 'Time' }).fill('06:45')
  await expect(page.getByRole('status').filter({ hasText: 'Every day at 06:45' })).toBeVisible()
  await page.getByRole('button', { name: 'Create task' }).click()

  await expect(page.getByRole('heading', { name: 'E2E daily hello', level: 1 })).toBeVisible()
  await expect(page.getByText('Every day at 06:45')).toBeVisible()
})

test('a task without instructions is refused', async ({ page }) => {
  await page.goto('/scheduled-tasks/new')
  await page.getByRole('textbox', { name: 'Name' }).fill('No instructions')
  await page.getByRole('button', { name: 'Create task' }).click()
  await expect(page).toHaveURL('/scheduled-tasks/new')
})

test('a sentence is turned into a draft of the task', async ({ page }) => {
  await page.goto('/scheduled-tasks/new')
  await page.getByRole('textbox', { name: 'Describe the task' }).fill('Every morning at 7:30, the weather in Lyon')
  await page.getByRole('button', { name: 'Prepare' }).click()

  await expect(page.getByRole('textbox', { name: 'Name' })).toHaveValue('Morning weather', { timeout: 30_000 })
  await expect(page.getByRole('textbox', { name: 'Instructions' })).toHaveValue('Give the weather forecast of the day for Lyon, in three lines.')
  await expect(page.getByRole('textbox', { name: 'Time' })).toHaveValue('07:30')
})

test('a task is run at once and its result arrives without a reload', async ({ page }) => {
  await create(page, 'E2E run now')
  await page.getByRole('button', { name: 'Run now' }).first().click()

  await expect(page.getByRole('heading', { name: 'Latest result' })).toBeVisible({ timeout: 45_000 })
  await expect(page.getByText('Scripted answer to: Say hello to the e2e suite.').first()).toBeVisible({ timeout: 45_000 })
})

test('a task is paused and resumed', async ({ page }) => {
  await create(page, 'E2E pause')
  await page.getByRole('button', { name: 'Active' }).click()
  await expect(page.getByRole('button', { name: 'Inactive' })).toBeVisible()
  await page.getByRole('button', { name: 'Inactive' }).click()
  await expect(page.getByRole('button', { name: 'Active' })).toBeVisible()
})

test('a task is edited, then deleted', async ({ page }) => {
  await create(page, 'E2E edit me')
  await page.getByRole('banner').getByRole('link', { name: 'Edit' }).click()
  await page.getByRole('textbox', { name: 'Name' }).fill('E2E edited')
  await page.getByRole('button', { name: 'Save' }).click()
  await expect(page.getByRole('heading', { name: 'E2E edited', level: 1 })).toBeVisible()

  await page.getByRole('button', { name: 'Task options' }).click()
  await page.getByRole('menuitem', { name: 'Delete' }).click()
  await page.getByRole('dialog').getByRole('button', { name: 'Delete' }).click()
  await expect(page).toHaveURL('/scheduled-tasks')
  await expect(page.getByRole('link', { name: 'E2E edited' })).toHaveCount(0)
})

test('the history of a task is filtered by outcome and a run is read', async ({ page }) => {
  await page.goto('/scheduled-tasks/1')
  await expect(page.getByText('3 runs')).toBeVisible()

  await page.getByRole('tab', { name: 'Failed' }).click()
  await expect(page.getByRole('link', { name: /The provider did not answer in time/ })).toBeVisible()
  await expect(page.getByRole('link', { name: /Cloudy/ })).toHaveCount(0)

  await page.getByRole('link', { name: /The provider did not answer in time/ }).click()
  await expect(page).toHaveURL('/scheduled-tasks/1/runs/1')
  await expect(page.getByText('Failed').first()).toBeVisible()
})

test('a message of a conversation is scheduled as a task', async ({ page }) => {
  await page.goto('/scheduled-tasks/new?from_message=3')
  await expect(page.getByRole('textbox', { name: 'Name' })).toHaveValue('Morning weather', { timeout: 30_000 })
})

test('the upcoming view lists the next runs', async ({ page }) => {
  await page.goto('/scheduled-tasks')
  await page.getByRole('tab', { name: 'Upcoming' }).click()
  await expect(page).toHaveURL(/view=upcoming/)
  await expect(page.getByRole('heading', { name: 'Scheduled tasks' })).toBeVisible()
})
