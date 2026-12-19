import { computed, ref, type ComputedRef, type Ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { keepScroll } from '@/lib/pageScroll'

const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i

const WIDTH_KEY = 'artifact-panel-width'
const MIN_WIDTH = 0.3
const MAX_WIDTH = 0.7

function storedWidth(): number {
  try {
    const value = Number(localStorage.getItem(WIDTH_KEY))
    return value >= MIN_WIDTH && value <= MAX_WIDTH ? value : 0.5
  } catch {
    return 0.5
  }
}

// the share of the row the docked panel takes: one value for the thread that lays it out and the header that makes room
const width = ref(storedWidth())

function setWidth(share: number, persist = false): void {
  width.value = Math.min(MAX_WIDTH, Math.max(MIN_WIDTH, share))
  if (!persist) return
  try {
    localStorage.setItem(WIDTH_KEY, String(width.value))
  } catch {
    // storage blocked: the width only lasts for this page
  }
}

/** Where a panel docks beside the thread instead of covering it. */
export const DOCKED_QUERY = '(min-width: 1024px)'

/** The artifact open beside the conversation lives in the URL (`?artifact=`), so a reload or a shared tab finds it again. */
export function useArtifactPanel(): { openId: ComputedRef<string | null>; open: (id: string) => void; close: () => void; width: Ref<number>; setWidth: (share: number, persist?: boolean) => void } {
  const route = useRoute()
  const router = useRouter()

  const openId = computed(() => {
    const value = route.query.artifact
    return typeof value === 'string' && UUID.test(value) ? value : null
  })

  function set(id: string | null): void {
    if (id === openId.value) return
    const query = { ...route.query }
    if (id === null) delete query.artifact
    else query.artifact = id
    keepScroll()
    void router.replace({ query })
  }

  return { openId, open: (id) => set(id), close: () => set(null), width, setWidth }
}
