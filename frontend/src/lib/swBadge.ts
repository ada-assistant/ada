interface BadgeNavigator {
  setAppBadge?: (count: number) => Promise<void>
  clearAppBadge?: () => Promise<void>
}

/** Moves the OS icon badge to the count a push carried; says why when it could not, instead of leaving the icon silently stale. */
export async function applyBadge(nav: BadgeNavigator, unread: unknown, report: (message: string) => void): Promise<void> {
  if (typeof unread !== 'number') {
    report('push without a numeric unreadCount')
    return
  }
  if (!nav.setAppBadge || !nav.clearAppBadge) {
    report('Badging API unavailable in the service worker')
    return
  }

  try {
    await (unread > 0 ? nav.setAppBadge(unread) : nav.clearAppBadge())
  } catch (error) {
    report(`app badge refused: ${error instanceof Error ? error.name : 'unknown'}`)
  }
}

/** The worker has no `log` module (its breadcrumbs live in a page): a plain beacon to the same endpoint, never throwing. */
export function reportFromWorker(message: string): void {
  try {
    void fetch('/api/web/client-logs', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ entries: [{ level: 'warning', message, context: {}, breadcrumbs: [] }] }),
      keepalive: true,
    }).catch(() => undefined)
  } catch {
    // a reporter never throws
  }
}

export interface PushContent {
  title: string
  options: NotificationOptions
  unread: unknown
}

const record = (value: unknown): Record<string, unknown> | undefined =>
  typeof value === 'object' && value !== null && !Array.isArray(value) ? (value as Record<string, unknown>) : undefined

/**
 * What a push asks to show. The server sends a declarative push (`web_push: 8030`), which iOS handles without
 * the worker; every other browser hands the same JSON here. The `{ title, options }` shape is what a server
 * older than this worker sends.
 */
export function readPush(payload: unknown): PushContent | undefined {
  const body = record(payload)
  const declared = body?.web_push === 8030 ? record(body.notification) : undefined

  if (declared) {
    if (typeof declared.title !== 'string') return undefined
    const { title, app_badge: badge, ...options } = declared
    // the system's own click-through: the worker's is data.url
    delete options.navigate
    const count = typeof badge === 'string' && /^\d+$/.test(badge) ? Number(badge) : record(options.data)?.unreadCount
    return { title, options: options as NotificationOptions, unread: count }
  }

  if (typeof body?.title !== 'string') return undefined
  const options = record(body.options) ?? {}
  return { title: body.title, options: options as NotificationOptions, unread: record(options.data)?.unreadCount }
}
