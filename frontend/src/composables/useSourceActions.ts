import { api, call } from '@/api/client'
import type { components } from '@/api/schema'
import { confirm } from '@/composables/useConfirm'
import { guarded } from '@/composables/useRequest'
import { useTrans } from '@/composables/useTrans'
import { useToastStore } from '@/stores/toasts'

type Detail = components['schemas']['CalendarDetailResource'] | components['schemas']['FeedDetailResource']

/** The actions a calendar or a feed offers from a card and from its detail page. */
export function useSourceActions(kind: () => 'calendar' | 'feed') {
  const { t } = useTrans()
  const toasts = useToastStore()

  /** Re-reads the source live; its fresh detail, or null when the request failed (already toasted). */
  async function refresh(id: number | string): Promise<Detail | null> {
    const path = { params: { path: { id: String(id) } } }
    let detail: Detail | null = null
    const ok = await guarded(async () => {
      detail = kind() === 'feed' ? await call(api.POST('/api/web/feeds/{id}/refresh', path)) : await call(api.POST('/api/web/calendars/{id}/refresh', path))
    })
    return ok ? detail : null
  }

  async function remove(id: number | string): Promise<boolean> {
    const name = kind()
    if (!(await confirm(t(`${name}.delete_confirm`)))) return false
    const path = { params: { path: { id: String(id) } } }
    const ok = await guarded(() => (name === 'feed' ? call(api.DELETE('/api/web/feeds/{id}', path)) : call(api.DELETE('/api/web/calendars/{id}', path))))
    if (ok) toasts.success(t(`${name}.flash.deleted`))
    return ok
  }

  return { refresh, remove }
}
