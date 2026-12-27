import { ask } from '../support/chat'
import { artifacts, authFile } from '../support/data'
import { expect, test, unique } from '../support/test'

test.use({ storageState: authFile('user') })

test('the library is filtered by type and the filter lives in the address', async ({ page }) => {
  await page.goto('/library')
  await expect(page.getByRole('link', { name: 'Launch plan' })).toBeVisible()

  await page.getByRole('tab', { name: 'Presentations' }).click()
  await expect(page.getByRole('link', { name: 'Kickoff' })).toBeVisible()
  await expect(page.getByRole('link', { name: 'Launch plan' })).toHaveCount(0)
  await expect(page).toHaveURL(/slides/)

  await page.getByRole('tab', { name: 'Visuals' }).click()
  await expect(page.getByRole('link', { name: 'Logo draft' })).toBeVisible()
  await expect(page.getByRole('link', { name: 'Release flow' })).toBeVisible()
})

test('the library is searched', async ({ page }) => {
  await page.goto('/library')
  await page.getByRole('button', { name: 'Search the library' }).click()
  await page.getByRole('searchbox').fill('budget')

  await expect(page.getByRole('link', { name: 'Monthly budget' })).toBeVisible()
  await expect(page.getByRole('link', { name: 'Launch plan' })).toHaveCount(0)
})

test('a document shows its rendering, its source and its earlier version', async ({ page }) => {
  await page.goto(`/library/${artifacts.document}`)
  const panel = page.getByRole('region', { name: 'Launch plan' })
  await expect(panel.getByRole('listitem').filter({ hasText: 'Tell the team' })).toBeVisible()

  await panel.getByRole('button', { name: 'Source' }).click()
  await expect(panel).toContainText('## Steps')

  await panel.getByRole('button', { name: 'Preview' }).click()
  await panel.getByRole('button', { name: 'Version 2' }).click()
  await page.getByRole('menuitem', { name: /Version 1/ }).click()
  await expect(panel.getByText('You are viewing version 1, not the current one.')).toBeVisible()
  await expect(panel.getByRole('listitem').filter({ hasText: 'Tell the team' })).toHaveCount(0)
})

test('a page artifact runs in a sandboxed frame', async ({ page }) => {
  await page.goto(`/library/${artifacts.page}`)
  const frame = page.locator('iframe[title="Preview of Monthly budget"]')
  await expect(frame).toHaveAttribute('sandbox', /allow-scripts/)
  await expect(frame).not.toHaveAttribute('sandbox', /allow-same-origin/)
  await expect(page.frameLocator('iframe[title="Preview of Monthly budget"]').getByRole('heading', { name: 'Monthly budget' })).toBeVisible()
})

test('a document is edited by hand and saved as a new version', async ({ page }) => {
  await page.goto('/')
  await ask(page, 'Write the plan e2e:artifact')
  await page.getByRole('button', { name: 'Open Trip plan' }).click()

  const panel = page.getByRole('region', { name: 'Trip plan' })
  await panel.getByRole('button', { name: 'Edit' }).click()
  const editor = panel.locator('[contenteditable="true"]').first()
  await editor.click()
  await page.keyboard.press('ControlOrMeta+End')
  await page.keyboard.type(' Added by hand.')
  await panel.getByRole('button', { name: 'Save' }).click()

  await expect(panel.getByRole('button', { name: 'Version 2' })).toBeVisible()
  await expect(panel).toContainText('Added by hand.')
})

test('an artifact is deleted from the library', async ({ page }) => {
  await page.goto('/')
  await ask(page, 'Write a plan to delete e2e:artifact')
  await page.goto('/library')

  const card = page.getByRole('link', { name: 'Trip plan' }).first()
  await card.click()
  await page.getByRole('button', { name: 'Artifact options' }).click()
  await page.getByRole('menuitem', { name: 'Delete the artifact' }).click()
  await page.getByRole('dialog').getByRole('button', { name: 'Delete' }).click()

  await expect(page).toHaveURL(/\/library/)
})

test('a document is imported into the library, read there and never edited', async ({ page }) => {
  const name = `${unique('lease')}.txt`
  await page.goto('/library')
  await page.locator('[data-import-input]').setInputFiles({ name, mimeType: 'text/plain', buffer: Buffer.from('The notice period is ninety days.') })
  await expect(page.getByText('1 document imported')).toBeVisible()

  await page.getByRole('tab', { name: 'Imported' }).click()
  await page.getByRole('link', { name }).click()
  const panel = page.getByRole('region', { name })
  await expect(panel).toContainText('The notice period is ninety days.')
  await expect(panel.getByRole('button', { name: 'Edit' })).toHaveCount(0)

  await panel.getByRole('button', { name: 'Artifact options' }).click()
  const download = page.waitForEvent('download')
  await page.getByRole('menuitem', { name: 'Download' }).click()
  expect((await download).suggestedFilename()).toBe(name)
})

test('an image is not a document to import, and the refusal says so', async ({ page }) => {
  await page.goto('/library')
  const png = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR4nGNgYGD4DwABBAEAfbLI3wAAAABJRU5ErkJggg==', 'base64')
  await page.locator('[data-import-input]').setInputFiles({ name: 'photo.png', mimeType: 'image/png', buffer: png })

  await expect(page.getByRole('alert').or(page.getByRole('status')).filter({ hasText: 'photo.png' })).toBeVisible()
  await expect(page.getByRole('link', { name: 'photo.png' })).toHaveCount(0)
})

test('the assistant searches the library and cites the document it read', async ({ page }) => {
  await page.goto('/')
  await ask(page, 'How long does the dough proof? e2e:library')

  const main = page.getByRole('main')
  await expect(main.getByText('The dough proofs for four hours at 26 degrees')).toBeVisible()
  await expect(main.getByRole('link', { name: /Sourdough notes\.txt/ })).toHaveAttribute('href', new RegExp(`/library/${artifacts.upload}$`))
})
