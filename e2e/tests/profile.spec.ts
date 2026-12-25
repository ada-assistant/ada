import { accounts, authFile, PASSWORD } from '../support/data'
import { expect, login, test } from '../support/test'

test.describe('reading', () => {
  test.use({ storageState: authFile('user') })

  test('each section of the profile is a page of its own', async ({ page }) => {
    await page.goto('/profile/account')
    const sections = page.getByRole('navigation', { name: 'My profile' })
    for (const [link, path, heading] of [
      ['Preferences', '/profile/preferences', 'Preferences'],
      ['Notifications', '/profile/notifications', 'Notifications'],
      ['Assistant', '/profile/assistant', 'Assistant'],
      ['Security', '/profile/security', 'Security'],
      ['Devices', '/profile/devices', 'Devices'],
      ['Messaging apps', '/profile/channels', 'Messaging apps'],
      ['Usage', '/profile/usage', 'Usage'],
    ]) {
      await sections.getByRole('link', { name: link }).click()
      await expect(page).toHaveURL(path)
      await expect(page.getByRole('heading', { name: heading, level: 1 })).toBeVisible()
    }
  })

  test('a former tab link lands on the page of its section', async ({ page }) => {
    await page.goto('/profile?tab=security')
    await expect(page).toHaveURL('/profile/security')
    await page.goto('/profile#usage')
    await expect(page).toHaveURL('/profile/usage')
  })

  test('the usage page shows what is left of the monthly quota', async ({ page }) => {
    await page.goto('/profile/usage')
    // what the fixtures counted, plus the few tokens of the conversations this run started
    await expect(page.getByText(/1,24\d,\d{3} \/ 5,000,000/)).toBeVisible()
    await expect(page.getByText(/25% used — 3,7\d{2},\d{3} remaining/)).toBeVisible()
  })

  test('a linked terminal is listed with what it may do', async ({ page }) => {
    await page.goto('/profile/devices')
    await expect(page.getByRole('listitem').filter({ hasText: 'laptop' })).toContainText('darwin')
    await page.getByRole('button', { name: 'Device settings' }).click()
    await expect(page.getByRole('combobox', { name: 'Approvals' })).toHaveValue('read_only')
    await expect(page.getByRole('checkbox', { name: 'Allow public models' })).not.toBeChecked()
  })

  test('deleting the account asks for its address first', async ({ page }) => {
    await page.goto('/profile/security')
    await page.getByRole('button', { name: 'Delete', exact: true }).click()
    const submit = page.getByRole('button', { name: 'Delete my account for good' })
    await expect(submit).toBeDisabled()
    await page.getByRole('textbox', { name: `Type ${accounts.user} to confirm` }).fill('someone@example.com')
    await expect(submit).toBeDisabled()
  })
})

// what follows changes an account for good: the one kept for it
test.describe('writing', () => {
  // one account for all of them: a language switched by one would rename the fields of another
  test.describe.configure({ mode: 'default' })

  test.beforeEach(async ({ page }) => {
    await login(page, 'preferences')
  })

  test('a field of the account is saved as soon as it is left', async ({ page }) => {
    await page.goto('/profile/account')
    const firstName = page.getByRole('textbox', { name: 'First name' })
    await firstName.fill('Prudence')
    await firstName.blur()
    // no toast for a field saved on the way out: the sidebar shows the name it was given
    await expect(page.getByRole('button', { name: 'Account menu' })).toContainText('Prudence')

    await page.reload()
    await expect(page.getByRole('textbox', { name: 'First name' })).toHaveValue('Prudence')
    await expect(page.getByRole('button', { name: 'Account menu' })).toContainText('Prudence')
  })

  test('the theme is applied at once and kept', async ({ page }) => {
    await page.goto('/profile/preferences')
    await page.getByRole('button', { name: 'Dark', exact: true }).click()
    await expect(page.locator('html')).toHaveClass(/dark/)

    await page.reload()
    await expect(page.locator('html')).toHaveClass(/dark/)
    await page.getByRole('button', { name: 'Light', exact: true }).click()
    await expect(page.locator('html')).not.toHaveClass(/dark/)
  })

  test('the language of the interface changes without a reload', async ({ page }) => {
    await page.goto('/profile/preferences')
    await page.getByRole('combobox', { name: 'Language' }).selectOption({ label: 'Français' })
    await expect(page.getByRole('heading', { name: 'Préférences', level: 1 })).toBeVisible()
    await expect(page.getByRole('link', { name: 'Tâches planifiées' })).toBeVisible()

    await page.getByRole('combobox', { name: 'Langue' }).selectOption({ label: 'English' })
    await expect(page.getByRole('heading', { name: 'Preferences', level: 1 })).toBeVisible()
  })

  test('the instructions for the assistant are saved', async ({ page }) => {
    await page.goto('/profile/assistant')
    const instructions = page.getByRole('textbox', { name: 'Instructions for Ada' })
    await instructions.fill('Keep answers under three sentences.')
    await instructions.blur()
    await expect.poll(async () => ((await (await page.request.get('/api/web/me')).json()) as { user: { instructions: string | null } }).user.instructions).toBe('Keep answers under three sentences.')

    await page.reload()
    await expect(page.getByRole('textbox', { name: 'Instructions for Ada' })).toHaveValue('Keep answers under three sentences.')
  })

  test('a capability of the assistant is switched off and back on', async ({ page }) => {
    await page.goto('/profile/assistant')
    const web = page.getByRole('checkbox', { name: 'Web requests' })
    await web.uncheck()
    await expect.poll(async () => ((await (await page.request.get('/api/web/me')).json()) as { user: { web_access: boolean } }).user.web_access).toBe(false)
    await page.reload()
    await expect(page.getByRole('checkbox', { name: 'Web requests' })).not.toBeChecked()
    await page.getByRole('checkbox', { name: 'Web requests' }).check()
  })

  test('the sessions of the account are listed, this one first', async ({ page }) => {
    await page.goto('/profile/security')
    await expect(page.getByRole('listitem').filter({ hasText: 'This session' })).toBeVisible()
    await expect(page.getByRole('button', { name: /Signed in/ }).first()).toBeVisible()
  })

  test('an authenticator app is set up from the profile, down to its QR code', async ({ page }) => {
    await page.goto('/profile/security')
    await page.getByRole('button', { name: 'Set up' }).click()
    await expect(page.getByRole('img', { name: 'QR code of the authenticator app secret' })).toBeVisible()
    await expect(page.getByText('Or type this key into the app:')).toBeVisible()
  })
})

test('a changed password is the one that signs in afterwards', async ({ page }) => {
  const fresh = 'Another-Password-24680'
  await login(page, 'delete')
  await page.goto('/profile/security')
  await page.getByRole('button', { name: 'Edit' }).first().click()
  await page.getByLabel('Current password').fill(PASSWORD)
  await page.getByLabel('New password', { exact: true }).fill(fresh)
  await page.getByLabel('Confirm password').fill(fresh)
  await page.getByRole('button', { name: 'Change password' }).click()
  await expect(page.getByText('Password updated.')).toBeVisible()

  await page.getByRole('button', { name: 'Account menu' }).click()
  await page.getByRole('menuitem', { name: 'Sign out' }).click()
  await page.getByLabel('Email').fill(accounts.delete)
  await page.getByLabel('Password').fill(fresh)
  await page.getByRole('button', { name: 'Sign in', exact: true }).click()
  await expect(page.getByRole('button', { name: 'Account menu' })).toContainText('Dan Delete')
})
