import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { api } from '@/api/client'
import { useAuthStore } from './auth'

vi.mock('@/api/client', () => ({
  api: { GET: vi.fn(), PATCH: vi.fn(), POST: vi.fn() },
  call: (request: Promise<unknown>) => request,
  ApiError: class extends Error {
    status = 0
  },
}))
vi.mock('@/composables/useTrans', () => ({ setLocale: vi.fn() }))

const me = (timezone: string | null) => ({ user: { id: 1, locale: 'en', timezone }, vapid_public_key: null })

describe('auth store timezone detection', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    vi.mocked(api.GET).mockReset()
    vi.mocked(api.PATCH).mockReset()
    vi.spyOn(Intl.DateTimeFormat.prototype, 'resolvedOptions').mockReturnValue({ timeZone: 'Europe/Paris' } as never)
  })

  it('proposes the device time zone once when the account has none', async () => {
    vi.mocked(api.GET).mockResolvedValue(me(null) as never)
    vi.mocked(api.PATCH).mockResolvedValue({ user: { timezone: 'Europe/Paris' } } as never)
    const auth = useAuthStore()

    await auth.load()
    await vi.waitFor(() => expect(auth.session?.user.timezone).toBe('Europe/Paris'))
    expect(api.PATCH).toHaveBeenCalledWith('/api/web/me/preferences', { body: { timezone: 'Europe/Paris' } })

    vi.mocked(api.GET).mockResolvedValue(me(null) as never)
    await auth.load()
    expect(api.PATCH).toHaveBeenCalledTimes(1)
  })

  it('leaves an existing time zone alone', async () => {
    vi.mocked(api.GET).mockResolvedValue(me('Asia/Tokyo') as never)
    const auth = useAuthStore()

    await auth.load()
    expect(api.PATCH).not.toHaveBeenCalled()
    expect(auth.session?.user.timezone).toBe('Asia/Tokyo')
  })

  it('ignores a failed proposal', async () => {
    vi.mocked(api.GET).mockResolvedValue(me(null) as never)
    vi.mocked(api.PATCH).mockRejectedValue(new Error('boom'))
    const auth = useAuthStore()

    await expect(auth.load()).resolves.toBe(true)
    await vi.waitFor(() => expect(api.PATCH).toHaveBeenCalled())
    expect(auth.session?.user.timezone).toBeNull()
  })
})

describe('auth store login', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    vi.mocked(api.GET).mockReset().mockResolvedValue(me('Europe/Paris') as never)
    vi.mocked(api.POST).mockReset()
  })

  it('loads the session once the password is enough', async () => {
    vi.mocked(api.POST).mockResolvedValue({ user: { id: 1 }, two_factor: false } as never)
    const auth = useAuthStore()

    await expect(auth.login('ada@example.com', 'secret', true)).resolves.toEqual({ status: 'ok' })
    expect(api.POST).toHaveBeenCalledWith('/api/web/login', { body: { username: 'ada@example.com', password: 'secret', _remember_me: true } })
    expect(auth.session?.user.id).toBe(1)
  })

  it('does not look for a session while the code of the authenticator app is owed', async () => {
    vi.mocked(api.POST).mockResolvedValueOnce({ user: null, two_factor: true } as never)
    const auth = useAuthStore()

    await expect(auth.login('ada@example.com', 'secret', false)).resolves.toEqual({ status: 'totp' })
    expect(api.GET).not.toHaveBeenCalled()

    vi.mocked(api.POST).mockResolvedValueOnce({ user: { id: 1 }, two_factor: false } as never)
    await expect(auth.verifyTotp('123456', false)).resolves.toEqual({ status: 'ok' })
    expect(api.POST).toHaveBeenLastCalledWith('/api/web/login/totp', { body: { code: '123456', _remember_me: false } })
    expect(auth.session?.user.id).toBe(1)
  })

  it('hands a refused attempt back as a message', async () => {
    const { ApiError } = await import('@/api/client')
    vi.mocked(api.POST).mockRejectedValue(Object.assign(new ApiError(401, {}), { status: 401, message: 'This code is not valid.' }))

    await expect(useAuthStore().verifyTotp('000000', false)).resolves.toEqual({ status: 'error', message: 'This code is not valid.' })
  })
})
