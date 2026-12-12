import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { parseEvent } from '@/lib/events'
import { resetLog } from '@/lib/log'

class FakeEventSource {
  static instances: FakeEventSource[] = []
  static CLOSED = 2
  static CONNECTING = 0
  readyState = 1
  onopen: (() => void) | null = null
  onmessage: ((m: { data: string }) => void) | null = null
  onerror: (() => void) | null = null
  closed = false
  constructor(
    readonly url: string,
    readonly init: { withCredentials: boolean },
  ) {
    FakeEventSource.instances.push(this)
  }
  close(): void {
    this.closed = true
    this.readyState = 2
  }
}

const fetchMock = vi.fn()

async function load() {
  vi.resetModules()
  return (await import('./useMercure')).mercure
}

beforeEach(() => {
  resetLog()
  vi.spyOn(console, 'warn').mockImplementation(() => undefined)
  FakeEventSource.instances = []
  vi.stubGlobal('EventSource', FakeEventSource)
  // the logger posts what it reports (a closed stream, a dropped frame): never to a real network
  vi.stubGlobal('fetch', fetchMock.mockReset().mockResolvedValue(new Response(null, { status: 204 })))
  vi.useFakeTimers()
})
afterEach(() => {
  resetLog()
  vi.restoreAllMocks()
  vi.useRealTimers()
  vi.unstubAllGlobals()
})

describe('mercure connection', () => {
  it('does not reach for a hub on another origin, and says which host is misconfigured', async () => {
    const error = vi.spyOn(console, 'error').mockImplementation(() => undefined)
    const mercure = await load()

    mercure.connect('https://elsewhere.example/.well-known/mercure', ['user/1'], [], async () => undefined)

    expect(FakeEventSource.instances).toHaveLength(0)
    expect(error).toHaveBeenCalledWith(expect.stringContaining('ADA_DOMAIN'), expect.objectContaining({ hub_host: 'elsewhere.example' }))
  })

  it('survives a browser that refuses to open the stream', async () => {
    const error = vi.spyOn(console, 'error').mockImplementation(() => undefined)
    vi.stubGlobal(
      'EventSource',
      class {
        static CLOSED = 2
        constructor() {
          throw new DOMException('The operation is insecure.', 'SecurityError')
        }
      },
    )
    const mercure = await load()

    expect(() => mercure.connect('/.well-known/mercure', ['user/1'], [], async () => undefined)).not.toThrow()
    expect(error).toHaveBeenCalledWith('The realtime stream could not be opened', {}, expect.any(DOMException))
  })

  it('opens one credentialed EventSource carrying every topic', async () => {
    const mercure = await load()
    mercure.connect('/.well-known/mercure', ['user/1'], ['user/1/conversation/:id/events'], async () => undefined)
    expect(FakeEventSource.instances).toHaveLength(1)
    const [source] = FakeEventSource.instances
    expect(source.init.withCredentials).toBe(true)
    const params = new URL(source.url, 'https://localhost').searchParams
    expect(params.getAll('match')).toEqual(['user/1'])
    expect(params.getAll('match_urlpattern')).toEqual(['user/1/conversation/:id/events'])
    expect(params.has('topic')).toBe(false)
  })

  it('does not open a second connection for the same topics', async () => {
    const mercure = await load()
    mercure.connect('/hub', ['a'], [], async () => undefined)
    mercure.connect('/hub', ['a'], [], async () => undefined)
    expect(FakeEventSource.instances).toHaveLength(1)
  })

  it('dispatches JSON events and ignores unknown types and non-JSON data', async () => {
    const mercure = await load()
    const seen = vi.fn()
    mercure.subscribe(seen)
    mercure.connect('/hub', ['a'], [], async () => undefined)
    const [source] = FakeEventSource.instances
    source.onmessage?.({ data: JSON.stringify({ type: 'something_else' }) })
    source.onmessage?.({ data: 'not json' })
    source.onmessage?.({ data: JSON.stringify({ type: 'typing', conversation_id: 3 }) })
    expect(seen).toHaveBeenCalledOnce()
    expect(seen).toHaveBeenCalledWith({ type: 'typing', conversation_id: 3 })
  })

  it('tells listeners about a reconnection but not about the first open', async () => {
    const mercure = await load()
    const reopened = vi.fn()
    mercure.onReopen(reopened)
    mercure.connect('/hub', ['a'], [], async () => undefined)
    const [source] = FakeEventSource.instances
    source.onopen?.()
    expect(reopened).not.toHaveBeenCalled()
    source.onopen?.()
    expect(reopened).toHaveBeenCalledOnce()
  })

  it('renews the session cookie before reopening a source the hub closed (expired cookie)', async () => {
    const mercure = await load()
    const refresh = vi.fn(async () => undefined)
    mercure.connect('/hub', ['a'], [], refresh)
    const [source] = FakeEventSource.instances
    source.readyState = 2
    source.onerror?.()
    expect(FakeEventSource.instances).toHaveLength(1)
    await vi.advanceTimersByTimeAsync(3100)
    expect(refresh).toHaveBeenCalledOnce()
    expect(FakeEventSource.instances).toHaveLength(2)
  })

  it('reports a closed stream, and keeps going when the session refresh itself fails', async () => {
    const mercure = await load()
    const refresh = vi.fn(async () => {
      throw new Error('offline')
    })
    mercure.connect('/hub', ['a'], [], refresh)
    FakeEventSource.instances[0].readyState = 2
    FakeEventSource.instances[0].onerror?.()
    await vi.advanceTimersByTimeAsync(3100)

    // still reopened: a failed refresh must not leave the app without realtime for good
    expect(FakeEventSource.instances).toHaveLength(2)
    // load() reset the module registry: the logger the connection wrote to is the one imported after it
    ;(await import('@/lib/log')).flush()
    const messages = fetchMock.mock.calls.flatMap(([, init]) => (JSON.parse((init as RequestInit).body as string) as { entries: Array<{ message: string }> }).entries.map((e) => e.message))
    expect(messages).toEqual(expect.arrayContaining(['The Mercure stream closed; refreshing the session before reconnecting', expect.stringContaining('Refreshing the session before reconnecting to Mercure failed')]))
  })

  it('leaves the browser to retry a source that is merely reconnecting', async () => {
    const mercure = await load()
    const refresh = vi.fn(async () => undefined)
    mercure.connect('/hub', ['a'], [], refresh)
    FakeEventSource.instances[0].readyState = 0
    FakeEventSource.instances[0].onerror?.()
    await vi.advanceTimersByTimeAsync(5000)
    expect(refresh).not.toHaveBeenCalled()
    expect(FakeEventSource.instances).toHaveLength(1)
  })

  it('stops delivering after close()', async () => {
    const mercure = await load()
    mercure.connect('/hub', ['a'], [], async () => undefined)
    mercure.close()
    expect(FakeEventSource.instances[0].closed).toBe(true)
  })
})

describe('parseEvent', () => {
  it('accepts every documented type', () => {
    for (const type of ['user_message', 'typing', 'typing_cleared', 'assistant_start', 'assistant_update', 'assistant_final', 'assistant_removed', 'error', 'approval_request', 'approval_removed', 'turn_complete', 'conversation_compacted', 'conversation_updated', 'conversation_activity', 'conversation_removed']) {
      expect(parseEvent(JSON.stringify({ type })), type).not.toBeNull()
    }
  })

  it.each(['', 'null', '42', '"str"', '[]', '{}', '{"type":1}'])('rejects %j', (data) => expect(parseEvent(data)).toBeNull())
})
