import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import { useAuthStore } from '@/stores/auth'
import { answerReauth, confirmIdentity, reauthState } from '@/lib/reauth'
import ReauthDialog from './ReauthDialog.vue'

const passkeys = vi.hoisted(() => ({ authenticateWithPasskey: vi.fn() }))
vi.mock('@/api/passkeys', () => ({ ...passkeys, isCeremonyAborted: (e: unknown) => e === 'aborted' }))

const user = { id: 1, email: 'ada@example.com', locale: 'en', timezone: 'Europe/Paris' }
const json = (body: unknown, status = 200) => new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } })
let answers: Record<string, () => Response>
const calls: { url: string; headers: Headers; body: unknown }[] = []

async function render(methods: { password: boolean; passkey: boolean; sso: { id: string; label: string; icon: string }[] }) {
  const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/profile', component: { template: '<i />' } }] })
  await router.push('/profile?tab=1')
  const auth = useAuthStore()
  auth.session = { user, sign_in_methods: methods } as never
  const wrapper = mount(ReauthDialog, { global: { plugins: [router], stubs: { Icon: true } } })
  const answer = confirmIdentity()
  await flushPromises()
  return { wrapper, answer }
}

describe('ReauthDialog', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    HTMLDialogElement.prototype.showModal = vi.fn()
    HTMLDialogElement.prototype.close = vi.fn()
    passkeys.authenticateWithPasskey.mockReset()
    calls.length = 0
    answers = {
      '/api/web/login': () => json({ user, two_factor: false }),
      '/api/web/login/totp': () => json({ user, two_factor: false }),
      '/api/web/me': () => json({ user, sign_in_methods: { password: true, passkey: false, sso: [] }, vapid_public_key: null }),
    }
    vi.stubGlobal(
      'fetch',
      vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
        const request = input instanceof Request ? input : new Request(String(input), init)
        calls.push({ url: new URL(request.url).pathname, headers: request.headers, body: request.method === 'GET' ? null : await request.clone().json() })
        const response = (answers[new URL(request.url).pathname] ?? (() => json({})))()
        Object.defineProperty(response, 'url', { value: request.url })
        return response
      }),
    )
  })
  afterEach(() => {
    answerReauth(false)
    vi.unstubAllGlobals()
  })

  it('confirms with the password, as the signed-in account and without touching remember-me', async () => {
    const { wrapper, answer } = await render({ password: true, passkey: false, sso: [] })

    expect(wrapper.find('[data-reauth-email]').text()).toBe('ada@example.com')
    await wrapper.find('#reauthPassword').setValue('secret')
    await wrapper.find('form').trigger('submit')
    await flushPromises()

    const login = calls.find((c) => c.url === '/api/web/login')!
    expect(login.headers.get('X-Ada-Reauth')).toBe('1')
    expect(login.body).toEqual({ username: 'ada@example.com', password: 'secret', _remember_me: false })
    expect(await answer).toBe(true)
    expect(reauthState.open).toBe(false)
  })

  it('shows the 401 in the dialog and stays open', async () => {
    answers['/api/web/login'] = () => json({ error: 'Invalid credentials.' }, 401)
    const { wrapper } = await render({ password: true, passkey: false, sso: [] })

    await wrapper.find('#reauthPassword').setValue('nope')
    await wrapper.find('form').trigger('submit')
    await flushPromises()

    expect(wrapper.find('[role=alert]').text()).toBe('Invalid credentials.')
    expect(reauthState.open).toBe(true)
  })

  it('asks for the code of the authenticator app after the password', async () => {
    answers['/api/web/login'] = () => json({ user: null, two_factor: true })
    const { wrapper, answer } = await render({ password: true, passkey: false, sso: [] })

    await wrapper.find('#reauthPassword').setValue('secret')
    await wrapper.find('form').trigger('submit')
    await flushPromises()
    expect(wrapper.find('[data-totp]').exists()).toBe(true)

    await wrapper.find('#inputTotp').setValue('123456')
    await wrapper.find('[data-totp]').trigger('submit')
    await flushPromises()

    const totp = calls.find((c) => c.url === '/api/web/login/totp')!
    expect(totp.headers.get('X-Ada-Reauth')).toBe('1')
    expect(await answer).toBe(true)
  })

  it('goes back from the code step to the password', async () => {
    answers['/api/web/login'] = () => json({ user: null, two_factor: true })
    const { wrapper } = await render({ password: true, passkey: false, sso: [] })
    await wrapper.find('#reauthPassword').setValue('secret')
    await wrapper.find('form').trigger('submit')
    await flushPromises()

    await wrapper.find('[data-totp-back]').trigger('click')

    expect(wrapper.find('#reauthPassword').exists()).toBe(true)
  })

  it('offers only what the account has', async () => {
    const { wrapper } = await render({ password: false, passkey: true, sso: [] })

    expect(wrapper.find('#reauthPassword').exists()).toBe(false)
    expect(wrapper.find('[data-reauth-passkey]').exists()).toBe(true)
  })

  it('confirms with a passkey of this account', async () => {
    passkeys.authenticateWithPasskey.mockResolvedValue(undefined)
    const { wrapper, answer } = await render({ password: true, passkey: true, sso: [] })

    await wrapper.find('[data-reauth-passkey]').trigger('click')
    await flushPromises()

    expect(passkeys.authenticateWithPasskey).toHaveBeenCalledWith(false, { username: 'ada@example.com' })
    expect(await answer).toBe(true)
  })

  it('says nothing when the passkey ceremony is abandoned', async () => {
    passkeys.authenticateWithPasskey.mockRejectedValue('aborted')
    const { wrapper } = await render({ password: true, passkey: true, sso: [] })

    await wrapper.find('[data-reauth-passkey]').trigger('click')
    await flushPromises()

    expect(wrapper.find('[role=alert]').exists()).toBe(false)
    expect(reauthState.open).toBe(true)
  })

  it('sends an SSO account to its provider and comes back to the current page', async () => {
    const assign = vi.fn()
    vi.stubGlobal('location', { assign })
    const { wrapper } = await render({ password: false, passkey: false, sso: [{ id: 'corp', label: 'Corp', icon: 'lucide:key' }] })

    expect(wrapper.find('form').exists()).toBe(false)
    const buttons = wrapper.findAll('button').filter((b) => b.text().includes('Corp'))
    await buttons[0]!.trigger('click')

    expect(assign).toHaveBeenCalledWith('/api/web/login/sso/corp?reauth=1&redirect=%2Fprofile%3Ftab%3D1')
  })

  it('answers false when closed', async () => {
    const { wrapper, answer } = await render({ password: true, passkey: false, sso: [] })

    await wrapper.find('[data-reauth-cancel]').trigger('click')

    expect(await answer).toBe(false)
  })
})
