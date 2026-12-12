import { reactive, ref } from 'vue'
import { ApiError } from '@/api/client'
import { useTrans } from '@/composables/useTrans'
import { ReauthCancelled } from '@/lib/reauth'

/** Submission state of a form: a 422 lands per field, anything else in `formError`. */
export function useForm() {
  const { t } = useTrans()
  const errors = ref<Record<string, string[]>>({})
  const formError = ref<string | null>(null)
  const submitting = ref(false)

  function reset(): void {
    errors.value = {}
    formError.value = null
  }

  /** Resolves true when `action` succeeded. */
  async function submit(action: () => Promise<unknown>): Promise<boolean> {
    reset()
    submitting.value = true
    try {
      await action()
      return true
    } catch (e) {
      // the person closed the re-authentication dialog: the form stays as it is, without an error
      if (e instanceof ReauthCancelled) return false
      if (!(e instanceof ApiError)) throw e
      if (e.status === 422) {
        const { _: general, ...fields } = e.violations
        errors.value = fields
        formError.value = general?.[0] ?? null
        // a 422 whose violations are all unknown to the form must still be visible
        if (Object.keys(fields).length === 0 && !formError.value) formError.value = e.message
      } else {
        formError.value = e.status === 429 ? t('device_verify.flash.too_many_attempts') : e.message
      }
      return false
    } finally {
      submitting.value = false
    }
  }

  const fieldErrors = (field: string): string[] => errors.value[field] ?? []

  return reactive({ errors, formError, submitting, submit, reset, fieldErrors })
}
