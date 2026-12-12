import { ApiError } from '@/api/client'
import { ReauthCancelled } from '@/lib/reauth'
import { useToastStore } from '@/stores/toasts'

interface AutosaveOptions<T> {
  initial: T
  save: (value: T) => Promise<unknown>
  success: string
  /** a 422 keeps the typed value: the caller shows the violations next to the field */
  onInvalid?: (violations: Record<string, string[]>) => void
  /** any other failure: put the previous value back in the control */
  onRevert?: (previous: T) => void
}

export type AutosaveResult = 'saved' | 'unchanged' | 'invalid' | 'failed'

/** Saves a control's value when the user commits it: serialised, skipped when unchanged, toasted. */
export function useAutosave<T>(options: AutosaveOptions<T>) {
  const toasts = useToastStore()
  let last = options.initial
  let queue: Promise<unknown> = Promise.resolve()

  const same = (a: T, b: T) => JSON.stringify(a) === JSON.stringify(b)

  function commit(value: T): Promise<AutosaveResult> {
    const run = async (): Promise<AutosaveResult> => {
      if (same(value, last)) return 'unchanged'
      const previous = last
      try {
        await options.save(value)
      } catch (e) {
        // the person closed the re-authentication dialog: the control goes back, silently
        if (e instanceof ReauthCancelled) {
          options.onRevert?.(previous)
          return 'failed'
        }
        if (!(e instanceof ApiError)) throw e
        if (e.status === 422) {
          options.onInvalid?.(e.violations)
          return 'invalid'
        }
        toasts.error(e.message)
        options.onRevert?.(previous)
        return 'failed'
      }
      last = value
      toasts.success(options.success)
      return 'saved'
    }
    const result = queue.then(run, run)
    queue = result.catch(() => undefined)
    return result
  }

  return { commit, saved: () => last }
}
