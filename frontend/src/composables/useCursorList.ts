import { onMounted, ref, shallowRef, type Ref, type ShallowRef } from 'vue'
import { ApiError } from '@/api/client'

interface Page<T> {
  events: T[]
  has_more: boolean
}

/** A list read newest first, one page at a time, each page starting after the last id shown. */
export function useCursorList<T extends { id: number }>(
  load: (before?: number) => Promise<Page<T>>,
): { items: ShallowRef<T[]>; hasMore: Ref<boolean>; loading: Ref<boolean>; error: Ref<ApiError | null>; reload: () => Promise<void>; more: () => Promise<void> } {
  const items = shallowRef<T[]>([])
  const hasMore = ref(false)
  const loading = ref(true)
  const error = ref<ApiError | null>(null)
  // a filter changed while a page was on its way: that answer is for a list nobody looks at any more
  let generation = 0

  async function fetch(before?: number): Promise<void> {
    const mine = before === undefined ? ++generation : generation
    try {
      const page = await load(before)
      if (mine !== generation) return
      items.value = before === undefined ? page.events : [...items.value, ...page.events]
      hasMore.value = page.has_more
      error.value = null
    } catch (e) {
      if (!(e instanceof ApiError)) throw e
      if (mine === generation) error.value = e
    }
    if (mine === generation) loading.value = false
  }

  async function reload(): Promise<void> {
    loading.value = true
    items.value = []
    await fetch()
  }

  async function more(): Promise<void> {
    await fetch(items.value.at(-1)?.id)
  }

  onMounted(reload)
  return { items, hasMore, loading, error, reload, more }
}
