import { nextTick, reactive } from 'vue'
import { api, call } from '@/api/client'
import { setLocale, useTrans } from '@/composables/useTrans'
import { useAuthStore } from '@/stores/auth'
import { useAutosave } from './useAutosave'

/** The fields of one profile page that `PATCH /me/preferences` saves as they change: each page sends only its own. */
export function usePreferencesForm<T extends object>(initial: T, onRevert?: (previous: T) => void) {
  const { t } = useTrans()
  const auth = useAuthStore()
  const values = reactive({ ...initial }) as T

  const autosave = useAutosave<T>({
    initial: { ...values },
    success: t('toast.preferences_saved'),
    save: async (next) => {
      await call(api.PATCH('/api/web/me/preferences', { body: next as never }))
      await auth.load()
      await setLocale(auth.session?.user.locale)
    },
    onRevert: (previous) => {
      Object.assign(values, previous)
      onRevert?.(previous)
    },
  })
  // after the tick, so a v-model on the same event has already written the new value
  const save = () => nextTick().then(() => autosave.commit({ ...values }))

  return { values, save }
}
