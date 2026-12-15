import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import type { components } from '@/api/schema'
import ChannelsSection from './ChannelsSection.vue'

vi.mock('@/composables/useConfirm', () => ({ confirm: vi.fn(async () => true) }))

type Account = components['schemas']['ChannelAccountResource']

const mattermost: Account = { id: 1, channel: 'mattermost', display_name: 'Léa Martin', linked_at: '2026-12-01T10:00:00+00:00', active: true, notifications: false }
const gone: Account = { id: 2, channel: 'telegram', display_name: '', linked_at: '2026-11-01T10:00:00+00:00', active: false, notifications: false }

let accounts: Account[]
const calls: { method: string; url: string }[] = []

const json = (body: unknown, status = 200) => new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } })

async function mountSection() {
  const wrapper = mount(ChannelsSection, { global: { stubs: { Icon: true } } })
  await flushPromises()
  return wrapper
}

describe('ChannelsSection', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    calls.length = 0
    accounts = [mattermost, gone]
    vi.stubGlobal(
      'fetch',
      vi.fn(async (input: RequestInfo | URL) => {
        const request = input instanceof Request ? input : new Request(String(input))
        calls.push({ method: request.method, url: new URL(request.url).pathname })
        if (request.method === 'PATCH') {
          const { notifications } = (await request.json()) as { notifications: boolean }
          accounts = accounts.map((a) => (request.url.endsWith(`/${a.id}`) ? { ...a, notifications } : a))
          return json(accounts[0])
        }
        if (request.method === 'DELETE') {
          accounts = accounts.filter((a) => !request.url.endsWith(`/${a.id}`))
          return new Response(null, { status: 204 })
        }
        return json({ items: accounts })
      }),
    )
  })
  afterEach(() => vi.unstubAllGlobals())

  it('lists the linked accounts by platform and flags one whose platform is gone', async () => {
    const w = await mountSection()

    const rows = w.find('[data-channel-accounts]').text()
    expect(rows).toContain('Mattermost · Léa Martin')
    expect(rows).toContain('Telegram')
    expect(rows.match(/profile\.channels\.inactive/g)).toHaveLength(1)
  })

  it('unlinks an account after a confirmation and reloads the list', async () => {
    const w = await mountSection()

    await w.findAll('button').find((b) => b.text() === 'profile.channels.unlink')!.trigger('click')
    await flushPromises()

    expect(calls.map((c) => `${c.method} ${c.url}`)).toEqual(['GET /api/web/channels/accounts', 'DELETE /api/web/channels/accounts/1', 'GET /api/web/channels/accounts'])
    expect(w.find('[data-channel-accounts]').text()).not.toContain('Léa Martin')
  })

  it('turns the notifications of an account on, and offers nothing for a platform that is gone', async () => {
    const w = await mountSection()
    const [first, second] = w.findAll<HTMLInputElement>('input[type="checkbox"]')

    expect(second.element.disabled).toBe(true)
    await first.setValue(true)
    await flushPromises()

    expect(calls.map((c) => `${c.method} ${c.url}`)).toEqual(['GET /api/web/channels/accounts', 'PATCH /api/web/channels/accounts/1', 'GET /api/web/channels/accounts'])
    expect(w.findAll<HTMLInputElement>('input[type="checkbox"]')[0].element.checked).toBe(true)
  })

  it('says so when nothing is linked', async () => {
    accounts = []

    const w = await mountSection()

    expect(w.text()).toContain('profile.channels.empty')
  })
})
