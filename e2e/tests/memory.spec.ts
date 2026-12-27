import { authFile } from '../support/data'
import { expect, test } from '../support/test'

test.use({ storageState: authFile('user') })

const fact = (page: import('@playwright/test').Page, text: string) => page.getByRole('listitem').filter({ hasText: text })

async function open(page: import('@playwright/test').Page, theme: string): Promise<void> {
  await page.getByRole('button', { name: new RegExp(`^${theme}`) }).click()
  await expect(page.getByRole('heading', { name: theme, level: 2 })).toBeVisible()
}

test('the themes list their facts, private ones apart', async ({ page }) => {
  await page.goto('/memory')
  await open(page, 'Food')
  await expect(fact(page, 'Is allergic to peanuts')).toBeVisible()

  await open(page, 'Work')
  await expect(fact(page, 'Leads a team of five')).toBeVisible()

  await page.getByRole('tab', { name: /Private/ }).click()
  await expect(fact(page, 'Leads a team of five')).toBeVisible()
  await expect(fact(page, 'Works as a backend developer')).toHaveCount(0)
})

test('a theme is added with its facts, a fact is published, then the theme is deleted', async ({ page }) => {
  await page.goto('/memory')
  await page.getByRole('button', { name: 'New memory' }).click()
  await page.getByRole('textbox', { name: 'Theme' }).fill('E2E hobbies')
  await page.getByRole('textbox', { name: 'Facts' }).fill('- Plays the cello\n- Climbs on Sundays')
  await page.getByRole('button', { name: 'Add', exact: true }).last().click()

  await open(page, 'E2E hobbies')
  await expect(fact(page, 'Plays the cello')).toBeVisible()
  // every new fact is private until its owner says otherwise
  await expect(fact(page, 'Plays the cello').getByRole('button', { name: 'Mark public' })).toBeVisible()
  await fact(page, 'Plays the cello').getByRole('button', { name: 'Mark public' }).click()
  await expect(fact(page, 'Plays the cello').getByRole('button', { name: 'Mark private' })).toBeVisible()

  await page.getByRole('button', { name: 'Theme options' }).click()
  await page.getByRole('menuitem', { name: 'Delete theme' }).click()
  await page.getByRole('dialog').getByRole('button', { name: 'Delete' }).click()
  await expect(page.getByRole('button', { name: /^E2E hobbies/ })).toHaveCount(0)
})

test('a fact is added to a theme, edited and deleted', async ({ page }) => {
  await page.goto('/memory')
  await open(page, 'Travel')
  const add = page.getByRole('textbox', { name: 'Add a fact to “Travel”…' })
  await add.fill('Has a rail pass')
  await add.press('Enter')
  await expect(fact(page, 'Has a rail pass')).toBeVisible()
  await expect(fact(page, 'Has a rail pass').getByText('New', { exact: true })).toBeVisible()

  await fact(page, 'Has a rail pass').getByRole('button', { name: 'Fact options' }).click()
  await page.getByRole('menuitem', { name: 'Edit' }).click()
  const editor = page.getByRole('textbox', { name: 'Edit the fact' })
  await editor.fill('Has a rail pass until June')
  await editor.press('Enter')
  await expect(fact(page, 'Has a rail pass until June')).toBeVisible()

  await fact(page, 'Has a rail pass until June').getByRole('button', { name: 'Fact options' }).click()
  await page.getByRole('menuitem', { name: 'Delete' }).click()
  await expect(fact(page, 'Has a rail pass until June')).toHaveCount(0)
})

test('a theme says what each audience is given of it', async ({ page }) => {
  await page.goto('/memory')
  await open(page, 'Work')
  await expect(page.getByText('Backend developer, works with Symfony, team of five.').first()).toBeVisible()

  await page.getByRole('button', { name: 'Public models' }).click()
  await expect(page.getByText('Backend developer, works with Symfony.').first()).toBeVisible()
  await expect(page.getByText('Backend developer, works with Symfony, team of five.')).toHaveCount(0)
})

test('the memory is searched across themes', async ({ page }) => {
  await page.goto('/memory')
  // the themes first: a search opened while they load is closed again when they arrive
  await expect(page.getByRole('heading', { name: 'Food', level: 2 })).toBeVisible()
  const search = page.getByRole('searchbox')
  await expect(async () => {
    if (!(await search.isVisible())) await page.getByRole('button', { name: 'Search your memories…' }).click()
    await expect(search).toBeVisible({ timeout: 2_000 })
  }).toPass()
  await search.fill('train')

  await expect(page.getByText('Prefers the train to the plane')).toBeVisible()
  await expect(page.getByText('Is allergic to peanuts')).toHaveCount(0)
})

test('the interview starts a conversation where the assistant asks the questions', async ({ page }) => {
  await page.goto('/memory')
  await page.getByRole('button', { name: 'Get to know me' }).click()
  await expect(page).toHaveURL(/\/chat\//)
  await expect(page.getByRole('main')).toContainText('Scripted answer to:', { timeout: 45_000 })
})
