import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import { answerReauth, reauthState } from '@/lib/reauth'
import DevicesSection from './DevicesSection.vue'

const device = { id: 7, public_id: 'p', name: 'MacBook', slug: 'macbook', platform: 'darwin-arm64', last_seen_at: null, revoked_at: null, trust: 'read_only', allow_public_tiers: false }

const calls: { method: string; url: string; body: string }[] = []

function stubApi(patch: () => Response): void {
  vi.stubGlobal(
    'fetch',
    vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
      const request = input instanceof Request ? input : new Request(String(input), init)
      const body = request.method === 'GET' ? '' : await request.clone().text()
      calls.push({ method: request.method, url: new URL(request.url).pathname, body })
      const response = request.method === 'PATCH' ? patch() : new Response(JSON.stringify({ devices: [device] }), { status: 200, headers: { 'Content-Type': 'application/json' } })
      Object.defineProperty(response, 'url', { value: request.url })
      return response
    }),
  )
}

async function mountSection() {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/profile', name: 'profile', component: { template: '<i />' } },
      { path: '/login', name: 'login', component: { template: '<i />' } },
    ],
  })
  await router.push('/profile')
  const wrapper = mount(DevicesSection, { global: { plugins: [router] } })
  await flushPromises()
  await wrapper.find('[aria-label="profile.device.settings"]').trigger('click')
  return { wrapper, router }
}

describe('DevicesSection settings', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    calls.length = 0
  })
  afterEach(() => {
    answerReauth(false)
    vi.unstubAllGlobals()
  })

  it('saves the approval mode on its own', async () => {
    stubApi(() => new Response(JSON.stringify({ ...device, trust: 'always_ask' }), { status: 200, headers: { 'Content-Type': 'application/json' } }))
    const { wrapper } = await mountSection()

    await wrapper.find('#trust-7').setValue('always_ask')
    await flushPromises()

    const patch = calls.find((c) => c.method === 'PATCH')
    expect(patch?.url).toBe('/api/web/devices/7/settings')
    expect(JSON.parse(patch?.body ?? '{}')).toEqual({ trust: 'always_ask', allow_public_tiers: null })
  })

  it('confirms the identity in a dialog before widening a device, and stays on the page', async () => {
    stubApi(() => new Response(JSON.stringify({ status: 403, code: 'reauth_required' }), { status: 403, headers: { 'Content-Type': 'application/problem+json' } }))
    const { wrapper, router } = await mountSection()

    await wrapper.find('#public-7').setValue(true)
    await flushPromises()

    expect(reauthState.open).toBe(true)
    expect(router.currentRoute.value.name).toBe('profile')
    expect(JSON.parse(calls.find((c) => c.method === 'PATCH')?.body ?? '{}')).toEqual({ trust: null, allow_public_tiers: true })

    answerReauth(false)
    await flushPromises()

    // closing the dialog puts the control back on what is saved
    expect(calls.filter((c) => c.method === 'GET').length).toBeGreaterThan(1)
    expect(calls.filter((c) => c.method === 'PATCH')).toHaveLength(1)
  })
})
