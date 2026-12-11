import { defineStore } from 'pinia'
import { ref } from 'vue'
import type { MercureEvent } from '@/lib/events'

/** The inbox counter: seeded by /me, then moved by the `notification` events of the user topic. */
export const useInboxStore = defineStore('inbox', () => {
  const unread = ref(0)

  function set(count: number): void {
    unread.value = Math.max(0, count)
  }

  function apply(event: MercureEvent): void {
    if (event.type === 'notification') set(event.unread)
  }

  return { unread, set, apply }
})
