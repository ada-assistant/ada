import { request } from '@playwright/test'

const MAILBOX = 'http://mailer:8025/api/v1/messages'

// the stack was just started or reset: wait for the API, then empty the mailbox of the previous run
export default async function globalSetup(): Promise<void> {
  const api = await request.newContext({ baseURL: process.env.E2E_BASE_URL ?? 'https://localhost', ignoreHTTPSErrors: true })
  const deadline = Date.now() + 120_000
  for (;;) {
    const status = await api.get('/api/web/me').then((response) => response.status(), () => 0)
    // 401: the API answers and nobody is signed in
    if (status === 401 || status === 200) break
    if (Date.now() > deadline) throw new Error(`The application does not answer on /api/web/me (last status: ${status}). Is the e2e stack up? (make e2e-up)`)
    await new Promise((resolve) => setTimeout(resolve, 1000))
  }
  await api.delete(MAILBOX).catch(() => undefined)
  await api.dispose()
}
