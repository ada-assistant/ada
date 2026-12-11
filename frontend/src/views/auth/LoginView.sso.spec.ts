import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import { setLocale } from '@/composables/useTrans'
import en from '@/locales/en.json'
import LoginView from './LoginView.vue'

vi.mock('@/api/passkeys', () => ({
  authenticateWithPasskey: vi.fn(async () => {
    throw new DOMException('abandoned', 'NotAllowedError')
  }),
  forgetPasskeySignIn: vi.fn(),
  isCeremonyAborted: () => true,
  lastSignInUsedPasskey: () => false,
}))

let providers: { id: string; label: string; icon: string }[]
let providersStatus: number
let assigned: string[]

async function render(url = '/login') {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/login', name: 'login', component: LoginView },
      { path: '/reset', name: 'reset-request', component: { template: '<i />' } },
      { path: '/', name: 'new', component: { template: '<i />' } },
    ],
  })
  await router.push(url)
  const w = mount(LoginView, { global: { plugins: [router], stubs: { ThemeToggle: true, Icon: true } }, attachTo: document.body })
  await flushPromises()
  return { w, router }
}

const label = (name: string) => en[name as keyof typeof en] as string
const submit = (provider: string) => label('login.sso.submit').replace('{provider}', provider)

describe('LoginView single sign-on', () => {
  beforeAll(() => setLocale('en'))

  beforeEach(() => {
    providers = []
    providersStatus = 200
    assigned = []
    setActivePinia(createPinia())
    vi.stubGlobal('location', { assign: (url: string) => assigned.push(url) })
    vi.stubGlobal(
      'fetch',
      vi.fn(async (input: RequestInfo | URL) => {
        const request = input instanceof Request ? input : new Request(String(input))
        const response =
          providersStatus === 200
            ? new Response(JSON.stringify({ providers }), { status: 200, headers: { 'Content-Type': 'application/json' } })
            : new Response(JSON.stringify({ code: 'boom' }), { status: providersStatus, headers: { 'Content-Type': 'application/problem+json' } })
        Object.defineProperty(response, 'url', { value: request.url })
        return response
      }),
    )
  })
  afterEach(() => {
    vi.unstubAllGlobals()
    document.body.innerHTML = ''
  })

  it('shows a button per provider the server lists', async () => {
    providers = [{ id: 'authelia', label: 'Authelia', icon: 'lucide:shield-check' }]
    const { w } = await render()

    expect(w.findAll('button').filter((b) => b.text().includes(submit('Authelia')))).toHaveLength(1)
  })

  it('shows none when there is no provider, and when the list cannot be read', async () => {
    const { w } = await render()
    expect(w.findAll('button')).toHaveLength(2)

    providersStatus = 500
    const failed = await render()
    expect(failed.w.findAll('button')).toHaveLength(2)
    expect(failed.w.find('form').exists()).toBe(true)
  })

  it('leaves for the provider with where to land, whether to remember and whether it is a re-authentication', async () => {
    providers = [{ id: 'authelia', label: 'Authelia', icon: 'lucide:shield-check' }]
    const { w } = await render('/login?redirect=%2Fprofile%23security&reauth=1')
    await w.find('#rememberMe').setValue(true)

    await w.findAll('button').find((b) => b.text().includes(submit('Authelia')))!.trigger('click')

    expect(assigned).toEqual(['/api/web/login/sso/authelia?redirect=%2Fprofile%23security&remember=1&reauth=1'])
  })

  it('goes with no query at all when there is nothing to carry', async () => {
    providers = [{ id: 'authelia', label: 'Authelia', icon: 'lucide:shield-check' }]
    const { w } = await render()

    await w.findAll('button').find((b) => b.text().includes(submit('Authelia')))!.trigger('click')

    expect(assigned).toEqual(['/api/web/login/sso/authelia'])
  })

  it('does not carry a redirect to another site', async () => {
    providers = [{ id: 'authelia', label: 'Authelia', icon: 'lucide:shield-check' }]
    const { w } = await render('/login?redirect=https%3A%2F%2Fevil.test')

    await w.findAll('button').find((b) => b.text().includes(submit('Authelia')))!.trigger('click')

    expect(assigned).toEqual(['/api/web/login/sso/authelia'])
  })

  it('explains a failed sign-in once and keeps what the person was doing in the address', async () => {
    const { w, router } = await render('/login?sso_error=sso_unknown_account&redirect=%2Fprofile&reauth=1')

    expect(w.find('[role="alert"]').text()).toBe(label('login.sso.error.sso_unknown_account'))
    expect(router.currentRoute.value.query).toEqual({ redirect: '/profile', reauth: '1' })
  })

  it('turns an unknown error code into a generic failure', async () => {
    const { w } = await render('/login?sso_error=whatever')

    expect(w.find('[role="alert"]').text()).toBe(label('login.sso.error.sso_failed'))
  })
})
