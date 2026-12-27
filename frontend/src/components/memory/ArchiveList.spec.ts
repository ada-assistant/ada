import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { setLocale } from '@/composables/useTrans'
import { useMemoryStore } from '@/stores/memory'
import { useToastStore } from '@/stores/toasts'
import ArchiveList from './ArchiveList.vue'

const row = (id: number, content: string, extra = {}) => ({ id, content, privacy: 'private', reason: 'duplicate', replaced_by: null, archived_at: '2026-12-01T10:00:00+00:00', ...extra })

let rows: ReturnType<typeof row>[]
let requests: Array<{ method: string; path: string }>

describe('ArchiveList', () => {
  beforeEach(async () => {
    await setLocale('en')
    setActivePinia(createPinia())
    rows = [row(7, 'Possède une Golf', { replaced_by: 'Possède une Golf de 2017' }), row(8, 'A un garage', { reason: 'merged' })]
    requests = []
    vi.stubGlobal(
      'fetch',
      vi.fn(async (input: RequestInfo | URL) => {
        const request = input instanceof Request ? input : new Request(String(input))
        const path = new URL(request.url).pathname
        requests.push({ method: request.method, path })
        const payload = request.method === 'GET' ? { archive: rows } : { id: 1, name: 'Work', summary: null, updated_at: null, catch_all: false, facts: [], archived_count: 1, synthesis: null, public_synthesis: null, synthesis_stale: true, synthesis_updated_at: null, public_summary: null }
        const response = new Response(JSON.stringify(payload), { status: 200, headers: { 'Content-Type': 'application/json' } })
        Object.defineProperty(response, 'url', { value: request.url })
        return response
      }),
    )
  })
  afterEach(() => vi.unstubAllGlobals())

  it('lists what was merged away with why, when and what it was kept as', async () => {
    const w = mount(ArchiveList, { props: { themeId: 1 } })
    expect(w.text()).toContain('Loading')
    await flushPromises()

    expect(requests[0]).toEqual({ method: 'GET', path: '/api/web/memory/themes/1/archive' })
    expect(w.text()).toContain('Possède une Golf')
    expect(w.text()).toContain('Duplicate')
    expect(w.text()).toContain('Kept as: Possède une Golf de 2017')
    expect(w.text()).toContain('Merged')
  })

  it('says so when nothing was merged away', async () => {
    rows = []
    const w = mount(ArchiveList, { props: { themeId: 1 } })
    await flushPromises()

    expect(w.text()).toContain('Nothing was merged away from this theme.')
  })

  it('restores a fact, removes its row and tells the panel', async () => {
    const store = useMemoryStore()
    store.themes = [{ id: 1, name: 'Work', summary: null, updated_at: null, catch_all: false, facts: [], archived_count: 2, synthesis: null, public_synthesis: null, synthesis_stale: false, synthesis_updated_at: null, public_summary: null }]
    const w = mount(ArchiveList, { props: { themeId: 1 } })
    await flushPromises()

    await w.findAll('button')[0]!.trigger('click')
    await flushPromises()

    expect(requests.at(-1)).toEqual({ method: 'POST', path: '/api/web/memory/archive/7/restore' })
    expect(w.text()).not.toContain('Possède une Golf')
    expect(w.text()).toContain('A un garage')
    expect(w.emitted('restored')).toHaveLength(1)
    expect(useToastStore().items.map((item) => item.message)).toContain('Fact restored')
    expect(store.theme(1)?.archived_count).toBe(1)
  })
})
