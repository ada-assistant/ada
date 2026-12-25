import { authFile, conversations } from '../support/data'
import { expect, test } from '../support/test'

test.use({ storageState: authFile('user') })

test('the sidebar leads to every listing, and the tab is titled after the page', async ({ page }) => {
  await page.goto('/')
  const nav = page.getByRole('navigation', { name: 'Navigation' })
  for (const [link, path, heading] of [
    ['Conversations', '/conversations', 'Conversations'],
    ['Projects', '/projects', 'Projects'],
    ['Library', '/library', 'Library'],
    ['Scheduled tasks', '/scheduled-tasks', 'Scheduled tasks'],
    ['Notifications', '/notifications', 'Notifications'],
    ['Customize', '/settings/customize', 'Customize'],
  ]) {
    await nav.getByRole('link', { name: new RegExp(`^${link}`) }).click()
    await expect(page).toHaveURL(new RegExp(`${path}(\\?.*)?$`))
    await expect(page.getByRole('heading', { name: heading, level: 1 })).toBeVisible()
    await expect(page).toHaveTitle(new RegExp(heading))
  }
})

test('the account menu leads to the profile and the memories', async ({ page }) => {
  await page.goto('/')
  await page.getByRole('button', { name: 'Account menu' }).click()
  await page.getByRole('menuitem', { name: 'Memories' }).click()
  await expect(page).toHaveURL('/memory')

  await page.getByRole('button', { name: 'Account menu' }).click()
  await page.getByRole('menuitem', { name: 'My profile' }).click()
  await expect(page).toHaveURL(/\/profile/)
})

test('the command palette opens with the keyboard and leads to a conversation', async ({ page }) => {
  await page.goto('/')
  await expect(page.getByRole('button', { name: 'Account menu' })).toBeVisible()
  const palette = page.getByRole('dialog')
  // the palette is a chunk of its own: its shortcut answers a moment after the shell is drawn
  await expect(async () => {
    await page.keyboard.press('ControlOrMeta+k')
    await expect(palette).toBeVisible({ timeout: 2_000 })
  }).toPass()
  await palette.getByRole('textbox', { name: 'Search or jump to…' }).fill('sourdough')
  await palette.getByRole('option', { name: /Sourdough schedule/ }).click()

  await expect(page).toHaveURL(`/chat/${conversations.rich}`)
})

test('the palette says so when nothing matches, and Escape closes it', async ({ page }) => {
  await page.goto('/')
  await page.getByRole('button', { name: 'Open the command palette' }).click()
  const palette = page.getByRole('dialog')
  await palette.getByRole('textbox', { name: 'Search or jump to…' }).fill('zzz-nothing-is-named-like-this')
  await expect(palette.getByText('No match.')).toBeVisible()

  await page.keyboard.press('Escape')
  await expect(palette).toBeHidden()
})

test('the question mark lists the keyboard shortcuts', async ({ page }) => {
  await page.goto('/conversations')
  await expect(page.getByRole('heading', { name: 'Conversations', level: 1 })).toBeVisible()
  const help = page.getByRole('dialog').getByText('Keyboard shortcuts')
  await expect(async () => {
    await page.keyboard.press('Shift+Slash')
    await expect(help).toBeVisible({ timeout: 2_000 })
  }).toPass()
})

test('the browser goes back and forward between pages', async ({ page }) => {
  await page.goto('/projects')
  await page.getByRole('link', { name: 'Home cooking' }).click()
  await expect(page.getByRole('heading', { name: 'Home cooking', level: 1 })).toBeVisible()

  await page.goBack()
  await expect(page).toHaveURL('/projects')
  await expect(page.getByRole('heading', { name: 'Projects', level: 1 })).toBeVisible()
  await page.goForward()
  await expect(page.getByRole('heading', { name: 'Home cooking', level: 1 })).toBeVisible()
})

test('the back link of a detail page returns to its listing', async ({ page }) => {
  await page.goto('/scheduled-tasks/1')
  await page.getByRole('banner').getByRole('link', { name: 'Back' }).click()
  await expect(page).toHaveURL('/scheduled-tasks')
})

test('an address that names no page of the app falls back on the shell', async ({ page }) => {
  await page.goto('/chat/00000000-0000-7000-8000-000000000000')
  await expect(page.getByRole('button', { name: 'Account menu' })).toBeVisible()
})

test('the former inbox address leads to the notifications', async ({ page }) => {
  await page.goto('/inbox')
  await expect(page).toHaveURL('/notifications')
})
