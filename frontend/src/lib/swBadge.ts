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
