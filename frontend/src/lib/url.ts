/** An external link is rendered only when it is http(s): a source's reference is model output, never trusted. */
export function safeHttpUrl(value: string): string | null {
  try {
    const url = new URL(value)
    return url.protocol === 'http:' || url.protocol === 'https:' ? url.toString() : null
  } catch {
    return null
  }
}

export function hostOf(value: string): string {
  try {
    return new URL(value).hostname
  } catch {
    return value
  }
}

/** A feed's address without its scheme: "lemonde.fr/rss/une.xml". */
export function feedHost(url: string): string {
  try {
    const { host, pathname, search } = new URL(url)
    return `${host}${pathname === '/' ? '' : pathname}${search}`
  } catch {
    return url
  }
}

// second-level public suffixes worth knowing: "bbc.co.uk" is "bbc", not "co"
const SECOND_LEVEL = new Set(['co', 'com', 'org', 'net', 'gov', 'gouv', 'ac', 'edu'])

/** A site's short name for a chip: "huggingface.co" → "huggingface", "fr.wikipedia.org" → "wikipedia". */
export function siteName(host: string): string {
  const labels = host
    .toLowerCase()
    .replace(/^www\./, '')
    .split('.')
    .filter(Boolean)
  if (labels.length <= 1) return labels[0] ?? host
  const tld = labels.length >= 3 && SECOND_LEVEL.has(labels[labels.length - 2]) && labels[labels.length - 1].length === 2 ? 2 : 1
  return labels[labels.length - tld - 1]
}

/** The short site name of a source; the host is missing on rows saved before it was stored. */
export const siteOf = (source: { host?: string; reference: string }): string => siteName(source.host || hostOf(source.reference))
