import { computed, ref, watch, type ComputedRef, type Ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { confirm } from '@/composables/useConfirm'
import { trans } from '@/composables/useTrans'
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

// the docked panel taking the whole window, the thread and the sidebar under it
const expanded = ref(false)

/** An artifact is being edited by hand and not saved: whatever would take the editor away asks first. */
export const unsavedEdit = ref(false)

const warn = (event: BeforeUnloadEvent): void => event.preventDefault()
watch(unsavedEdit, (unsaved) => (unsaved ? window.addEventListener('beforeunload', warn) : window.removeEventListener('beforeunload', warn)))

/** True once nothing unsaved is left behind, the user having agreed to lose it if there was something. */
export async function leaveEdit(): Promise<boolean> {
  if (!unsavedEdit.value) return true
  if (!(await confirm(trans('artifact.discard_confirm'), { label: trans('artifact.discard') }))) return false
  unsavedEdit.value = false
  return true
}

/** Where a panel docks beside the thread instead of covering it. */
export const DOCKED_QUERY = '(min-width: 1024px)'

/** The artifact open beside the conversation lives in the URL (`?artifact=`), so a reload or a shared tab finds it again. */
export function useArtifactPanel(): { openId: ComputedRef<string | null>; open: (id: string, auto?: boolean) => Promise<void>; close: () => void; width: Ref<number>; setWidth: (share: number, persist?: boolean) => void; expanded: Ref<boolean> } {
  const route = useRoute()
  const router = useRouter()

  const openId = computed(() => {
    const value = route.query.artifact
    return typeof value === 'string' && UUID.test(value) ? value : null
  })

  function set(id: string | null): void {
    if (id === openId.value) return
    const query = { ...route.query }
    if (id === null) {
      delete query.artifact
      expanded.value = false
    } else {
      query.artifact = id
    }
    keepScroll()
    void router.replace({ query })
  }

  // what a turn just wrote opens by itself (`auto`), but never takes the editor from under the user; a click asks
  async function open(id: string, auto = false): Promise<void> {
    if (id === openId.value) return
    if (unsavedEdit.value && (auto || !(await leaveEdit()))) return
    set(id)
  }

  return { openId, open, close: () => set(null), width, setWidth, expanded }
}
