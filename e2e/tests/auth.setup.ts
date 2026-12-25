import { type Account, authFile } from '../support/data'
import { login, test as setup } from '../support/test'

// one sign-in per account, reused by every test that does not test signing in
const ACCOUNTS: Account[] = ['user', 'admin', 'empty']

for (const account of ACCOUNTS) {
  setup(`sign in as ${account}`, async ({ page }) => {
    await login(page, account)
    // the dialog offering a passkey would cover every page of a first visit
    await page.evaluate(() => localStorage.setItem('ada:passkey-prompt-dismissed', '1'))
    await page.context().storageState({ path: authFile(account) })
  })
}
