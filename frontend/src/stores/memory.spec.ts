import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { ApiError } from '@/api/client'
import { useMemoryStore } from './memory'

const memory = () => ({
  themes: [
    { id: 1, name: 'Work', summary: null, updated_at: null, catch_all: false, facts: [{ id: 10, content: 'Builds Symfony apps', privacy: 'public' }, { id: 11, content: 'Café lover', privacy: 'private' }] },
    { id: 2, name: 'Family', summary: null, updated_at: null, catch_all: false, facts: [{ id: 20, content: 'Has a daughter', privacy: 'public' }] },
  ],
  inbox_count: 0,
  memory_privacy: 'private',
})

let calls: Array<{ method: string; path: string; body: unknown }>
let failing = false
let respond: (path: string, method: string) => { status: number; body: unknown } | null

function stubFetch(): void {
  vi.stubGlobal(
    'fetch',
    vi.fn(async (input: RequestInfo | URL) => {
      const request = input instanceof Request ? input : new Request(String(input))
      const path = new URL(request.url).pathname
      const body = request.method === 'GET' || request.method === 'DELETE' ? null : await request.clone().json().catch(() => null)
      calls.push({ method: request.method, path, body })
      const custom = respond(path, request.method)
      const { status, body: payload } = failing && request.method !== 'GET' ? { status: 500, body: { detail: 'Boom' } } : (custom ?? { status: 200, body: {} })
      const response = new Response(status === 204 ? null : JSON.stringify(payload), { status, headers: { 'Content-Type': 'application/json' } })
      Object.defineProperty(response, 'url', { value: request.url })
      return response
    }),
  )
}

async function loaded() {
  const store = useMemoryStore()
  await store.load()
  return store
}

describe('memory store', () => {
  beforeEach(() => {
    calls = []
    failing = false
    respond = (path, method) => (path === '/api/web/memory' && method === 'GET' ? { status: 200, body: memory() } : null)
    setActivePinia(createPinia())
    stubFetch()
  })
  afterEach(() => vi.unstubAllGlobals())

  it('toggles a fact privacy at once and keeps it when the server agrees', async () => {
    const store = await loaded()
    const pending = store.toggleFactPrivacy(10)
    expect(store.themes[0].facts[0].privacy).toBe('private')
    await pending
    expect(calls.at(-1)).toMatchObject({ method: 'PATCH', path: '/api/web/memory/facts/10/privacy', body: { privacy: 'private' } })
  })

  it('rolls everything back when a mutation fails', async () => {
    const store = await loaded()
    failing = true
    await expect(store.toggleFactPrivacy(10)).rejects.toBeInstanceOf(ApiError)
    expect(store.themes[0].facts[0].privacy).toBe('public')
    await expect(store.deleteFact(20)).rejects.toBeInstanceOf(ApiError)
    expect(store.themes[1].facts).toHaveLength(1)
    await expect(store.renameTheme(1, 'Job')).rejects.toBeInstanceOf(ApiError)
    expect(store.themes[0].name).toBe('Work')
    await expect(store.deleteTheme(2)).rejects.toBeInstanceOf(ApiError)
    expect(store.themes).toHaveLength(2)
    await expect(store.setThemePrivacy(1, 'private')).rejects.toBeInstanceOf(ApiError)
    expect(store.themes[0].facts[0].privacy).toBe('public')
    await expect(store.updateFact(10, 'Changed')).rejects.toBeInstanceOf(ApiError)
    expect(store.themes[0].facts[0].content).toBe('Builds Symfony apps')
  })

  it('removes a fact and a theme right away', async () => {
    respond = (path, method) => (method === 'DELETE' ? { status: 204, body: null } : path === '/api/web/memory' ? { status: 200, body: memory() } : null)
    const store = await loaded()
    await store.deleteFact(11)
    expect(store.themes[0].facts.map((f) => f.id)).toEqual([10])
    await store.deleteTheme(2)
    expect(store.themes.map((t) => t.id)).toEqual([1])
  })

  it('makes every fact of a theme private', async () => {
    const store = await loaded()
    respond = (path, method) => (method === 'POST' ? { status: 200, body: { ...memory().themes[0], facts: memory().themes[0].facts.map((f) => ({ ...f, privacy: 'private' })) } } : null)
    await store.setThemePrivacy(1, 'private')
    expect(store.themes[0].facts.every((f) => f.privacy === 'private')).toBe(true)
    expect(calls.at(-1)?.body).toEqual({ privacy: 'private' })
  })

  it('makes every fact of a theme public on request', async () => {
    const store = await loaded()
    respond = (path, method) => (method === 'POST' ? { status: 200, body: { ...memory().themes[0], facts: memory().themes[0].facts.map((f) => ({ ...f, privacy: 'public' })) } } : null)
    await store.setThemePrivacy(1, 'public')
    expect(store.themes[0].facts.every((f) => f.privacy === 'public')).toBe(true)
    expect(calls.at(-1)?.body).toEqual({ privacy: 'public' })
  })

  it('keeps the catch-all theme last, whatever the order it arrives in', async () => {
    const other = { id: 5, name: 'Other', summary: null, updated_at: null, catch_all: true, facts: [] }
    respond = (path) => (path === '/api/web/memory' ? { status: 200, body: { ...memory(), themes: [other, ...memory().themes] } } : null)
    const store = await loaded()
    expect(store.themes.map((t) => t.name)).toEqual(['Work', 'Family', 'Other'])

    respond = (path, method) => (method === 'POST' ? { status: 201, body: { id: 6, name: 'Travel', summary: null, updated_at: null, catch_all: false, facts: [] } } : null)
    await store.createTheme('Travel', '')
    expect(store.themes.map((t) => t.name)).toEqual(['Work', 'Family', 'Travel', 'Other'])
  })

  it('adds a fact as private by default, with the id the server gave it', async () => {
    const store = await loaded()
    respond = (path, method) => (method === 'POST' ? { status: 201, body: { id: 99, content: 'New', privacy: 'private' } } : null)
    await store.addFact(2, 'New')
    expect(calls.at(-1)?.body).toEqual({ content: 'New', privacy: 'private' })
    expect(store.themes[1].facts.map((f) => f.id)).toEqual([20, 99])
  })

  it('appends a created theme', async () => {
    const store = await loaded()
    respond = (path, method) => (method === 'POST' ? { status: 201, body: { id: 3, name: 'Travel', summary: null, updated_at: null, catch_all: false, facts: [] } } : null)
    await store.createTheme('Travel', '')
    expect(store.themes.map((t) => t.name)).toEqual(['Work', 'Family', 'Travel'])
  })

  it('searches all themes, ignoring case and accents, by fact or theme name', async () => {
    const store = await loaded()
    expect(store.search('CAFE').map((m) => m.fact.id)).toEqual([11])
    expect(store.search('family').map((m) => m.fact.id)).toEqual([20])
    expect(store.search('   ')).toEqual([])
    expect(store.search('zzz')).toEqual([])
  })

  it('counts private facts overall or for some themes', async () => {
    const store = await loaded()
    expect(store.privateCount()).toBe(1)
    expect(store.privateCount([store.themes[1]])).toBe(0)
  })

  it('loads what the memory pass merged away from a theme', async () => {
    const store = await loaded()
    respond = (path) => (path === '/api/web/memory/themes/1/archive' ? { status: 200, body: { archive: [{ id: 7, content: 'Possède une Golf', privacy: 'private', reason: 'duplicate', replaced_by: null, archived_at: '2026-12-01T10:00:00+00:00' }] } } : null)

    expect((await store.loadArchive(1)).map((row) => row.content)).toEqual(['Possède une Golf'])
  })

  it('puts a restored fact back in its theme, as the server answers', async () => {
    const store = await loaded()
    store.themes[0].archived_count = 2
    respond = (path, method) =>
      method === 'POST' && path === '/api/web/memory/archive/7/restore'
        ? { status: 200, body: { id: 1, name: 'Work', summary: null, updated_at: null, catch_all: false, facts: [{ id: 99, content: 'Restored', privacy: 'public' }], archived_count: 1 } }
        : null

    await store.restore(7, 1)

    expect(store.themes).toHaveLength(2)
    expect(store.theme(1)?.facts.map((f) => f.content)).toEqual(['Restored'])
    expect(store.theme(1)?.archived_count).toBe(1)
  })

  it('adds the catch-all when the theme a fact left is gone, and counts one merge less in the source', async () => {
    const store = await loaded()
    store.themes[0].archived_count = 1
    respond = (path, method) =>
      method === 'POST' && path === '/api/web/memory/archive/7/restore'
        ? { status: 200, body: { id: 9, name: 'Other', summary: null, updated_at: null, catch_all: true, facts: [{ id: 100, content: 'Restored', privacy: 'private' }], archived_count: 0 } }
        : null

    await store.restore(7, 1)

    expect(store.themes.map((t) => t.name)).toEqual(['Work', 'Family', 'Other'])
    expect(store.theme(1)?.archived_count).toBe(0)
  })

  it('leaves everything as it was when a restore fails', async () => {
    const store = await loaded()
    store.themes[0].archived_count = 1
    failing = true

    await expect(store.restore(7, 1)).rejects.toBeInstanceOf(ApiError)

    expect(store.themes).toHaveLength(2)
    expect(store.theme(1)?.archived_count).toBe(1)
  })

  describe('the written note', () => {
    const written = { synthesis: 'Note.', public_synthesis: 'Public.', synthesis_stale: false }
    const noted = () => ({ ...memory(), themes: memory().themes.map((t) => ({ ...t, ...written })) })

    beforeEach(() => {
      respond = (path, method) => {
        if (method === 'DELETE') return { status: 204, body: null }
        if (path === '/api/web/memory') return { status: 200, body: noted() }
        if (method === 'POST' && path.endsWith('/facts')) return { status: 201, body: { id: 12, content: 'New', privacy: 'private' } }
        return null
      }
    })

    it.each([
      ['a privacy toggle', (s: ReturnType<typeof useMemoryStore>) => s.toggleFactPrivacy(10)],
      ['a new fact', (s: ReturnType<typeof useMemoryStore>) => s.addFact(1, 'New')],
      ['a new wording', (s: ReturnType<typeof useMemoryStore>) => s.updateFact(10, 'Changed')],
      ['a deletion', (s: ReturnType<typeof useMemoryStore>) => s.deleteFact(10)],
    ])('is being rewritten after %s', async (_, edit) => {
      const store = await loaded()
      await edit(store)
      expect(store.themes[0]).toMatchObject({ synthesis: null, public_synthesis: null, synthesis_stale: true })
      expect(store.themes[1]).toMatchObject(written)
    })

    it('stays when the edit fails', async () => {
      const store = await loaded()
      failing = true
      await expect(store.toggleFactPrivacy(10)).rejects.toBeInstanceOf(ApiError)
      expect(store.themes[0]).toMatchObject(written)
    })

    it('is not awaited for a theme left without facts, nor for the catch-all', async () => {
      const store = await loaded()
      await store.deleteFact(20)
      expect(store.themes[1].synthesis_stale).toBe(false)
      store.themes[0].catch_all = true
      await store.toggleFactPrivacy(10)
      expect(store.themes[0].synthesis_stale).toBe(false)
    })

    it('is read again without touching the facts', async () => {
      const store = await loaded()
      await store.toggleFactPrivacy(10)
      await store.refreshNotes()
      expect(store.themes[0]).toMatchObject(written)
      expect(store.themes[0].facts[0].privacy).toBe('private')
    })

    it('ignores a re-read that started before an edit', async () => {
      const store = await loaded()
      const reading = store.refreshNotes()
      await store.toggleFactPrivacy(10)
      await reading
      expect(store.themes[0].synthesis).toBeNull()
    })

    it('is not read before the memory is loaded', async () => {
      await useMemoryStore().refreshNotes()
      expect(calls).toHaveLength(0)
    })
  })
})
