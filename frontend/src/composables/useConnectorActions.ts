import { api, ApiError, call } from '@/api/client'
import type { components } from '@/api/schema'
import { confirm } from '@/composables/useConfirm'
import { guarded } from '@/composables/useRequest'
import { useTrans } from '@/composables/useTrans'
import { useToastStore } from '@/stores/toasts'

type Detail = components['schemas']['McpConnectorDetailResource']

// the 422 codes `POST /connectors/{id}/authorize` answers with, each worded in the catalogue
const AUTHORIZE_ERRORS: Record<string, string> = {
  oauth_discovery_failed: 'connector.oauth.discovery_failed',
  oauth_registration_unavailable: 'connector.oauth.registration_unavailable',
  oauth_registration_failed: 'connector.oauth.registration_failed',
  oauth_client_required: 'connector.oauth.client_required',
}

/** The actions an MCP connector offers from a card, its detail page and the chat. */
export function useConnectorActions() {
  const { t } = useTrans()
  const toasts = useToastStore()

  /** Re-reads the server's tool list; its fresh detail, or null when it failed (already toasted). */
  async function refresh(id: number | string): Promise<Detail | null> {
    let detail: Detail | null = null
    const ok = await guarded(async () => {
      detail = await call(api.POST('/api/web/connectors/{id}/refresh', { params: { path: { id: String(id) } } }))
    })
    return ok ? detail : null
  }

  async function remove(id: number | string): Promise<boolean> {
    if (!(await confirm(t('connector.delete_confirm')))) return false
    const ok = await guarded(() => call(api.DELETE('/api/web/connectors/{id}', { params: { path: { id: String(id) } } })))
    if (ok) toasts.success(t('connector.flash.deleted'))
    return ok
  }

  /** Sends the browser to the server's sign-in page; it comes back to `returnTo` (an in-app path). */
  async function connect(id: number | string, returnTo: string): Promise<boolean> {
    try {
      const { authorization_url } = await call(api.POST('/api/web/connectors/{id}/authorize', { params: { path: { id: String(id) } }, body: { return_to: returnTo } }))
      window.location.assign(authorization_url)
      return true
    } catch (e) {
      if (!(e instanceof ApiError)) throw e
      const key = e.code ? AUTHORIZE_ERRORS[e.code] : undefined
      toasts.error(key ? t(key) : e.message)
      return false
    }
  }

  async function disconnect(id: number | string): Promise<boolean> {
    if (!(await confirm(t('connector.disconnect_confirm'), { variant: 'neutral', label: t('connector.disconnect') }))) return false
    const ok = await guarded(() => call(api.POST('/api/web/connectors/{id}/disconnect', { params: { path: { id: String(id) } } })))
    if (ok) toasts.success(t('connector.flash.disconnected'))
    return ok
  }

  return { refresh, remove, connect, disconnect }
}
