import { authFile } from '../support/data'
import { expect, test, unique } from '../support/test'

test.use({ storageState: authFile('user') })

test('a project is created, edited and deleted', async ({ page }) => {
  await page.goto('/projects')
  await page.getByRole('link', { name: 'New project' }).click()
  await page.getByRole('textbox', { name: 'Name' }).fill('E2E garden')
  await page.getByRole('textbox', { name: 'Description' }).fill('What to plant and when.')
  await page.getByRole('textbox', { name: 'Context' }).fill('A small garden facing south.')
  await page.getByRole('button', { name: 'Create project' }).click()

  await expect(page.getByRole('heading', { name: 'E2E garden', level: 1 })).toBeVisible()
  await expect(page.getByText('A small garden facing south.')).toBeVisible()

  await page.getByRole('banner').getByRole('link', { name: 'Edit' }).click()
  await page.getByRole('textbox', { name: 'Name' }).fill('E2E orchard')
  await page.getByRole('button', { name: 'Save' }).click()
  await expect(page.getByRole('heading', { name: 'E2E orchard', level: 1 })).toBeVisible()

  await page.getByRole('button', { name: 'Project options' }).click()
  await page.getByRole('menuitem', { name: 'Delete' }).click()
  await page.getByRole('dialog').getByRole('button', { name: 'Delete' }).click()
  await expect(page).toHaveURL('/projects')
  await expect(page.getByRole('link', { name: 'E2E orchard' })).toHaveCount(0)
})

test('a project without a name is refused, with the error on its field', async ({ page }) => {
  await page.goto('/projects/new')
  await page.getByRole('textbox', { name: 'Name' }).fill('   ')
  await page.getByRole('button', { name: 'Create project' }).click()

  await expect(page).toHaveURL('/projects/new')
  await expect(page.getByRole('textbox', { name: 'Name' })).toHaveAttribute('aria-invalid', 'true')
})

test('a conversation started in a project belongs to it', async ({ page }) => {
  await page.goto('/projects/2')
  await page.getByRole('textbox', { name: 'Start a conversation in this project…' }).fill('Asked inside the side project')
  await page.getByRole('button', { name: 'Send', exact: true }).click()
  await expect(page).toHaveURL(/\/chat\//)
  await expect(page.getByRole('main')).toContainText('Scripted answer to: Asked inside the side project', { timeout: 45_000 })

  await page.goto('/projects/2')
  await expect(page.getByRole('heading', { name: 'Side project', level: 1 })).toBeVisible()
  // the one of the fixtures, and the one just started
  await expect(page.locator('#main-content').getByRole('listitem').nth(1)).toBeVisible()
})

test('the listing is searched and sorted by name', async ({ page }) => {
  await page.goto('/projects')
  await page.getByRole('button', { name: 'Search projects…' }).click()
  await page.getByRole('searchbox').fill('cook')
  await expect(page.getByRole('link', { name: 'Home cooking' })).toBeVisible()
  await expect(page.getByRole('link', { name: 'Tech watch' })).toHaveCount(0)

  await page.getByRole('searchbox').fill('')
  await page.getByRole('button', { name: 'Sort' }).click()
  await page.getByRole('menuitem', { name: 'A–Z' }).click()
  await expect(page).toHaveURL(/sort=name/)
  await expect(page.getByRole('link', { name: 'Home cooking' })).toBeVisible()
})

test('the page of an unknown project says so', async ({ page }) => {
  await page.goto('/projects/999999')
  await expect(page.getByText("Couldn't load this page")).toBeVisible()
})

test('a project page offers to chat with its context included', async ({ page }) => {
  await page.goto('/projects/1')
  await expect(page.getByText('Project context and instructions included')).toBeVisible()
  await expect(page.locator('#main-content').getByRole('link', { name: /Weekly meal plan/ })).toBeVisible()
})

test('a document added to a project is listed there and opens in the library', async ({ page }) => {
  const name = `${unique('menu')}.md`
  await page.goto('/projects/2')
  await page.locator('[data-import-input]').setInputFiles({ name, mimeType: 'text/markdown', buffer: Buffer.from('# Menu\n\nSoup on Monday.') })
  await page.getByRole('link', { name }).click()

  await expect(page.getByRole('region', { name })).toContainText('Soup on Monday.')
})
