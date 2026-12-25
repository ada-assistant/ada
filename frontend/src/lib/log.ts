// What the SPA says about itself. Breadcrumbs (the last things it did) stay in memory. An error goes
// to Sentry through the SDK (lib/sentry.ts, loaded on the first one, tunnelled by the API: no DSN
// and no extra origin in the CSP); a warning, and an error the SDK could not send, travel to the
// API as a plain log entry instead.

export type LogContext = Record<string, string | number | boolean | null | undefined>

interface Entry {
  level: 'warning' | 'error'
  message: string
  stack?: string
  route?: string
  path?: string
  release?: string
  context: Record<string, string>
  breadcrumbs: string[]
}

const ENDPOINT = '/api/web/client-logs'
const MAX_BREADCRUMBS = 20
// the API takes at most this many entries per request and refuses a longer message
const MAX_BATCH = 10
const MAX_SENT_PER_SESSION = 20
const DEDUPE_WINDOW_MS = 60_000
const FLUSH_DELAY_MS = 2_000

let breadcrumbs: Array<{ text: string; at: number }> = []
let queue: Entry[] = []
let sent = 0
let timer: ReturnType<typeof setTimeout> | undefined
const recent = new Map<string, number>()
let where: () => { route?: string; path: string } = () => ({ path: location.pathname })
let signedIn: () => boolean = () => true

const clip = (text: string, max: number): string => (text.length > max ? `${text.slice(0, max - 1)}…` : text)

/** Where the user is, asked when an entry is written: the router is not known to this module. */
export function setLogLocation(provider: () => { route?: string; path: string }): void {
  where = provider
}

/**
 * Whether somebody is signed in, asked before a post: the endpoint refuses anyone else, and a refusal that
 * comes back after a sign-in carries the cookie of the session it replaced, which signs the user out again.
 */
export function setLogSession(provider: () => boolean): void {
  signedIn = provider
}

/** A line of the trail sent along with the next warning or error; never leaves the browser on its own. */
export function crumb(text: string): void {
  breadcrumbs.push({ text: clip(text, 200), at: Date.now() })
  if (breadcrumbs.length > MAX_BREADCRUMBS) breadcrumbs.shift()
}

function describe(error: unknown): { name: string; message: string; stack?: string } | null {
  if (error === undefined || error === null) return null
  if (error instanceof Error) return { name: error.name, message: error.message, stack: error.stack }
  return { name: typeof error, message: String(error) }
}

function report(level: Entry['level'], message: string, context: LogContext, error: unknown): void {
  const cause = describe(error)
  const text = clip(cause ? `${message}: ${cause.name}: ${cause.message}` : message, 300)
  const stack = cause?.stack ? clip(cause.stack, 4000) : undefined

  // the same fault in a render loop must not become a flood: one report per minute per place
  const key = `${text}|${stack?.split('\n')[1] ?? ''}`
  const now = Date.now()
  const last = recent.get(key)
  if (last !== undefined && now - last < DEDUPE_WINDOW_MS) return
  if (recent.size > 50) recent.clear()
  recent.set(key, now)

  if (sent + queue.length >= MAX_SENT_PER_SESSION) return

  const flat: Record<string, string> = {}
  for (const [name, value] of Object.entries(context)) {
    if (value === undefined || value === null || Object.keys(flat).length >= 10) continue
    flat[clip(name, 40)] = clip(String(value), 200)
  }

  const { route, path } = where()
  const entry: Entry = {
    level,
    message: text,
    stack,
    route: route ? clip(route, 100) : undefined,
    path: clip(path ?? '', 200),
    release: import.meta.env.VITE_APP_RELEASE ? clip(String(import.meta.env.VITE_APP_RELEASE), 64) : undefined,
    context: flat,
    breadcrumbs: breadcrumbs.map((crumb) => crumb.text),
  }

  if (level === 'warning') {
    enqueue(entry)
    return
  }

  // the SDK is a lazy chunk: a stale deploy or no network makes the import fail, and the report must still leave
  const trail = [...breadcrumbs]
  sent++
  void import('./sentry')
    .then(({ capture }) => capture({ message: clip(message, 100), text, error, route: entry.route, path: entry.path ?? '', context: flat, breadcrumbs: trail }))
    .catch(() => {
      sent--
      enqueue(entry)
    })
}

function enqueue(entry: Entry): void {
  queue.push(entry)
  if (queue.length >= MAX_BATCH) flush()
  else if (timer === undefined) timer = setTimeout(() => flush(), FLUSH_DELAY_MS)
}

/** Sends what is queued; `beacon` is for a page being hidden, when a plain fetch may be cancelled. */
export function flush(beacon = false): void {
  clearTimeout(timer)
  timer = undefined
  // what is queued while signed out waits for the next flush
  if (queue.length === 0 || !signedIn()) return

  const batch = queue.splice(0, MAX_BATCH)
  sent += batch.length
  const body = JSON.stringify({ entries: batch })
  try {
    const queued = beacon && 'sendBeacon' in navigator && navigator.sendBeacon(ENDPOINT, new Blob([body], { type: 'application/json' }))
    // a plain fetch on purpose, never `api`: the reporter must not log (or loop on) its own failures
    if (!queued) void fetch(ENDPOINT, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body, keepalive: true }).catch(() => undefined)
  } catch {
    // a reporter never throws
  }
  if (queue.length > 0) timer = setTimeout(() => flush(), FLUSH_DELAY_MS)
}

/** Flushes when the page goes away, the last chance to say what happened. */
export function startLogFlush(): void {
  document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'hidden') flush(true)
  })
  window.addEventListener('pagehide', () => flush(true))
}

function emit(level: 'debug' | 'info' | 'warn' | 'error', message: string, context: LogContext, error?: unknown): void {
  // a reporter is never the reason something fails
  try {
    if (level === 'warn' || level === 'error') {
      console[level](message, context, ...(error === undefined ? [] : [error]))
      report(level === 'warn' ? 'warning' : 'error', message, context, error)
    } else if (import.meta.env.DEV) {
      console[level](message, context)
    }
    // after the report: an entry's own trail ends before it
    crumb(`${level} ${message}`)
  } catch {
    // nothing left to report it with
  }
}

export const log = {
  debug: (message: string, context: LogContext = {}) => emit('debug', message, context),
  info: (message: string, context: LogContext = {}) => emit('info', message, context),
  /** Something unexpected the user may not notice: goes to the API log, not to Sentry. */
  warn: (message: string, context: LogContext = {}, error?: unknown) => emit('warn', message, context, error),
  /** A broken screen or flow: a Sentry event, tunnelled by the API. */
  error: (message: string, context: LogContext = {}, error?: unknown) => emit('error', message, context, error),
}

/** Forgets everything; the module keeps state for the life of the page, so tests need a clean slate. */
export function resetLog(): void {
  clearTimeout(timer)
  timer = undefined
  breadcrumbs = []
  queue = []
  sent = 0
  recent.clear()
  where = () => ({ path: location.pathname })
  signedIn = () => true
}
