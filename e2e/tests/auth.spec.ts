import { accounts, authFile, PASSWORD, TOTP_SECRET } from '../support/data'
import { lastMail, linkIn } from '../support/mailbox'
import { expect, login, test } from '../support/test'
import { totp } from '../support/totp'

test.describe('signed out', () => {
  test('a page asked for while signed out comes back after the sign-in', async ({ page }) => {
    await page.goto('/projects')
    await expect(page).toHaveURL('/login?redirect=/projects')

    await page.getByLabel('Email').fill(accounts.user)
    await page.getByLabel('Password').fill(PASSWORD)
    await page.getByRole('button', { name: 'Sign in', exact: true }).click()

    await expect(page).toHaveURL('/projects')
    await expect(page.getByRole('heading', { name: 'Projects' })).toBeVisible()
  })

  test('a wrong password is refused and says so', async ({ page }) => {
    await page.goto('/login')
    await page.getByLabel('Email').fill(accounts.user)
    await page.getByLabel('Password').fill('not-the-password')
    await page.getByRole('button', { name: 'Sign in', exact: true }).click()

    await expect(page.getByRole('alert')).toBeVisible()
    await expect(page).toHaveURL('/login')
  })

  test('a blocked account cannot sign in', async ({ page }) => {
    await page.goto('/login')
    await page.getByLabel('Email').fill(accounts.blocked)
    await page.getByLabel('Password').fill(PASSWORD)
    await page.getByRole('button', { name: 'Sign in', exact: true }).click()

    await expect(page.getByRole('alert')).toBeVisible()
    await expect(page).toHaveURL('/login')
  })

  test('a redirect to another site is ignored', async ({ page }) => {
    await login(page, 'user', { redirect: 'https://example.org/phish' })
    await expect(page).toHaveURL('/')
  })

  test('an account with an authenticator app is asked for its code', async ({ page }) => {
    await page.goto('/login')
    await page.getByLabel('Email').fill(accounts.totp)
    await page.getByLabel('Password').fill(PASSWORD)
    await page.getByRole('button', { name: 'Sign in', exact: true }).click()

    const code = page.getByLabel('Code')
    await code.fill('000000')
    await page.getByRole('button', { name: 'Verify' }).click()
    await expect(page.getByRole('alert')).toBeVisible()

    await code.fill(totp(TOTP_SECRET))
    await page.getByRole('button', { name: 'Verify' }).click()
    await expect(page).toHaveURL('/')
    await expect(page.getByRole('button', { name: 'Account menu' })).toContainText('Tom Totp')
  })

  test('a forgotten password is reset through the link sent by e-mail', async ({ page }) => {
    const fresh = 'A-new-Password-98765'
    await page.goto('/login')
    await page.getByRole('link', { name: 'Forgot password?' }).click()
    await expect(page.getByRole('heading', { name: 'Forgot password' })).toBeVisible()
    await page.getByLabel('Email address').fill(accounts.password)
    await page.getByRole('button', { name: 'Send link' }).click()
    await expect(page.getByRole('heading', { name: 'Check your email' })).toBeVisible()

    const mail = await lastMail(accounts.password)
    await page.goto(linkIn(mail.text, /\/reset-password\/reset\//))
    await page.getByLabel('New password').fill(fresh)
    await page.getByLabel('Confirm password').fill(fresh)
    await page.getByRole('button', { name: 'Save password' }).click()

    await expect(page).toHaveURL(/\/login/)
    await page.getByLabel('Email').fill(accounts.password)
    await page.getByLabel('Password').fill(fresh)
    await page.getByRole('button', { name: 'Sign in', exact: true }).click()
    await expect(page.getByRole('button', { name: 'Account menu' })).toContainText('Paul Password')
  })

  test('asking a reset for an unknown address answers the same', async ({ page }) => {
    await page.goto('/reset-password')
    await page.getByLabel('Email address').fill('nobody@example.com')
    await page.getByRole('button', { name: 'Send link' }).click()
    await expect(page.getByRole('heading', { name: 'Check your email' })).toBeVisible()
  })
})

test.describe('signed in', () => {
  test.use({ storageState: authFile('user') })

  test('the login page sends a signed-in user home', async ({ page }) => {
    await page.goto('/login')
    await expect(page).toHaveURL('/')
  })

  test('the administration is closed to an ordinary account', async ({ page }) => {
    await page.goto('/admin/users')
    await expect(page).toHaveURL('/')
    await page.getByRole('button', { name: 'Account menu' }).click()
    await expect(page.getByRole('menuitem', { name: 'My profile' })).toBeVisible()
    await expect(page.getByRole('menuitem', { name: 'Administration' })).toHaveCount(0)
  })
})

test('a first sign-in offers a passkey, and the offer can be declined for good', async ({ page }) => {
  await page.goto('/login')
  await page.getByLabel('Email').fill(accounts.managed)
  await page.getByLabel('Password').fill(PASSWORD)
  await page.getByRole('button', { name: 'Sign in', exact: true }).click()

  const prompt = page.getByRole('dialog').filter({ hasText: 'Set up a passkey' })
  await expect(prompt).toBeVisible()
  await prompt.getByRole('button', { name: "Don't ask again" }).click()
  await expect(prompt).toBeHidden()

  await page.reload()
  await expect(page.getByRole('button', { name: 'Account menu' })).toBeVisible()
  await expect(prompt).toBeHidden()
})

test('signing out closes the session', async ({ page }) => {
  await login(page, 'empty')
  await page.getByRole('button', { name: 'Account menu' }).click()
  await page.getByRole('menuitem', { name: 'Sign out' }).click()
  await expect(page).toHaveURL(/\/login/)

  await page.goto('/conversations')
  await expect(page).toHaveURL('/login?redirect=/conversations')
})
