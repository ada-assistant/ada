import type { components } from '@/api/schema'

export type ConnectorTool = components['schemas']['McpConnectorToolResource']
export type Permission = 'allow' | 'ask_user' | 'deny'

export const PERMISSIONS: Permission[] = ['allow', 'ask_user', 'deny']

export const PERMISSION_ICONS: Record<Permission, string> = {
  allow: 'lucide:circle-check',
  ask_user: 'lucide:hand',
  deny: 'lucide:ban',
}

/** A tool's group: what the server says about itself decides where it is listed, never what it may do. */
export function groupTools(tools: ConnectorTool[]): { readOnly: ConnectorTool[]; write: ConnectorTool[] } {
  return { readOnly: tools.filter((tool) => tool.read_only), write: tools.filter((tool) => !tool.read_only) }
}

/** The permission every tool of a group shares, or `mixed` when the choices differ (an empty group has none). */
export function sharedPermission(tools: ConnectorTool[]): Permission | 'mixed' | null {
  if (tools.length === 0) return null
  const first = tools[0].permission as Permission
  return tools.every((tool) => tool.permission === first) ? first : 'mixed'
}

/** One permission for every tool of a group, as the `tools` map of the permissions endpoint. */
export function permissionsOf(tools: ConnectorTool[], permission: Permission): Record<string, Permission> {
  return Object.fromEntries(tools.map((tool) => [tool.name, permission]))
}

/** Local copy of a detail with new permissions, applied before the server confirms them. */
export function withPermissions(tools: ConnectorTool[], changes: Record<string, Permission>): ConnectorTool[] {
  return tools.map((tool) => (tool.name in changes ? { ...tool, permission: changes[tool.name] } : tool))
}

/** What the OAuth return reports with `?oauth_error=`: anything unknown reads as a generic failure. */
export const OAUTH_ERRORS = ['access_denied', 'oauth_invalid_state', 'oauth_token_failed', 'oauth_failed'] as const

export function knownOauthError(code: unknown): (typeof OAUTH_ERRORS)[number] {
  return OAUTH_ERRORS.find((known) => known === code) ?? 'oauth_failed'
}

/** The headers a form submits: blank names are dropped, the last of a repeated name wins. */
export function headersPayload(rows: { name: string; value: string }[]): Record<string, string> {
  const headers: Record<string, string> = {}
  for (const row of rows) {
    const name = row.name.trim()
    if (name) headers[name] = row.value.trim()
  }
  return headers
}
