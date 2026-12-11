import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import LoginView from './LoginView.vue'

vi.mock('@/api/passkeys', () => ({
  // the conditional prompt of the autofill never resolves in a test
  authenticateWithPasskey: vi.fn(() => Promise.reject(new DOMException('aborted', 'AbortError'))),
  isCeremonyAborted: () => true,
}))

const user = { id: 1, email: 'ada@example.com', locale: 'en', timezone: 'Europe/Paris' }
let answers: Record<string, () => Response>
const calls: { url: string; body: unknown }[] = []

const json = (body: unknown, status = 200) => new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } })

async function render(path = '/login') {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/login', name: 'login', component: LoginView },
      { path: '/', name: 'new', component: { template: '<i />' } },
      { path: '/profile', name: 'profile', component: { template: '<i />' } },
      { path: '/reset', name: 'reset-request', component: { template: '<i />' } },
    ],
  })
  await router.push(path)
  const wrapper = mount(LoginView, { global: { plugins: [router], stubs: { Icon: true, ThemeToggle: true, AdaLogo: true } } })
  await flushPromises()
  return { wrapper, router }
}

async function signIn(wrapper: Awaited<ReturnType<typeof render>>['wrapper'], remember = false): Promise<void> {
  await wrapper.find('#inputEmail').setValue('ada@example.com')
  await wrapper.find('#inputPassword').setValue('secret')
  if (remember) await wrapper.find('#rememberMe').setValue(true)
  await wrapper.find('form').trigger('submit')
  await flushPromises()
}

describe('LoginView', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    calls.length = 0
    answers = {
      '/api/web/login': () => json({ user, two_factor: false }),
      '/api/web/login/sso': () => json({ providers: [] }),
      '/api/web/login/totp': () => json({ user, two_factor: false }),
      '/api/web/me': () => json({ user, vapid_public_key: null }),
    }
    vi.stubGlobal(
      'fetch',
      vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
        const request = input instanceof Request ? input : new Request(String(input), init)
        const url = new URL(request.url).pathname
        calls.push({ url, body: request.method === 'GET' ? null : await request.clone().json() })
        const response = (answers[url] ?? (() => json({})))()
        Object.defineProperty(response, 'url', { value: request.url })
        return response
      }),
    )
  })
  afterEach(() => vi.unstubAllGlobals())

  it('signs in with a password and follows the redirect', async () => {
    const { wrapper, router } = await render('/login?redirect=/profile')

    await signIn(wrapper)

    expect(calls.find((call) => call.url === '/api/web/login')).toEqual({ url: '/api/web/login', body: { username: 'ada@example.com', password: 'secret', _remember_me: false } })
    // loading the session imports the locale catalogue: more than one flush on a cold worker
    await vi.waitFor(() => expect(router.currentRoute.value.name).toBe('profile'))
  })

  it('shows the error of a refused password', async () => {
    answers['/api/web/login'] = () => json({ error: 'Invalid credentials.' }, 401)
    const { wrapper, router } = await render()

    await signIn(wrapper)

    expect(wrapper.find('[role="alert"]').text()).toBe('Invalid credentials.')
    expect(router.currentRoute.value.name).toBe('login')
  })

  it('asks for the code of the authenticator app after the password, then signs in', async () => {
    answers['/api/web/login'] = () => json({ user: null, two_factor: true })
    const { wrapper, router } = await render()

    await signIn(wrapper, true)

    expect(router.currentRoute.value.name).toBe('login')
    expect(wrapper.find('#inputPassword').exists()).toBe(false)
    expect(calls.some((call) => call.url === '/api/web/me')).toBe(false)
    const input = wrapper.find('#inputTotp')
    expect(input.attributes('autocomplete')).toBe('one-time-code')
    expect(input.attributes('inputmode')).toBe('numeric')

    await input.setValue('123456')
    await wrapper.find('[data-totp]').trigger('submit')
    await flushPromises()

    expect(calls.find((call) => call.url === '/api/web/login/totp')?.body).toEqual({ code: '123456', _remember_me: true })
    await vi.waitFor(() => expect(router.currentRoute.value.name).toBe('new'))
  })

  it('keeps the code step open on a wrong code and takes a recovery code instead', async () => {
    answers['/api/web/login'] = () => json({ user: null, two_factor: true })
    answers['/api/web/login/totp'] = () => json({ error: 'This code is not valid.' }, 401)
    const { wrapper, router } = await render()
    await signIn(wrapper)

    await wrapper.find('#inputTotp').setValue('000000')
    await wrapper.find('[data-totp]').trigger('submit')
    await flushPromises()

    expect(wrapper.find('[role="alert"]').text()).toBe('This code is not valid.')
    expect(router.currentRoute.value.name).toBe('login')

    await wrapper.find('[data-totp-switch]').trigger('click')
    expect(wrapper.find('#inputTotp').attributes('inputmode')).toBe('text')
    expect((wrapper.find('#inputTotp').element as HTMLInputElement).value).toBe('')
    expect(wrapper.find('label[for="inputTotp"]').text()).toBe('Recovery code')
  })

  it('goes back to the password form', async () => {
    answers['/api/web/login'] = () => json({ user: null, two_factor: true })
    const { wrapper } = await render()
    await signIn(wrapper)

    await wrapper.find('[data-totp-back]').trigger('click')

    expect(wrapper.find('#inputTotp').exists()).toBe(false)
    expect((wrapper.find('#inputPassword').element as HTMLInputElement).value).toBe('')
  })
})
