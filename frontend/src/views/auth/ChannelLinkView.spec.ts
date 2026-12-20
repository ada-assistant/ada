import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import { answerReauth, reauthState } from '@/lib/reauth'
import ChannelLinkView from './ChannelLinkView.vue'

const json = (body: unknown, status = 200) => new Response(JSON.stringify(body), { status, headers: { 'Content-Type': status >= 400 ? 'application/problem+json' : 'application/json' } })

let show: () => Response
let confirm: () => Response
const calls: { method: string; url: string; body: string }[] = []

async function mountView(path = '/channels/link?token=tok') {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/channels/link', name: 'channel-link', component: ChannelLinkView },
      { path: '/profile/channels', name: 'profile-channels', component: { template: '<i />' } },
      { path: '/login', name: 'login', component: { template: '<i />' } },
    ],
  })
  await router.push(path)
  const wrapper = mount(ChannelLinkView, { global: { plugins: [router], stubs: { Icon: true, PageHeader: true } } })
  await flushPromises()
  return wrapper
}

describe('ChannelLinkView', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    calls.length = 0
    show = () => json({ channel: 'mattermost', display_name: 'Léa Martin' })
    confirm = () => json({ id: 1, channel: 'mattermost', display_name: 'Léa Martin', linked_at: '2026-12-15T10:00:00+00:00', active: true })
    vi.stubGlobal(
      'fetch',
      vi.fn(async (input: RequestInfo | URL) => {
        const request = input instanceof Request ? input : new Request(String(input))
        calls.push({ method: request.method, url: new URL(request.url).pathname + new URL(request.url).search, body: request.method === 'POST' ? await request.text() : '' })
        const response = request.method === 'POST' ? confirm() : show()
        Object.defineProperty(response, 'url', { value: request.url })
        return response
      }),
    )
  })
  afterEach(() => {
    answerReauth(false)
    vi.unstubAllGlobals()
  })

  it('names the account the link would attach and links it once confirmed', async () => {
    const w = await mountView()

    expect(calls[0]).toMatchObject({ method: 'GET', url: '/api/web/channels/link?token=tok' })
    expect(w.text()).toContain('Léa Martin')
    expect(w.text()).toContain('channel_link.confirm.title')

    await w.find('[data-confirm]').trigger('click')
    await flushPromises()

    expect(calls[1]).toMatchObject({ method: 'POST', url: '/api/web/channels/link', body: JSON.stringify({ token: 'tok' }) })
    expect(w.text()).toContain('channel_link.linked.title')
  })

  it('says the link no longer works when the token is unknown, and offers nothing to confirm', async () => {
    show = () => json({ status: 404, code: 'link_expired' }, 404)

    const w = await mountView()

    expect(w.text()).toContain('channel_link.expired.title')
    expect(w.find('[data-confirm]').exists()).toBe(false)
  })

  it('says so when the link expired between the page and the click', async () => {
    confirm = () => json({ status: 404, code: 'link_expired' }, 404)
    const w = await mountView()

    await w.find('[data-confirm]').trigger('click')
    await flushPromises()

    expect(w.text()).toContain('channel_link.expired.title')
  })

  it('says the account belongs to someone else', async () => {
    confirm = () => json({ status: 409, code: 'already_linked' }, 409)
    const w = await mountView()

    await w.find('[data-confirm]').trigger('click')
    await flushPromises()

    expect(w.text()).toContain('channel_link.taken.title')
  })

  it('confirms the identity in a dialog on a stale session and keeps the page when it is closed', async () => {
    confirm = () => json({ status: 403, code: 'reauth_required' }, 403)
    const w = await mountView()

    await w.find('[data-confirm]').trigger('click')
    await flushPromises()
    expect(reauthState.open).toBe(true)

    answerReauth(false)
    await flushPromises()

    expect(w.text()).toContain('channel_link.confirm.title')
    expect(w.find('[data-confirm]').attributes('disabled')).toBeUndefined()
  })
})
