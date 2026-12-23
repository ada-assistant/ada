import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import { router as appRouter, routes } from '@/router'
import { useAuthStore } from '@/stores/auth'

const account = (id: number, email: string, extra: Record<string, unknown> = {}) => ({
  id,
  email,
  first_name: null,
  last_name: null,
  name: email,
  is_admin: false,
  is_blocked: false,
  created_at: '2026-12-01T10:00:00Z',
  last_seen_at: null,
  input_quota: 5000000,
  output_quota: 1000000,
  input_used: 0,
  output_used: 0,
  sign_in: { has_password: true, passkeys: 0, totp: true, sso: [] },
  ...extra,
})

const users = [account(1, 'boss@example.com', { is_admin: true, name: 'The Boss' }), account(2, 'user@example.com'), account(3, 'gone@example.com', { is_blocked: true })]

let calls: Array<{ method: string; path: string; body: unknown }>

function stubFetch(): void {
  vi.stubGlobal(
    'fetch',
    vi.fn(async (input: RequestInfo | URL) => {
      const request = input instanceof Request ? input : new Request(String(input))
      const path = new URL(request.url).pathname
      const body = request.method === 'GET' ? null : await request.clone().json().catch(() => null)
      calls.push({ method: request.method, path, body })
      let status = 200
      let payload: unknown = {}
      if (path === '/api/web/admin/users' && request.method === 'POST') {
        status = 201
        payload = { user: account(9, 'new@example.com'), email_sent: true }
      } else if (path === '/api/web/admin/usage') payload = { rows: [], currency: 'EUR', total: {}, from: '2026-07-01', to: '2026-12-23' }
      else if (path === '/api/web/admin/users') payload = { users, quota_resets_at: '2027-01-01T00:00:00Z' }
      else if (/^\/api\/web\/admin\/users\/\d+/.test(path)) payload = request.method === 'DELETE' && !path.endsWith('/totp') ? {} : account(2, 'user@example.com', { is_blocked: path.endsWith('/block') })
      const response = new Response(status === 204 ? null : JSON.stringify(payload), { status, headers: { 'Content-Type': 'application/json' } })
      Object.defineProperty(response, 'url', { value: request.url })
      return response
    }),
  )
}

// the real administration routes, under a stand-in home
async function setup(path: string) {
  vi.stubGlobal('matchMedia', (query: string) => ({ matches: query.includes('1200px'), addEventListener: vi.fn(), removeEventListener: vi.fn() }))
  const admin = routes.filter((r) => r.path.startsWith('/admin'))
  const router = createRouter({ history: createMemoryHistory(), routes: [...admin, { path: '/', name: 'new', component: { template: '<i />' } }] })
  await router.push(path)
  await router.isReady()
  const wrapper = mount({ template: '<RouterView />' }, { global: { plugins: [router], stubs: { PageHeader: true } }, attachTo: document.body })
  await flushPromises()
  return { wrapper, router }
}

describe('administration: users', () => {
  beforeEach(() => {
    calls = []
    setActivePinia(createPinia())
    const auth = useAuthStore()
    auth.session = { user: { id: 1, email: 'boss@example.com', is_admin: true }, vapid_public_key: null } as never
    vi.spyOn(auth, 'load').mockResolvedValue(true)
    stubFetch()
    Element.prototype.scrollTo = vi.fn() as never
  })
  afterEach(() => vi.unstubAllGlobals())

  it('lists the accounts, each leading to its page, and narrows them by status', async () => {
    const { wrapper, router } = await setup('/admin/users')
    // the side list links to the page itself: the rows are what leads to an account
    const rows = () => wrapper.findAll('li a').map((a) => a.attributes('href')).filter((href) => /\d$/.test(href ?? ''))
    // the page is an async component of the one administration route
    await vi.waitFor(() => expect(rows()).toEqual(['/admin/users/1', '/admin/users/2', '/admin/users/3']))
    expect(wrapper.text()).toContain('The Boss')
    expect(wrapper.text()).toContain('admin.users.badge.blocked')

    await router.replace({ query: { status: 'blocked' } })
    await flushPromises()
    expect(rows()).toEqual(['/admin/users/3'])
  })

  it('creates an account without a password and opens it', async () => {
    const { wrapper, router } = await setup('/admin/users/new')
    await wrapper.find('#email').setValue(' new@example.com ')
    await wrapper.find('form').trigger('submit')
    await flushPromises()

    const post = calls.find((c) => c.method === 'POST')
    expect(post?.body).toEqual({ email: 'new@example.com', first_name: null, last_name: null, is_admin: false, input_quota: null, output_quota: null })
    await vi.waitFor(() => expect(router.currentRoute.value.fullPath).toBe('/admin/users/9'))
  })

  it('saves an account and never offers an administrator its own role or deletion', async () => {
    const other = await setup('/admin/users/2')
    expect((other.wrapper.find('#email').element as HTMLInputElement).value).toBe('user@example.com')
    expect(other.wrapper.find('#delete_email').exists()).toBe(true)
    await other.wrapper.find('#first_name').setValue('Ada')
    await other.wrapper.find('form').trigger('submit')
    await flushPromises()
    expect(calls.find((c) => c.method === 'PATCH')?.body).toMatchObject({ first_name: 'Ada', is_admin: false, input_quota: 5000000 })

    // the stub answers account 2 whatever the id: sign in as that account to look at "oneself"
    useAuthStore().session = { user: { id: 2, email: 'user@example.com', is_admin: true }, vapid_public_key: null } as never
    const self = await setup('/admin/users/2')
    expect(self.wrapper.find('#delete_email').exists()).toBe(false)
    expect(self.wrapper.find('#is_admin').attributes('disabled')).toBeDefined()
  })

  it('deletes only once the address of the account was typed', async () => {
    const { wrapper, router } = await setup('/admin/users/2')
    const button = () => wrapper.findAll('button').find((b) => b.text() === 'admin.users.delete')!
    expect(button().attributes('disabled')).toBeDefined()

    await wrapper.find('#delete_email').setValue('USER@example.com')
    await button().trigger('click')
    await flushPromises()

    expect(calls.some((c) => c.method === 'DELETE' && c.path === '/api/web/admin/users/2')).toBe(true)
    expect(router.currentRoute.value.name).toBe('admin-section')
  })
})

describe('administration: route guard', () => {
  beforeEach(() => setActivePinia(createPinia()))

  it.each([
    [true, 'admin-section'],
    [false, 'new'],
  ])('an account with is_admin=%s lands on %s', async (isAdmin, name) => {
    useAuthStore().session = { user: { email: 'ada@example.com', is_admin: isAdmin } } as never
    await appRouter.replace('/offline')
    await appRouter.push('/admin/users')
    expect(appRouter.currentRoute.value.name).toBe(name)
  })
})
