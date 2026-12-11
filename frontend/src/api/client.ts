import createClient, { type Middleware } from 'openapi-fetch'
import { crumb, log } from '@/lib/log'
import type { paths } from './schema'

// problem+json carries the user-facing text in `detail`; `error` is the legacy `json_login` body and RFC 8628
function describe(status: number, body: unknown): string {
  const b = body as { detail?: unknown; error?: unknown; title?: unknown } | null
  for (const candidate of [b?.detail, b?.error, b?.title]) {
    if (typeof candidate === 'string' && candidate !== '') return candidate
  }
  return `HTTP ${status}`
}

export class ApiError extends Error {
  constructor(
    readonly status: number,
    readonly body: unknown,
  ) {
    // the message is set here, not through a getter: Error's own `message` property would shadow it
    super(describe(status, body))
  }

  get code(): string | null {
    const code = (this.body as { code?: unknown } | null)?.code
    return typeof code === 'string' ? code : null
  }

  /** 422 `violations[]` as `{ field: [messages] }`; a violation without a path lands under `_`. */
  get violations(): Record<string, string[]> {
    return violationsOf(this.body)
  }
}

// the denormalizer reports PHP parameter names (`imapEncryption`), the API speaks snake_case
const toSnake = (path: string) => path.replace(/[A-Z]/g, (c) => `_${c.toLowerCase()}`)

export function violationsOf(body: unknown): Record<string, string[]> {
  const out: Record<string, string[]> = {}
  const list = (body as { violations?: unknown } | null)?.violations
  if (!Array.isArray(list)) return out
  for (const v of list as Array<{ propertyPath?: string; title?: string; message?: string }>) {
    const field = v.propertyPath ? toSnake(v.propertyPath) : '_'
    ;(out[field] ??= []).push(v.title ?? v.message ?? '')
  }
  return out
}

let onUnauthenticated: () => void = () => {}

export function setUnauthenticatedHandler(handler: () => void): void {
  onUnauthenticated = handler
}

// /me is the router guard's own probe and /login (then /login/totp) answers 401 on bad credentials: reacting to
// either would loop back into the guard or swallow the form's own error
const SILENT_401 = ['/api/web/me', '/api/web/login', '/api/web/login/totp']

const unauthenticated: Middleware = {
  onResponse({ response }) {
    if (response.status === 401 && !SILENT_401.some((p) => new URL(response.url, location.origin).pathname === p)) {
      onUnauthenticated()
    }
  },
}

// ids stay out of what is reported: one entry per endpoint, not per conversation
const anonymize = (path: string): string => path.replace(/\/(?:[0-9a-f]{8}-[0-9a-f-]{27}|\d+)(?=\/|$)/gi, '/:id')

async function problemCode(response: Response): Promise<string | undefined> {
  try {
    const code = ((await response.clone().json()) as { code?: unknown }).code
    return typeof code === 'string' ? code : undefined
  } catch {
    return undefined
  }
}

// what the SPA reports of its own calls: a trail for every answer, and a report for the ones that
// point at a fault (a 5xx, a CSRF refusal, a throttle) — a business 4xx is the screen's own business
const observed: Middleware = {
  async onResponse({ request, response }) {
    const path = anonymize(new URL(response.url || request.url, location.origin).pathname)
    const where = { method: request.method, path, status: response.status }
    crumb(`${request.method} ${path} ${response.status}`)

    if (response.status >= 500) {
      log.error(`API ${response.status} ${request.method} ${path}`, { ...where, code: await problemCode(response) })
    } else if (response.status === 429) {
      log.warn(`API throttled ${request.method} ${path}`, where)
    } else if (response.status === 403) {
      const code = await problemCode(response)
      if (code === 'csrf') log.warn(`API refused ${request.method} ${path} as cross-site`, { ...where, code })
    }
  },
  onError({ request, error }) {
    // an abort is the caller's own doing; offline is the user's, and the offline page says so
    if ((error as Error | undefined)?.name === 'AbortError') return
    const path = anonymize(new URL(request.url, location.origin).pathname)
    if (navigator.onLine === false) crumb(`${request.method} ${path} offline`)
    else log.warn(`API unreachable ${request.method} ${path}`, { method: request.method, path }, error)
  },
}

// resolved at call time so a stubbed global fetch (tests) is honoured
export const api = createClient<paths>({ baseUrl: '', headers: { Accept: 'application/json' }, fetch: (request) => fetch(request) })
api.use(unauthenticated)
api.use(observed)

interface Settled<T> {
  data?: T
  error?: unknown
  response: Response
}

/** Resolves with the typed body, or throws an ApiError carrying status and problem+json body. */
export async function call<T>(request: Promise<Settled<T>>): Promise<T> {
  const { data, error, response } = await request
  if (!response.ok) throw new ApiError(response.status, error ?? null)
  return data as T
}
