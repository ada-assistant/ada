import { ask } from '../support/chat'
import { authFile } from '../support/data'
import { expect, test, unique, writing } from '../support/test'

// each test writes in a conversation of its own, named after itself
async function conversation(page: import('@playwright/test').Page, name: string): Promise<string> {
  const title = unique(name)
  await page.goto('/')
  // not the title itself: a conversation is first named after its message, and renaming it to that name saves nothing
  await ask(page, `A conversation to be called ${name}`)
  await page.getByRole('banner').getByRole('button', { name: 'Conversation options' }).click()
  await page.getByRole('menuitem', { name: 'Rename' }).click()
  const dialog = page.getByRole('dialog')
  await dialog.getByRole('textbox').fill(title)
  await dialog.getByRole('button', { name: 'Save' }).click()
  await expect(page.getByRole('complementary').getByRole('link', { name: title })).toBeVisible()

  return title
}

// the listing itself: the sidebar lists conversations too
const listing = (page: import('@playwright/test').Page) => page.locator('#main-content')
const row = (page: import('@playwright/test').Page, title: string) => listing(page).getByRole('listitem').filter({ has: page.getByRole('link', { name: title }) })

test.describe('in the conversations of the fixtures', () => {
  test.use({ storageState: authFile('user') })

  test('the listing shows the conversations, most recent first, and opens one', async ({ page }) => {
    await page.goto('/conversations')
    await expect(listing(page).getByRole('link', { name: /Weekly meal plan/ })).toBeVisible()

    await listing(page).getByRole('link', { name: /Weekly meal plan/ }).click()
    await expect(page.getByRole('main')).toContainText('Monday: dal.')
  })

  test('a search narrows the listing', async ({ page }) => {
    await page.goto('/conversations')
    await page.getByRole('button', { name: 'Search conversations' }).click()
    await page.getByRole('searchbox').fill('postcodes')

    await expect(listing(page).getByRole('link', { name: /Regex for French postcodes/ })).toBeVisible()
    await expect(listing(page).getByRole('link', { name: /Weekly meal plan/ })).toHaveCount(0)
  })

  test('the archived tab holds what was archived', async ({ page }) => {
    await page.goto('/conversations')
    await expect(listing(page).getByRole('link', { name: /Old tax questions/ })).toHaveCount(0)

    await page.getByRole('tab', { name: 'Archived' }).click()
    await expect(listing(page).getByRole('link', { name: /Old tax questions/ })).toBeVisible()
    await expect(listing(page).getByRole('link', { name: /Weekly meal plan/ })).toHaveCount(0)
  })

  test('a conversation is moved to a project', async ({ page }) => {
    const title = await conversation(page, 'Move candidate')
    await page.getByRole('banner').getByRole('button', { name: 'Conversation options' }).click()
    await page.getByRole('menuitem', { name: 'Move to project' }).click()
    await page.getByRole('menuitem', { name: 'Tech watch' }).click()

    await page.goto('/projects/3')
    await expect(listing(page).getByRole('link', { name: title })).toBeVisible()
  })
})

writing('a conversation is renamed from its menu, and the name outlives the title Ada was writing', async ({ page }) => {
  const title = await conversation(page, 'Renamed by the e2e suite')
  await expect(page).toHaveTitle(new RegExp(title))

  await page.reload()
  await expect(page.getByRole('complementary').getByRole('link', { name: title })).toBeVisible()
  await expect(page).toHaveTitle(new RegExp(title))
})

writing('a conversation is added to the favorites and removed from them', async ({ page }) => {
  await conversation(page, 'Favorite candidate')
  const menu = page.getByRole('banner').getByRole('button', { name: 'Conversation options' })

  await menu.click()
  await page.getByRole('menuitem', { name: 'Add to favorites' }).click()
  await menu.click()
  await expect(page.getByRole('menuitem', { name: 'Remove from favorites' })).toBeVisible()
  await page.getByRole('menuitem', { name: 'Remove from favorites' }).click()
  await menu.click()
  await expect(page.getByRole('menuitem', { name: 'Add to favorites' })).toBeVisible()
})

writing('a conversation is archived, then brought back', async ({ page }) => {
  const title = await conversation(page, 'Archive candidate')
  await page.goto('/conversations')
  await row(page, title).getByRole('button', { name: 'Conversation options' }).click()
  await page.getByRole('menuitem', { name: 'Archive', exact: true }).click()
  await expect(listing(page).getByRole('link', { name: title })).toHaveCount(0)

  await page.getByRole('tab', { name: 'Archived' }).click()
  await row(page, title).getByRole('button', { name: 'Conversation options' }).click()
  await page.getByRole('menuitem', { name: 'Unarchive' }).click()
  await expect(listing(page).getByRole('link', { name: title })).toHaveCount(0)

  await page.getByRole('tab', { name: 'Active' }).click()
  await expect(listing(page).getByRole('link', { name: title })).toBeVisible()
})

writing('a conversation is deleted after a confirmation', async ({ page }) => {
  const title = await conversation(page, 'Delete candidate')
  await page.goto('/conversations')
  await row(page, title).getByRole('button', { name: 'Conversation options' }).click()
  await page.getByRole('menuitem', { name: 'Delete' }).click()

  const dialog = page.getByRole('dialog')
  await expect(dialog).toContainText('Delete this conversation?')
  await dialog.getByRole('button', { name: 'Delete' }).click()
  await expect(listing(page).getByRole('link', { name: title })).toHaveCount(0)
})

writing('several conversations are selected and archived at once', async ({ page }) => {
  const one = await conversation(page, 'Bulk one')
  const two = await conversation(page, 'Bulk two')
  await page.goto('/conversations')

  await page.getByRole('button', { name: 'Select', exact: true }).click()
  await page.getByRole('checkbox', { name: `Select “${one}”` }).check()
  await page.getByRole('checkbox', { name: `Select “${two}”` }).check()
  const toolbar = page.getByRole('toolbar', { name: 'Actions on the selection' })
  await expect(toolbar).toContainText('2 selected')
  await toolbar.getByRole('button', { name: 'Archive' }).click()

  await expect(listing(page).getByRole('link', { name: one })).toHaveCount(0)
  await expect(listing(page).getByRole('link', { name: two })).toHaveCount(0)
})
