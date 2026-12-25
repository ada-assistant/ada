import { authFile } from '../support/data'
import { expect, test } from '../support/test'

test.use({ storageState: authFile('user') })

test('the three kinds of sources are tabs kept in the address', async ({ page }) => {
  await page.goto('/settings/customize')
  await expect(page.getByRole('tab', { name: 'Calendars · 2' })).toHaveAttribute('aria-selected', 'true')

  await page.getByRole('tab', { name: 'Feeds · 2' }).click()
  await expect(page).toHaveURL(/tab=feeds/)
  await expect(page.getByRole('link', { name: 'Symfony blog' })).toBeVisible()

  await page.getByRole('tab', { name: 'Connectors · 1' }).click()
  await expect(page).toHaveURL(/tab=connectors/)
  await expect(page.getByRole('link', { name: 'Issue tracker' })).toBeVisible()
})

test('a former listing address lands on its tab', async ({ page }) => {
  await page.goto('/settings/feeds')
  await expect(page).toHaveURL('/settings/customize?tab=feeds')
  await expect(page.getByRole('link', { name: 'Symfony blog' })).toBeVisible()
})

test('a calendar on a private address is refused', async ({ page }) => {
  await page.goto('/settings/calendars/new')
  await page.getByRole('textbox', { name: 'Name' }).fill('Inside the network')
  await page.getByRole('textbox', { name: 'iCal URL' }).fill('http://llm-mock:8080/calendar.ics')
  await page.getByRole('button', { name: 'Add', exact: true }).click()

  await expect(page).toHaveURL('/settings/calendars/new')
  await expect(page.getByRole('textbox', { name: 'iCal URL' })).toHaveAttribute('aria-invalid', 'true')
})

test('a calendar address that is not a link is refused', async ({ page }) => {
  await page.goto('/settings/calendars/new')
  await page.getByRole('textbox', { name: 'Name' }).fill('Not a link')
  await page.getByRole('textbox', { name: 'iCal URL' }).fill('ftp://example.com/calendar.ics')
  await page.getByRole('button', { name: 'Add', exact: true }).click()

  await expect(page).toHaveURL('/settings/calendars/new')
  await expect(page.getByRole('textbox', { name: 'iCal URL' })).toHaveAttribute('aria-invalid', 'true')
})

test('the page of a calendar never shows its secret address in full', async ({ page }) => {
  await page.goto('/settings/calendars/1')
  await expect(page.getByRole('heading', { name: 'Personal', level: 1 })).toBeVisible()
  await expect(page.getByText('Secret address: it is never shown in full.')).toBeVisible()
  await expect(page.getByText('https://calendar.example.com/personal.ics')).toHaveCount(0)

  await page.getByRole('banner').getByRole('link', { name: 'Edit' }).click()
  await expect(page.getByRole('textbox', { name: 'Name' })).toHaveValue('Personal')
  await expect(page.getByRole('textbox', { name: 'iCal URL' })).toHaveValue('')
})

test('a calendar that cannot be read any more is not saved, and is removed from its page', async ({ page }) => {
  await page.goto('/settings/calendars/2/edit')
  await page.getByRole('textbox', { name: 'Name' }).fill('Team rota')
  await page.getByRole('button', { name: 'Save' }).click()
  // the address is kept when the field is left empty, and read again before anything is saved
  await expect(page.getByText(/Could not read the calendar feed/)).toBeVisible()
  await expect(page).toHaveURL('/settings/calendars/2/edit')

  await page.goto('/settings/calendars/2')
  await page.getByRole('button', { name: 'Source options' }).click()
  await page.getByRole('menuitem', { name: 'Delete' }).click()
  await page.getByRole('dialog').getByRole('button', { name: 'Delete' }).click()
  await expect(page).toHaveURL(/\/settings\/customize/)
  await expect(page.getByRole('link', { name: 'Team', exact: true })).toHaveCount(0)
})

test('a feed that cannot be read is refused, with the reason on its address', async ({ page }) => {
  await page.goto('/settings/feeds/2/edit')
  await expect(page.getByRole('textbox', { name: 'Site or feed address' })).toHaveValue('https://feeds.example.com/hn.xml')
  await page.getByRole('textbox', { name: 'Name' }).fill('HN front page')
  await page.getByRole('button', { name: 'Save' }).click()

  await expect(page.getByRole('textbox', { name: 'Site or feed address' })).toHaveAttribute('aria-invalid', 'true')
  await expect(page.getByRole('alert')).toBeVisible()
  await expect(page).toHaveURL('/settings/feeds/2/edit')
})

test('the permissions of a connector are set tool by tool', async ({ page }) => {
  await page.goto('/settings/connectors/1')
  await expect(page.getByRole('heading', { name: 'Issue tracker', level: 1 })).toBeVisible()
  await expect(page.getByText('Search issues')).toBeVisible()
  await expect(page.getByText('Create an issue')).toBeVisible()
  await expect(page.getByText('https://mcp.example.com/tracker')).toHaveCount(0)
})

test('a connector on a private address is refused', async ({ page }) => {
  await page.goto('/settings/connectors/new')
  await page.getByRole('textbox', { name: 'Name' }).fill('Inside the network')
  await page.getByRole('textbox', { name: 'Server URL' }).fill('http://llm-mock:8080/mcp')
  await page.getByRole('button', { name: 'Add', exact: true }).click()

  await expect(page).toHaveURL('/settings/connectors/new')
})
