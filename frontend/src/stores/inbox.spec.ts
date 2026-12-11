import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it } from 'vitest'
import { useInboxStore } from './inbox'

describe('inbox store', () => {
  beforeEach(() => setActivePinia(createPinia()))

  it('folds the counter of a notification event, and nothing else', () => {
    const store = useInboxStore()
    store.set(1)

    store.apply({ type: 'conversation_activity', id: 1, unread: true, unread_total: 9 })
    expect(store.unread).toBe(1)

    store.apply({ type: 'notification', unread: 4 })
    expect(store.unread).toBe(4)
  })

  it('never goes below zero', () => {
    const store = useInboxStore()
    store.set(-1)
    expect(store.unread).toBe(0)
  })
})
