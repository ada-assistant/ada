import { defineStore } from 'pinia'
import { ref } from 'vue'
import type { MercureEvent } from '@/lib/events'

/**
 * The inbox counter, and the app icon's: seeded by /me and the conversation list, then moved by the user topic's events.
 * The icon counts subjects, not lines: a conversation and the notification about it are one, which only the server knows.
 */
export const useInboxStore = defineStore('inbox', () => {
  const unread = ref(0)
  const badge = ref(0)

  function set(count: number): void {
    unread.value = Math.max(0, count)
  }

  function setBadge(count: number): void {
    badge.value = Math.max(0, count)
  }

  function apply(event: MercureEvent): void {
    if (event.type === 'notification') {
      set(event.unread)
      setBadge(event.badge)
    } else if (event.type === 'conversation_activity') {
      setBadge(event.badge)
    }
  }

  return { unread, badge, set, setBadge, apply }
})
