import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import { setLocale } from '@/composables/useTrans'
import { log } from '@/lib/log'
import { answerReauth, reauthState } from '@/lib/reauth'
import { useAuthStore } from '@/stores/auth'
import { useToastStore } from '@/stores/toasts'
import SecuritySection from './SecuritySection.vue'

vi.mock('@/composables/useConfirm', () => ({ confirm: vi.fn(async () => true) }))

let status = 204
let posted: unknown[]
let identities: unknown[]
let passkeys: unknown[]
let deleted: string[]
let deleteProblem: { status: number; code: string } | null
let providers: unknown[]
let linked: string[]
let assigned: string[]

async function render(user: Record<string, unknown>, path = '/profile') {
  useAuthStore().session = { user } as never
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/profile', name: 'profile', component: { template: '<i />' } },
      { path: '/login', name: 'login', component: { template: '<i />' } },
    ],
  })
  await router.push(path)
  const w = mount(SecuritySection, { global: { plugins: [router], stubs: { Icon: true, DeleteAccount: true, SessionsSection: true, TotpSection: true } }, attachTo: document.body })
  await flushPromises()
  return { w, router }
}

const detachButton = (w: Awaited<ReturnType<typeof render>>['w']) => w.findAll('button').find((b) => b.find('[name="lucide:unlink"]').exists())!

describe('SecuritySection', () => {
  beforeAll(() => setLocale('en'))

  beforeEach(() => {
    status = 204
    posted = []
    identities = []
    passkeys = []
    deleted = []
    deleteProblem = null
    providers = []
    linked = []
    assigned = []
    vi.stubGlobal('location', { assign: (url: string) => assigned.push(url) })
    setActivePinia(createPinia())
    vi.stubGlobal(
      'fetch',
      vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
        // the passkey calls use a bare fetch(path, init), not the typed client
        const request = input instanceof Request ? input : new Request(new URL(String(input), 'http://localhost'), init)
        let response: Response
        if (request.method === 'DELETE') {
          deleted.push(new URL(request.url).pathname)
          response = deleteProblem
            ? new Response(JSON.stringify({ code: deleteProblem.code, detail: 'English detail' }), { status: deleteProblem.status, headers: { 'Content-Type': 'application/problem+json' } })
            : new Response(null, { status: 204 })
        } else if (request.method === 'GET') {
          const url = request.url
          const body = url.endsWith('/api/web/me')
            ? { user: { email: 'ada@example.com', locale: 'en', has_password: true } }
            : url.endsWith('/api/web/me/identities')
              ? { identities }
              : url.endsWith('/api/web/login/sso')
                ? { providers }
                : url.endsWith('/api/web/me/security-events')
                  ? { events: [], has_more: false }
                  : { passkeys }
          response = new Response(JSON.stringify(body), { status: 200, headers: { 'Content-Type': 'application/json' } })
        } else if (request.url.endsWith('/link')) {
          linked.push(new URL(request.url).pathname)
          response =
            status === 204
              ? new Response(JSON.stringify({ authorization_url: 'https://idp.example.test/authorize' }), { status: 200, headers: { 'Content-Type': 'application/json' } })
              : new Response(JSON.stringify({ code: 'reauth_required', detail: '' }), { status, headers: { 'Content-Type': 'application/problem+json' } })
        } else {
          posted.push(await request.clone().json())
          response = new Response(status === 204 ? null : JSON.stringify({ code: 'reauth_required', detail: '' }), { status, headers: { 'Content-Type': 'application/problem+json' } })
        }
        Object.defineProperty(response, 'url', { value: request.url })
        return response
      }),
    )
  })
  afterEach(() => {
    answerReauth(false)
    vi.unstubAllGlobals()
    document.body.innerHTML = ''
  })

  it('asks the current password of an account that has one', async () => {
    const { w } = await render({ email: 'ada@example.com', password_changed_at: null })

    await w.find('button').trigger('click')

    expect(w.find('#current_password').exists()).toBe(true)
  })

  it('offers to set a first password, without a current one, to an account that has none', async () => {
    const { w } = await render({ email: 'ada@example.com', has_password: false })

    await w.find('button').trigger('click')
    expect(w.find('#current_password').exists()).toBe(false)

    await w.find('#new_password').setValue('brand-new-password')
    await w.find('#confirm_password').setValue('brand-new-password')
    await w.find('form').trigger('submit')
    await flushPromises()

    expect(posted[0]).toEqual({ current_password: '', password: 'brand-new-password' })
  })

  it('confirms the identity in a dialog, then saves the password again, without leaving the page', async () => {
    status = 403
    const { w, router } = await render({ email: 'ada@example.com', has_password: false })

    await w.find('button').trigger('click')
    await w.find('#new_password').setValue('brand-new-password')
    await w.find('#confirm_password').setValue('brand-new-password')
    await w.find('form').trigger('submit')
    await flushPromises()
    expect(reauthState.open).toBe(true)

    status = 204
    answerReauth(true)
    await flushPromises()

    // the session reload that follows may also propose a timezone: only the password posts count
    expect(posted.filter((body) => (body as { password?: string }).password !== undefined)).toHaveLength(2)
    expect(router.currentRoute.value.name).toBe('profile')
    expect(w.find('form').exists()).toBe(false)
  })

  it('shows no single sign-on block to an account without any identity', async () => {
    const { w } = await render({ email: 'ada@example.com' })

    expect(detachButton(w)).toBeUndefined()
  })

  it('lists the identities of the account and detaches one', async () => {
    identities = [{ id: 7, provider: 'authelia', provider_label: 'Authelia', email: 'ada@idp.test', created_at: null, last_used_at: null }]
    const { w } = await render({ email: 'ada@example.com' })

    expect(w.text()).toContain('Authelia')
    expect(w.text()).toContain('ada@idp.test')

    await detachButton(w).trigger('click')
    await flushPromises()

    expect(deleted).toEqual(['/api/web/me/identities/7'])
  })

  it('confirms the identity in a dialog before detaching, then detaches', async () => {
    identities = [{ id: 7, provider: 'authelia', provider_label: 'Authelia', email: null, created_at: null, last_used_at: null }]
    deleteProblem = { status: 403, code: 'reauth_required' }
    const { w, router } = await render({ email: 'ada@example.com' })

    await detachButton(w).trigger('click')
    await flushPromises()
    expect(reauthState.open).toBe(true)

    deleteProblem = null
    answerReauth(true)
    await flushPromises()

    expect(deleted).toEqual(['/api/web/me/identities/7', '/api/web/me/identities/7'])
    expect(router.currentRoute.value.name).toBe('profile')
  })

  it('offers to link a provider the account has no identity at, and leaves for it', async () => {
    providers = [
      { id: 'authelia', label: 'Authelia', icon: 'lucide:shield-check' },
      { id: 'acme', label: 'Acme', icon: 'lucide:key-round' },
    ]
    identities = [{ id: 7, provider: 'authelia', provider_label: 'Authelia', email: null, created_at: null, last_used_at: null }]
    const { w } = await render({ email: 'ada@example.com' })

    const buttons = w.findAll('button').filter((b) => b.text() === 'Link')
    expect(buttons).toHaveLength(1)
    await buttons[0].trigger('click')
    await flushPromises()

    expect(linked).toEqual(['/api/web/me/identities/acme/link'])
    expect(assigned).toEqual(['https://idp.example.test/authorize'])
  })

  it('confirms the identity in a dialog before linking, then leaves for the provider', async () => {
    providers = [{ id: 'acme', label: 'Acme', icon: 'lucide:key-round' }]
    status = 403
    const { w } = await render({ email: 'ada@example.com' })

    await w
      .findAll('button')
      .find((b) => b.text() === 'Link')!
      .trigger('click')
    await flushPromises()
    expect(reauthState.open).toBe(true)
    expect(assigned).toEqual([])

    status = 204
    answerReauth(true)
    await flushPromises()

    expect(assigned).toEqual(['https://idp.example.test/authorize'])
  })

  it('stays where it is when the dialog is closed instead of confirmed', async () => {
    providers = [{ id: 'acme', label: 'Acme', icon: 'lucide:key-round' }]
    status = 403
    const { w } = await render({ email: 'ada@example.com' })

    await w
      .findAll('button')
      .find((b) => b.text() === 'Link')!
      .trigger('click')
    await flushPromises()
    answerReauth(false)
    await flushPromises()

    expect(assigned).toEqual([])
    expect(linked).toHaveLength(1)
  })

  it('says once why an identity could not be attached', async () => {
    const error = vi.spyOn(useToastStore(), 'error')
    const { router } = await render({ email: 'ada@example.com' }, '/profile?sso_error=sso_identity_taken#security')

    expect(error).toHaveBeenCalledWith('This identity is already attached to another Ada account.')
    expect(router.currentRoute.value.query).toEqual({})
    expect(router.currentRoute.value.hash).toBe('#security')
  })

  it('confirms the identity in a dialog before deleting a passkey, then deletes it', async () => {
    passkeys = [{ id: 3, label: 'Laptop', created_at: null, last_used_at: null }]
    deleteProblem = { status: 403, code: 'reauth_required' }
    const { w, router } = await render({ email: 'ada@example.com' })

    await w.find('button[aria-label="Delete"]').trigger('click')
    await flushPromises()
    expect(reauthState.open).toBe(true)

    deleteProblem = null
    answerReauth(true)
    await flushPromises()

    expect(deleted).toEqual(['/api/web/passkeys/3', '/api/web/passkeys/3'])
    expect(router.currentRoute.value.name).toBe('profile')
  })

  it('keeps the passkey that is the last way to sign in, and says so', async () => {
    passkeys = [{ id: 3, label: 'Laptop', created_at: null, last_used_at: null }]
    deleteProblem = { status: 409, code: 'last_login_method' }
    const { w } = await render({ email: 'ada@example.com', has_password: false })
    const error = vi.spyOn(useToastStore(), 'error')

    await w.find('button[aria-label="Delete"]').trigger('click')
    await flushPromises()

    expect(error).toHaveBeenCalledTimes(1)
    expect(error).not.toHaveBeenCalledWith('English detail')
  })

  it('asks to confirm the identity in a dialog before adding a passkey, and stays on the page', async () => {
    status = 403
    const { w, router } = await render({ email: 'ada@example.com' })

    await w.findAll('button').find((b) => b.text() === 'Add')!.trigger('click')
    await flushPromises()
    expect(reauthState.open).toBe(true)
    answerReauth(false)
    await flushPromises()

    expect(router.currentRoute.value.query).toEqual({})
    expect(w.text()).not.toContain('Could not add this passkey')
  })

  it('says a passkey could not be added and reports what the browser refused', async () => {
    const warn = vi.spyOn(log, 'warn').mockImplementation(() => undefined)
    const { w } = await render({ email: 'ada@example.com' })

    // the stubbed options are empty: the ceremony itself fails, as it does on a wrong relying party
    await w.findAll('button').find((b) => b.text() === 'Add')!.trigger('click')
    await flushPromises()

    expect(w.find('[role="alert"]').text()).toBe('Could not add this passkey. Please try again.')
    expect(warn).toHaveBeenCalledWith('Adding a passkey failed', expect.objectContaining({ name: expect.any(String) }), expect.anything())
  })

  it('says in the language of the person that the last way to sign in stays', async () => {
    identities = [{ id: 7, provider: 'authelia', provider_label: 'Authelia', email: null, created_at: null, last_used_at: null }]
    deleteProblem = { status: 409, code: 'last_login_method' }
    const { w } = await render({ email: 'ada@example.com', has_password: false })
    const error = vi.spyOn(useToastStore(), 'error')

    await detachButton(w).trigger('click')
    await flushPromises()

    expect(error).toHaveBeenCalledTimes(1)
    expect(error).not.toHaveBeenCalledWith('English detail')
  })
})
