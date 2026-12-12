import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flush, resetLog } from '@/lib/log'
import { capture } from '@/lib/sentry'
import { ApiError, api, call, setUnauthenticatedHandler, violationsOf } from './client'

// errors go to the SDK (a lazy chunk, replaced here), warnings to the API's log
vi.mock('@/lib/sentry', () => ({ capture: vi.fn() }))

function respond(status: number, body: unknown, url = 'https://localhost/api/web/tiers'): void {
  vi.stubGlobal(
    'fetch',
    vi.fn(async () => {
      const response = new Response(body === null ? null : JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } })
      Object.defineProperty(response, 'url', { value: url })
      return response
    }),
  )
}

beforeEach(() => {
  resetLog()
  vi.mocked(capture).mockReset()
  vi.spyOn(console, 'warn').mockImplementation(() => undefined)
  vi.spyOn(console, 'error').mockImplementation(() => undefined)
})

afterEach(() => {
  resetLog()
  vi.restoreAllMocks()
  vi.unstubAllGlobals()
  setUnauthenticatedHandler(() => {})
})

// what the SPA reported about itself, by the SDK (errors) or posted to the API's log (warnings)
async function reports(): Promise<Array<{ level: string; message: string; context: Record<string, string>; breadcrumbs: string[] }>> {
  await vi.dynamicImportSettled()
  flush()
  const fetchMock = fetch as unknown as ReturnType<typeof vi.fn>
  const sdk = vi.mocked(capture).mock.calls.map(([entry]) => ({ level: 'error', message: entry.text, context: entry.context, breadcrumbs: entry.breadcrumbs.map((c) => c.text) }))
  const relayed = fetchMock.mock.calls
    .filter(([url]) => url === '/api/web/client-logs')
    .flatMap(([, init]) => (JSON.parse((init as RequestInit).body as string) as { entries: never[] }).entries)
  return [...sdk, ...relayed]
}

describe('api client', () => {
  it('returns the typed body of a successful call', async () => {
    respond(200, { tiers: [] })
    expect(await call(api.GET('/api/web/tiers'))).toEqual({ tiers: [] })
  })

  it('throws an ApiError carrying status and problem body', async () => {
    respond(409, { code: 'turn_in_progress' })
    const error = await call(api.GET('/api/web/tiers')).catch((e) => e)
    expect(error).toBeInstanceOf(ApiError)
    expect(error.status).toBe(409)
    expect(error.code).toBe('turn_in_progress')
  })

  it('reads the stable code and the detail of a problem+json body', async () => {
    respond(409, { type: 'about:blank', title: 'An error occurred', status: 409, detail: 'The conversation is read-only.', code: 'read_only' })
    const error = await call(api.GET('/api/web/tiers')).catch((e) => e)
    expect(error.code).toBe('read_only')
    expect(error.message).toBe('The conversation is read-only.')
  })

  it('carries both the code and the violations of a 422', async () => {
    respond(422, { status: 422, detail: 'email: invalid', code: 'validation_failed', violations: [{ propertyPath: 'email', title: 'Invalid.' }] })
    const error = await call(api.GET('/api/web/tiers')).catch((e) => e)
    expect(error.code).toBe('validation_failed')
    expect(error.violations).toEqual({ email: ['Invalid.'] })
  })

  it('signs the user out on a 401', async () => {
    const handler = vi.fn()
    setUnauthenticatedHandler(handler)
    respond(401, { error: 'x' })
    await call(api.GET('/api/web/tiers')).catch(() => undefined)
    expect(handler).toHaveBeenCalledOnce()
  })

  it.each(['/api/web/me', '/api/web/login'])('ignores the 401 of %s, which would loop back into the guard', async (path) => {
    const handler = vi.fn()
    setUnauthenticatedHandler(handler)
    respond(401, { error: 'x' }, `https://localhost${path}`)
    await call(api.GET('/api/web/me')).catch(() => undefined)
    expect(handler).not.toHaveBeenCalled()
  })
})

describe('api client reporting', () => {
  it('reports a 5xx as an error, with the endpoint stripped of ids and the problem code', async () => {
    respond(500, { code: 'server_error' }, 'https://localhost/api/web/conversations/3f2b8c1e-aaaa-bbbb-cccc-1234567890ab/messages/42')
    await call(api.GET('/api/web/tiers')).catch(() => undefined)

    const [entry] = await reports()
    expect(entry).toMatchObject({ level: 'error', message: 'API 500 GET /api/web/conversations/:id/messages/:id', context: { status: '500', code: 'server_error' } })
  })

  it('does not report a business 4xx, which is the screen\'s own business', async () => {
    respond(422, { code: 'validation_failed' })
    await call(api.GET('/api/web/tiers')).catch(() => undefined)
    respond(404, { code: 'not_found' })
    await call(api.GET('/api/web/tiers')).catch(() => undefined)

    expect(await reports()).toEqual([])
  })

  it('reports a throttle and a cross-site refusal as warnings', async () => {
    respond(429, { code: 'too_many_requests' })
    await call(api.GET('/api/web/tiers')).catch(() => undefined)
    respond(403, { code: 'csrf' })
    await call(api.GET('/api/web/tiers')).catch(() => undefined)
    respond(403, { code: 'access_denied' })
    await call(api.GET('/api/web/tiers')).catch(() => undefined)

    expect((await reports()).map((e) => [e.level, e.message])).toEqual([
      ['warning', 'API throttled GET /api/web/tiers'],
      ['warning', 'API refused GET /api/web/tiers as cross-site'],
    ])
  })

  it('reports a request that got no answer, unless it was aborted', async () => {
    const fetchMock = vi.fn(async () => {
      throw new TypeError('Failed to fetch')
    })
    vi.stubGlobal('fetch', fetchMock)
    await call(api.GET('/api/web/tiers')).catch(() => undefined)

    const abort = new DOMException('aborted', 'AbortError')
    fetchMock.mockImplementation(async () => {
      throw abort
    })
    await call(api.GET('/api/web/search/palette', { params: { query: { q: 'x' } } })).catch(() => undefined)

    expect((await reports()).map((e) => e.message)).toEqual(['API unreachable GET /api/web/tiers: TypeError: Failed to fetch'])
  })

  it('keeps a trail of the answers for the next report', async () => {
    respond(200, { tiers: [] })
    await call(api.GET('/api/web/tiers'))
    respond(500, null)
    await call(api.GET('/api/web/tiers')).catch(() => undefined)

    expect((await reports())[0].breadcrumbs).toContain('GET /api/web/tiers 200')
  })
})

describe('violationsOf', () => {
  it('groups 422 violations per field, in snake_case', () => {
    const body = {
      violations: [
        { propertyPath: 'imapEncryption', title: 'bad' },
        { propertyPath: 'label', title: 'blank' },
        { propertyPath: 'label', title: 'short' },
        { title: 'general' },
      ],
    }
    expect(violationsOf(body)).toEqual({ imap_encryption: ['bad'], label: ['blank', 'short'], _: ['general'] })
  })

  it('tolerates a body without violations', () => {
    expect(violationsOf(null)).toEqual({})
    expect(violationsOf({ detail: 'x' })).toEqual({})
  })
})
