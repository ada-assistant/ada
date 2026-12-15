import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { api } from '@/api/client'
import { useInboxStore } from './inbox'
import { useSidebarStore } from './sidebar'

vi.mock('@/api/client', () => ({ api: { GET: vi.fn() }, call: (request: Promise<unknown>) => request }))

const row = (id: number, over: Record<string, unknown> = {}) => ({ id, uuid: `u${id}`, title: `t${id}`, title_pending: false, favorite: false, unread: false, scheduled: false, ...over })

describe('sidebar store events', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
  })

  it('renames a listed conversation in place', () => {
    const store = useSidebarStore()
    store.recents = [row(1)] as never
    store.apply({ type: 'conversation_updated', id: 1, uuid: 'u1', title: 'New title' })
    expect(store.recents[0].title).toBe('New title')
  })

  it('tracks the unread dot and the unread total', () => {
    const store = useSidebarStore()
    store.recents = [row(1)] as never
    store.apply({ type: 'conversation_activity', id: 1, unread: true, unread_total: 3, badge: 3 })
    expect(store.recents[0].unread).toBe(true)
    expect(store.unreadTotal).toBe(3)
  })

  it('pulses a listed conversation while a turn runs', () => {
    const store = useSidebarStore()
    store.recents = [row(1)] as never
    store.apply({ type: 'conversation_turn', id: 1, running: true })
    expect(store.recents[0].responding).toBe(true)
    store.apply({ type: 'conversation_turn', id: 1, running: false })
    expect(store.recents[0].responding).toBe(false)
  })

  it('drops a conversation that was archived and asks for one that came back', () => {
    vi.mocked(api.GET).mockResolvedValue({ favorites: [], recents: [], projects: [], has_more: false, unread_total: 0 } as never)
    const store = useSidebarStore()
    store.favorites = [row(1, { favorite: true })] as never
    store.recents = [row(2)] as never
    store.apply({ type: 'conversation_updated', id: 1, uuid: 'u1', title: 't1', archived: true })
    store.apply({ type: 'conversation_updated', id: 2, uuid: 'u2', title: 't2', archived: true })
    expect(store.favorites).toEqual([])
    expect(store.recents).toEqual([])
    expect(api.GET).not.toHaveBeenCalled()

    // unarchived (by hand, or by a new answer): it is not listed, so the head is fetched again
    store.apply({ type: 'conversation_updated', id: 2, uuid: 'u2', title: 't2', archived: false })
    expect(api.GET).toHaveBeenCalledWith('/api/web/conversations', expect.anything())
  })

  it('forgets a removed conversation, favorite or not', () => {
    const store = useSidebarStore()
    store.favorites = [row(1, { favorite: true })] as never
    store.recents = [row(2)] as never
    store.apply({ type: 'conversation_removed', id: 1 })
    store.apply({ type: 'conversation_removed', id: 2 })
    expect(store.favorites).toEqual([])
    expect(store.recents).toEqual([])
  })

  it('ignores conversation events', () => {
    const store = useSidebarStore()
    store.recents = [row(1)] as never
    store.apply({ type: 'typing', conversation_id: 1 })
    expect(store.recents).toHaveLength(1)
  })
})

describe('sidebar store loading', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    vi.mocked(api.GET).mockReset()
  })

  it('keeps the latest conversations only: the rest is the listing\'s', async () => {
    const store = useSidebarStore()
    vi.mocked(api.GET).mockResolvedValue({ favorites: [], recents: [row(1)], has_more: true, unread_total: 2, badge: 1, projects: [] } as never)

    await store.load()

    expect(api.GET).toHaveBeenCalledWith('/api/web/conversations', { params: { query: { offset: 0, limit: 15 } } })
    expect(store.hasMore).toBe(true)
    expect(store.unreadTotal).toBe(2)
    expect(useInboxStore().badge).toBe(1)
  })
})
