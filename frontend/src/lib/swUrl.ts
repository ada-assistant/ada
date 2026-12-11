/**
 * Where a notification click should land: the server sends absolute URLs of its own pages, anything
 * missing or pointing at another origin falls back to the app root.
 */
export function resolveClickUrl(raw: unknown, scope: string): string {
  const scopeUrl = new URL(scope)
  if (typeof raw !== 'string') return scopeUrl.href

  try {
    const target = new URL(raw, scopeUrl.origin)
    return target.origin === scopeUrl.origin ? target.href : scopeUrl.href
  } catch {
    return scopeUrl.href
  }
}
