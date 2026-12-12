import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import type { components } from '@/api/schema'
import { answerReauth, reauthState } from '@/lib/reauth'
import SessionsSection from './SessionsSection.vue'

vi.mock('@/composables/useConfirm', () => ({ confirm: vi.fn(async () => true) }))

type WebSession = components['schemas']['WebSessionResource']

const here: WebSession = { id: 1, browser: 'Firefox', os: 'macOS', ip: '203.0.113.0', method: 'password', created_at: '2026-12-01T10:00:00+00:00', last_seen_at: '2026-12-09T10:00:00+00:00', current: true }
const phone: WebSession = { id: 2, browser: 'Safari', os: 'iPhone', ip: null, method: 'remember_me', created_at: '2026-12-01T10:00:00+00:00', last_seen_at: '2026-12-08T10:00:00+00:00', current: false }

let sessions: WebSession[]
let revokeOthers: () => Response
let closeOne: () => Response
const calls: { method: string; url: string }[] = []

const json = (body: unknown, status = 200) => new Response(JSON.stringify(body), { status, headers: { 'Content-Type': status >= 400 ? 'application/problem+json' : 'application/json' } })

async function mountSection() {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/profile', name: 'profile', component: { template: '<i />' } },
      { path: '/login', name: 'login', component: { template: '<i />' } },
    ],
  })
  await router.push('/profile')
  const wrapper = mount(SessionsSection, { global: { plugins: [router], stubs: { Icon: true } } })
  await flushPromises()
  return { wrapper, router }
}

describe('SessionsSection', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    calls.length = 0
    sessions = [here, phone]
    revokeOthers = () => new Response(null, { status: 204 })
    closeOne = () => new Response(null, { status: 204 })
    vi.stubGlobal(
      'fetch',
      vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
        const request = input instanceof Request ? input : new Request(String(input), init)
        const url = new URL(request.url).pathname
        calls.push({ method: request.method, url })
        const response = request.method === 'GET' ? json({ sessions }) : url.endsWith('/revoke-others') ? revokeOthers() : closeOne()
        Object.defineProperty(response, 'url', { value: request.url })
        return response
      }),
    )
  })
  afterEach(() => {
    answerReauth(false)
    vi.unstubAllGlobals()
  })

  it('marks the session in use and offers to sign out only the others', async () => {
    const { wrapper } = await mountSection()

    const rows = wrapper.findAll('[data-sessions] li')
    expect(rows).toHaveLength(2)
    expect(rows[0].text()).toContain('Firefox · macOS')
    expect(rows[0].text()).toContain('profile.sessions.current')
    expect(rows[0].find('button').exists()).toBe(false)
    expect(rows[1].text()).toContain('profile.sessions.method.remember_me')
    expect(rows[1].find('button').text()).toBe('profile.sessions.close')
  })

  it('closes one session and reloads the list', async () => {
    const { wrapper } = await mountSection()
    sessions = [here]

    await wrapper.findAll('[data-sessions] li')[1].find('button').trigger('click')
    await flushPromises()

    expect(calls).toContainEqual({ method: 'DELETE', url: '/api/web/me/sessions/2' })
    expect(wrapper.findAll('[data-sessions] li')).toHaveLength(1)
  })

  it('confirms the identity in a dialog before closing one session, then closes it', async () => {
    closeOne = () => json({ status: 403, code: 'reauth_required' }, 403)
    const { wrapper, router } = await mountSection()

    await wrapper.findAll('[data-sessions] li')[1].find('button').trigger('click')
    await flushPromises()
    expect(reauthState.open).toBe(true)

    closeOne = () => new Response(null, { status: 204 })
    sessions = [here]
    answerReauth(true)
    await flushPromises()

    expect(calls.filter((c) => c.method === 'DELETE')).toHaveLength(2)
    expect(wrapper.findAll('[data-sessions] li')).toHaveLength(1)
    expect(router.currentRoute.value.name).toBe('profile')
  })

  it('hides "sign out everywhere else" when this is the only session', async () => {
    sessions = [here]
    const { wrapper } = await mountSection()

    expect(wrapper.text()).not.toContain('profile.sessions.close_others')
  })

  it('confirms the identity in a dialog before closing the others, and does nothing when it is closed', async () => {
    revokeOthers = () => json({ status: 403, code: 'reauth_required' }, 403)
    const { wrapper, router } = await mountSection()

    await wrapper.findAll('button').find((button) => button.text() === 'profile.sessions.close_others')?.trigger('click')
    await flushPromises()
    expect(reauthState.open).toBe(true)
    answerReauth(false)
    await flushPromises()

    expect(calls.filter((c) => c.url === '/api/web/me/sessions/revoke-others')).toHaveLength(1)
    expect(router.currentRoute.value.name).toBe('profile')
  })
})
