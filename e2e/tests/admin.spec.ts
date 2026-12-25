import { accounts, PASSWORD } from '../support/data'
import { lastMail } from '../support/mailbox'
import { expect, login, test } from '../support/test'

// one configuration for the whole instance, saved with its revision: two tests writing it at once would conflict
test.describe.configure({ mode: 'default' })

// a change in the administration asks for a recent sign-in: each test signs in itself
test.beforeEach(async ({ page }) => {
  await login(page, 'admin')
})

const user = (page: import('@playwright/test').Page, email: string) => page.getByRole('link', { name: new RegExp(email.replace('.', '\\.')) })

test('the accounts are listed, filtered and searched', async ({ page }) => {
  await page.goto('/admin/users')
  await expect(user(page, accounts.user)).toBeVisible()

  await page.getByRole('tab', { name: 'Blocked' }).click()
  await expect(user(page, accounts.blocked)).toBeVisible()
  await expect(user(page, accounts.user)).toHaveCount(0)

  await page.getByRole('tab', { name: 'Administrators' }).click()
  await expect(user(page, accounts.admin)).toBeVisible()
  await expect(user(page, accounts.blocked)).toHaveCount(0)

  await page.getByRole('tab', { name: 'All' }).click()
  await page.getByRole('button', { name: 'Search a user…' }).click()
  await page.getByRole('searchbox').fill('totp')
  await expect(user(page, accounts.totp)).toBeVisible()
  await expect(user(page, accounts.user)).toHaveCount(0)
})

test('an account is created and its owner receives a welcome e-mail', async ({ page }) => {
  await page.goto('/admin/users/new')
  await page.getByRole('textbox', { name: 'Email address' }).fill('newcomer@example.com')
  await page.getByRole('textbox', { name: 'First name' }).fill('Nora')
  await page.getByRole('textbox', { name: 'Last name' }).fill('Newcomer')
  await page.getByRole('button', { name: 'Create the account' }).click()

  await expect(page.getByText('Account created: the welcome e-mail is on its way.')).toBeVisible()
  await page.goto('/admin/users')
  await expect(user(page, 'newcomer@example.com')).toBeVisible()
  expect((await lastMail('newcomer@example.com')).text).toContain('/reset-password/reset/')
})

test('an address already in use is refused on its field', async ({ page }) => {
  await page.goto('/admin/users/new')
  await page.getByRole('textbox', { name: 'Email address' }).fill(accounts.user)
  await page.getByRole('button', { name: 'Create the account' }).click()

  await expect(page).toHaveURL('/admin/users/new')
  await expect(page.getByRole('textbox', { name: 'Email address' })).toHaveAttribute('aria-invalid', 'true')
})

test('an account is blocked, cannot sign in, then is unblocked', async ({ page, browser }) => {
  await page.goto('/admin/users')
  await user(page, accounts.managed).click()
  await page.getByRole('button', { name: 'Block', exact: true }).click()
  const confirmation = page.getByRole('dialog').filter({ hasText: 'Block this account?' })
  // the button says what it does: nothing is deleted here
  await confirmation.getByRole('button', { name: 'Block', exact: true }).click()
  await expect(page.getByText('Account blocked.')).toBeVisible()

  const outside = await browser.newContext({ ignoreHTTPSErrors: true, baseURL: 'https://localhost' })
  const visitor = await outside.newPage()
  await visitor.goto('/login')
  await visitor.getByLabel('Email').fill(accounts.managed)
  await visitor.getByLabel('Password').fill(PASSWORD)
  await visitor.getByRole('button', { name: 'Sign in', exact: true }).click()
  await expect(visitor.getByRole('alert')).toBeVisible()
  await outside.close()

  await page.getByRole('button', { name: 'Unblock' }).click()
  await expect(page.getByText('Account unblocked.')).toBeVisible()
})

test('the quotas of an account are changed', async ({ page }) => {
  await page.goto('/admin/users')
  await user(page, accounts.managed).click()
  await page.getByRole('spinbutton', { name: 'Input tokens' }).fill('7000000')
  await page.getByRole('button', { name: 'Save' }).click()
  await expect(page.getByText('Account saved.')).toBeVisible()

  await page.reload()
  await expect(page.getByRole('spinbutton', { name: 'Input tokens' })).toHaveValue('7000000')
})

test('the last administrator cannot take the role away from themselves', async ({ page }) => {
  await page.goto('/admin/users')
  await user(page, accounts.admin).click()
  await expect(page.getByRole('checkbox', { name: 'Administrator' })).toBeDisabled()
  await expect(page.getByText('You cannot take the role away from yourself.')).toBeVisible()
})

test('a provider is tested from its row', async ({ page }) => {
  await page.goto('/admin/platforms')
  await page.getByRole('button', { name: 'Test' }).click()
  await expect(page.getByText(/3 models/)).toBeVisible()
})

test('a provider is added with its key, which is never shown again, then removed', async ({ page }) => {
  await page.goto('/admin/platforms')
  await page.getByRole('button', { name: 'Add a provider' }).click()
  await page.getByRole('textbox', { name: 'Name' }).fill('e2e-extra')
  await page.getByRole('combobox', { name: 'Type' }).selectOption({ label: 'Other (OpenAI-compatible)' })
  await page.getByRole('textbox', { name: 'Address' }).fill('http://llm-mock:8080')
  await page.getByLabel('API key').fill('sk-e2e-not-a-real-key')
  await page.getByRole('button', { name: 'Save' }).click()

  const row = page.getByRole('listitem').filter({ hasText: 'e2e-extra' })
  await expect(row).toBeVisible()
  await row.getByRole('button', { name: 'Edit' }).click()
  await expect(page.getByLabel('API key')).toHaveValue('')
  await expect(page.getByLabel('API key')).toHaveAttribute('placeholder', 'Saved — type a new one to replace it')
  await expect(page.locator('body')).not.toContainText('sk-e2e-not-a-real-key')
  await page.getByRole('button', { name: 'Cancel' }).click()

  await row.getByRole('button', { name: 'Delete' }).click()
  await page.getByRole('dialog').getByRole('button', { name: 'Delete' }).click()
  await expect(page.getByRole('listitem').filter({ hasText: 'e2e-extra' })).toHaveCount(0)
})

test('a tier is added to the model picker and offered in the composer, then removed', async ({ page }) => {
  await page.goto('/admin/tiers')
  await page.getByRole('button', { name: 'Add a tier' }).click()
  await page.getByRole('textbox', { name: 'Name' }).fill('e2e-tier')
  await page.getByRole('textbox', { name: 'Label' }).fill('E2E tier')
  await page.getByRole('combobox', { name: 'Model' }).selectOption('small')
  await page.getByRole('button', { name: 'Save' }).click()
  await expect(page.getByRole('listitem').filter({ hasText: 'e2e-tier' })).toBeVisible()

  await page.goto('/')
  await page.getByRole('button', { name: 'Model and reasoning' }).click()
  await expect(page.getByRole('menuitem', { name: /E2E tier/ })).toBeVisible()
  await page.keyboard.press('Escape')

  await page.goto('/admin/tiers')
  await page.getByRole('listitem').filter({ hasText: 'e2e-tier' }).getByRole('button', { name: 'Delete' }).click()
  await page.getByRole('dialog').getByRole('button', { name: 'Delete' }).click()
  await expect(page.getByRole('listitem').filter({ hasText: 'e2e-tier' })).toHaveCount(0)
})

test('a number of the advanced settings is changed and kept', async ({ page }) => {
  await page.goto('/admin/advanced')
  const rounds = page.getByRole('spinbutton', { name: 'Tool rounds per turn' })
  await rounds.fill('12')
  await page.getByRole('button', { name: 'Save' }).first().click()

  await page.reload()
  await expect(page.getByRole('spinbutton', { name: 'Tool rounds per turn' })).toHaveValue('12')
  await page.getByRole('spinbutton', { name: 'Tool rounds per turn' }).fill('')
  await page.getByRole('button', { name: 'Save' }).first().click()
})

test('the audit journal records the sign-ins and is filtered by category', async ({ page }) => {
  await page.goto('/admin/audit')
  await expect(page.getByRole('button', { name: /Signed in .* admin@example\.com/ }).first()).toBeVisible()

  await page.getByRole('combobox', { name: 'Category' }).selectOption({ label: 'Password' })
  await expect(page.getByRole('button', { name: /Signed in/ })).toHaveCount(0)
})

test('the usage is grouped by account, model or tier', async ({ page }) => {
  await page.goto('/admin/usage')
  await expect(page.getByRole('link', { name: accounts.user })).toBeVisible()

  await page.getByRole('combobox', { name: 'Group by' }).selectOption({ label: 'Model' })
  await expect(page.getByText('mock-small')).toBeVisible()
  await expect(page.getByText('mock-large')).toBeVisible()
})

test('the status page reports the workers and the queues', async ({ page }) => {
  await page.goto('/admin/status')
  await expect(page.getByRole('listitem').filter({ hasText: 'Database' }).first()).toContainText('OK')
  await expect(page.getByRole('listitem').filter({ hasText: 'Worker for “chat”' })).toContainText('OK')
})

test('a model is tried from the diagnostics', async ({ page }) => {
  await page.goto('/admin/diagnostics')
  await page.getByRole('listitem').filter({ hasText: 'Model “small”' }).getByRole('button', { name: 'Try' }).click()
  await expect(page.getByText(/It worked \(\d+ ms\)\./)).toBeVisible({ timeout: 30_000 })
})
