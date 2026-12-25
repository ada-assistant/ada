import { type Account, accounts, authFile, writer, WRITERS } from '../support/data'
import { signIn, test as setup } from '../support/test'

// one sign-in per account, reused by every test that does not test signing in
const ACCOUNTS: Account[] = ['user', 'admin', 'empty']

for (const account of ACCOUNTS) {
  setup(`sign in as ${account}`, async ({ page }) => {
    await signIn(page, accounts[account])
    await page.context().storageState({ path: authFile(account) })
  })
}

for (let n = 1; n <= WRITERS; n++) {
  setup(`sign in as writer ${n}`, async ({ page }) => {
    await signIn(page, writer(n))
    await page.context().storageState({ path: authFile(`writer${n}`) })
  })
}
