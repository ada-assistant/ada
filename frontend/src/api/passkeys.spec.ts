import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

const browser = vi.hoisted(() => ({ startAuthentication: vi.fn(), startRegistration: vi.fn() }))

vi.mock('@simplewebauthn/browser', () => ({ ...browser, WebAuthnError: class extends Error {} }))

import { authenticateWithPasskey, forgetPasskeySignIn, lastSignInUsedPasskey } from './passkeys'

const json = (body: unknown, status = 200) => new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } })

describe('passkey sign-in hint', () => {
  beforeEach(() => {
    localStorage.clear()
    browser.startAuthentication.mockReset().mockResolvedValue({ id: 'credential' })
  })
  afterEach(() => vi.unstubAllGlobals())

  it('is absent until a passkey sign-in succeeded', () => {
    expect(lastSignInUsedPasskey()).toBe(false)
  })

  it('is set once the server accepted the passkey, and can be forgotten', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => json({})))

    await authenticateWithPasskey(false)

    expect(lastSignInUsedPasskey()).toBe(true)
    forgetPasskeySignIn()
    expect(lastSignInUsedPasskey()).toBe(false)
  })

  it('is not set when the server refuses the passkey', async () => {
    vi.stubGlobal('fetch', vi.fn(async (url: string) => (url.startsWith('/api/web/login/passkey?') ? json({}, 401) : json({}))))

    await expect(authenticateWithPasskey(false)).rejects.toThrow()

    expect(lastSignInUsedPasskey()).toBe(false)
  })

  it('is absent when the storage is unavailable', () => {
    vi.spyOn(Storage.prototype, 'getItem').mockImplementation(() => {
      throw new DOMException('denied', 'SecurityError')
    })

    expect(lastSignInUsedPasskey()).toBe(false)
    vi.restoreAllMocks()
  })
})
