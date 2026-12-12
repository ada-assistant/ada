import { onMounted, ref, type Ref } from 'vue'
import { ApiError } from '@/api/client'
import { log } from '@/lib/log'
import { ReauthCancelled } from '@/lib/reauth'
import { useToastStore } from '@/stores/toasts'

/** Loads a resource on mount: `data` stays null until it arrives, `error` carries a failed load. */
export function useRequest<T>(load: () => Promise<T>): { data: Ref<T | null>; loading: Ref<boolean>; error: Ref<ApiError | null>; reload: () => Promise<void>; retry: () => Promise<void> } {
  const data = ref<T | null>(null) as Ref<T | null>
  const loading = ref(true)
  const error = ref<ApiError | null>(null)

  async function reload(): Promise<void> {
    try {
      data.value = await load()
      error.value = null
    } catch (e) {
      if (!(e instanceof ApiError)) {
        log.error('Loading a resource failed with something other than an API error', {}, e)
        throw e
      }
      error.value = e
    } finally {
      loading.value = false
    }
  }

  /** Like `reload`, but back to the loading state: the answer to a failed load the user asked to try again. */
  async function retry(): Promise<void> {
    loading.value = true
    await reload()
  }

  onMounted(reload)
  return { data, loading, error, reload, retry }
}

/** Runs a user action, surfacing a failure as a toast instead of an unhandled rejection. */
export async function guarded(action: () => Promise<unknown>): Promise<boolean> {
  try {
    await action()
    return true
  } catch (e) {
    // the person closed the re-authentication dialog: nothing happened, nothing to report
    if (e instanceof ReauthCancelled) return false
    if (!(e instanceof ApiError)) {
      log.error('A user action failed with something other than an API error', {}, e)
      throw e
    }
    useToastStore().error(e.message)
    return false
  }
}
