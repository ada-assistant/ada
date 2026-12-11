/** A post-login target is accepted only when it is an in-app absolute path ("/chat/x", never "//host" or "/\host"). */
export function safeRedirect(value: unknown): string | null {
  if (typeof value !== 'string') return null
  // a browser drops tabs and line breaks from a URL: "/\t/host" would become "//host"
  // eslint-disable-next-line no-control-regex
  if (!value.startsWith('/') || value.startsWith('//') || /[\\\x00-\x1f\x7f]/.test(value)) return null
  return value
}
