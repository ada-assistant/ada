import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import { useAuthStore } from '@/stores/auth'
import { useToastStore } from '@/stores/toasts'
import ProfileView from './ProfileView.vue'

const user = { id: 1, first_name: 'Ada', last_name: 'Lovelace', email: 'ada@example.com', name: 'Ada Lovelace', locale: 'en', theme: 'system', default_tier: null, timezone: null, notification_email: 'fallback', password_changed_at: null, instructions: null }

let calls: Array<{ method: string; path: string; body: unknown }>
let patchStatus = 200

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
      if (path === '/api/web/me' && request.method === 'PATCH') {
        status = patchStatus
        payload = patchStatus === 422 ? { violations: [{ propertyPath: 'email', title: 'Already used' }] } : { user }
      } else if (path === '/api/web/me') payload = { user, vapid_public_key: null }
      else if (path === '/api/web/passkeys') payload = { passkeys: [] }
      else if (path === '/api/web/me/identities') payload = { identities: [] }
      else if (path === '/api/web/me/totp') payload = { enabled: false, enabled_at: null, recovery_codes_left: 0 }
      else if (path === '/api/web/me/sessions') payload = { sessions: [] }
      else if (path === '/api/web/devices') payload = { devices: [{ id: 3, name: 'Laptop', platform: 'linux x86', last_seen_at: null, revoked_at: null }] }
      else if (path === '/api/web/channels/accounts') payload = { items: [] }
      else if (path === '/api/web/me/usage') payload = { input_used: 10, input_quota: 100, output_used: 0, output_quota: 100, is_exhausted: false, reset_date: '2026-11-01T00:00:00Z' }
      else if (path === '/api/web/tiers') payload = { tiers: [] }
      const response = new Response(JSON.stringify(payload), { status, headers: { 'Content-Type': status === 422 ? 'application/problem+json' : 'application/json' } })
      Object.defineProperty(response, 'url', { value: request.url })
      return response
    }),
  )
}

async function setup(path = '/profile', settle = true) {
  const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/profile', name: 'profile', component: ProfileView }, { path: '/login', name: 'login', component: { template: '<i />' } }] })
  await router.push(path)
  const wrapper = mount(ProfileView, { global: { plugins: [router], stubs: { PageHeader: true } }, attachTo: document.body })
  if (settle) await flushPromises()
  return { wrapper, router }
}

describe('ProfileView', () => {
  beforeEach(() => {
    calls = []
    patchStatus = 200
    setActivePinia(createPinia())
    const auth = useAuthStore()
    auth.session = { user, vapid_public_key: null } as never
    // the locale catalogue is a dynamic import: keep it out of the way
    vi.spyOn(auth, 'load').mockResolvedValue(true)
    stubFetch()
    Element.prototype.scrollTo = vi.fn() as never
  })
  afterEach(() => vi.unstubAllGlobals())

  it('while its data loads, each section keeps its static text and places the data in placeholders', async () => {
    const { wrapper } = await setup('/profile', false)
    const usage = wrapper.find('#usage')
    expect(usage.attributes('aria-busy')).toBe('true')
    expect(usage.text()).toContain('profile.quota.input')
    expect(usage.text()).toContain('profile.quota.note')
    expect(usage.findAll('[data-skeleton-figure]')).toHaveLength(2)
    expect(wrapper.find('#devices').findAll('[data-skeleton-row]')).toHaveLength(2)
    expect(wrapper.find('#preferences [data-skeleton-control]').exists()).toBe(true)
    await flushPromises()
    expect(wrapper.find('#usage [data-skeleton-figure]').exists()).toBe(false)
    expect(wrapper.find('#devices [data-skeleton-row]').exists()).toBe(false)
  })

  it('renders the five sections as anchors of one page, with no tab state', async () => {
    const { wrapper } = await setup()
    for (const id of ['account', 'preferences', 'security', 'devices', 'usage']) expect(wrapper.find(`#${id}`).exists()).toBe(true)
    expect(wrapper.text()).toContain('Laptop')
  })

  it('saves a changed field on blur and toasts, but not an untouched one', async () => {
    const { wrapper } = await setup()
    const first = wrapper.find('#first_name')
    await first.trigger('blur')
    expect(calls.filter((c) => c.method === 'PATCH')).toHaveLength(0)

    await first.setValue('Augusta')
    await first.trigger('blur')
    await flushPromises()
    const patch = calls.find((c) => c.method === 'PATCH' && c.path === '/api/web/me')
    expect(patch?.body).toEqual({ first_name: 'Augusta' })
    expect(useToastStore().items.map((t) => t.message)).toHaveLength(1)
  })

  it('offers the time zones and saves the picked one', async () => {
    const { wrapper } = await setup()
    const select = wrapper.find('#timezone')
    expect(select.findAll('option').map((o) => o.element.value)).toContain('UTC')

    await select.setValue('Europe/Paris')
    await flushPromises()
    const patch = calls.find((c) => c.method === 'PATCH' && c.path === '/api/web/me/preferences')
    expect(patch?.body).toMatchObject({ timezone: 'Europe/Paris' })
  })

  it('saves the instructions once the field is left', async () => {
    const { wrapper } = await setup()
    const field = wrapper.find('#instructions')

    await field.setValue('Keep it short.')
    expect(calls.some((c) => c.method === 'PATCH')).toBe(false)
    expect(wrapper.find('#instructions-count').text()).toBe('14 / 2000')

    await field.trigger('change')
    await flushPromises()
    const patch = calls.find((c) => c.method === 'PATCH' && c.path === '/api/web/me/preferences')
    expect(patch?.body).toMatchObject({ instructions: 'Keep it short.' })
  })

  it('offers the notification e-mail choices and saves the picked one', async () => {
    const { wrapper } = await setup()
    const select = wrapper.find('#notification_email')
    expect(select.findAll('option').map((o) => o.element.value)).toEqual(['never', 'fallback', 'always'])
    expect((select.element as HTMLSelectElement).value).toBe('fallback')

    await select.setValue('always')
    await flushPromises()
    const patch = calls.find((c) => c.method === 'PATCH' && c.path === '/api/web/me/preferences')
    expect(patch?.body).toMatchObject({ notification_email: 'always' })
  })

  it('shows a 422 under the field and keeps what was typed', async () => {
    patchStatus = 422
    const { wrapper } = await setup()
    const email = wrapper.find('#email')
    await email.setValue('taken@example.com')
    await email.trigger('blur')
    await flushPromises()
    expect(wrapper.text()).toContain('Already used')
    expect((email.element as HTMLInputElement).value).toBe('taken@example.com')
    expect(useToastStore().items).toHaveLength(0)
  })
})
