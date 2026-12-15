import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it } from 'vitest'
import { useInboxStore } from './inbox'

describe('inbox store', () => {
  beforeEach(() => setActivePinia(createPinia()))

  it('folds the counter of a notification event, and not that of a conversation one', () => {
    const store = useInboxStore()
    store.set(1)

    store.apply({ type: 'conversation_activity', id: 1, unread: true, unread_total: 9, badge: 2 })
    expect(store.unread).toBe(1)

    store.apply({ type: 'notification', unread: 4, badge: 3 })
    expect(store.unread).toBe(4)
  })

  it('moves the icon badge with either event, apart from the inbox counter', () => {
    const store = useInboxStore()

    store.apply({ type: 'conversation_activity', id: 1, unread: true, unread_total: 1, badge: 1 })
    expect(store.badge).toBe(1)

    store.apply({ type: 'notification', unread: 1, badge: 1 })
    expect(store.badge).toBe(1)
    expect(store.unread).toBe(1)
  })

  it('never goes below zero', () => {
    const store = useInboxStore()
    store.set(-1)
    store.setBadge(-1)
    expect(store.unread).toBe(0)
    expect(store.badge).toBe(0)
  })
})
