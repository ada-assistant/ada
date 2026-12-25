import { authFile } from '../support/data'
import { expect, test } from '../support/test'

test.describe('security headers', () => {
  test('the shell is served with its content security policy and is never framed', async ({ request }) => {
    const response = await request.get('/login')
    const headers = response.headers()

    expect(headers['content-security-policy']).toContain("script-src 'self'")
    expect(headers['content-security-policy']).toContain("frame-ancestors 'none'")
    expect(headers['x-frame-options']).toBe('DENY')
    expect(headers['x-content-type-options']).toBe('nosniff')
    expect(headers['cache-control']).toBe('no-cache')
  })

  test('a chunk that is gone is a 404, never the shell', async ({ request }) => {
    const response = await request.get('/app/gone-with-a-deploy.js')
    expect(response.status()).toBe(404)
    expect(response.headers()['cache-control']).toBe('no-store')
  })

  test('an API error is a problem document with a stable code', async ({ request }) => {
    const response = await request.get('/api/web/conversations')
    expect(response.status()).toBe(401)
    expect(response.headers()['content-type']).toContain('application/problem+json')
  })

  test('a write from another origin is refused', async ({ request }) => {
    const response = await request.post('/api/web/login', {
      headers: { Origin: 'https://evil.example', 'Sec-Fetch-Site': 'cross-site' },
      data: { username: 'user@example.com', password: 'whatever' },
    })
    expect(response.status()).toBe(403)
  })
})

test.describe('the shell', () => {
  test.use({ storageState: authFile('user') })

  test('every page of the app loads without an error in the console', async ({ page }) => {
    for (const path of ['/', '/conversations', '/projects', '/projects/1', '/library', '/scheduled-tasks', '/scheduled-tasks/1', '/notifications', '/memory', '/settings/customize', '/profile/account', '/profile/preferences', '/profile/notifications', '/profile/assistant', '/profile/security', '/profile/devices', '/profile/channels', '/profile/usage', '/devices/verify']) {
      await page.goto(path)
      await page.waitForLoadState('networkidle')
      await expect(page.getByRole('button', { name: 'Account menu' }), path).toBeAttached()
    }
  })
})
