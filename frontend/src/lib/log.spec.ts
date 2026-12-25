import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { crumb, flush, log, resetLog, setLogLocation, setLogSession } from './log'
import { capture } from './sentry'

// the SDK is a lazy chunk, replaced here: what matters is what log.ts hands it, and what it does when the chunk fails
vi.mock('./sentry', () => ({ capture: vi.fn() }))
const captureMock = vi.mocked(capture)

interface Sent {
  entries: Array<{ level: string; message: string; stack?: string; route?: string; path?: string; context: Record<string, string>; breadcrumbs: string[] }>
}

const fetchMock = vi.fn()

const bodies = (): Sent[] => fetchMock.mock.calls.map(([, init]) => JSON.parse((init as RequestInit).body as string) as Sent)

beforeEach(() => {
  vi.useFakeTimers()
  resetLog()
  captureMock.mockReset()
  fetchMock.mockReset().mockResolvedValue(new Response(null, { status: 204 }))
  vi.stubGlobal('fetch', fetchMock)
  vi.spyOn(console, 'warn').mockImplementation(() => undefined)
  vi.spyOn(console, 'error').mockImplementation(() => undefined)
  vi.spyOn(console, 'info').mockImplementation(() => undefined)
  vi.spyOn(console, 'debug').mockImplementation(() => undefined)
})
afterEach(() => {
  vi.useRealTimers()
  vi.unstubAllGlobals()
  vi.restoreAllMocks()
})

describe('log', () => {
  it('keeps debug and info as a trail and sends nothing', () => {
    log.debug('opened the palette')
    log.info('route chat')
    vi.advanceTimersByTime(10_000)

    expect(fetchMock).not.toHaveBeenCalled()
  })

  it('batches warnings into one post after a short delay', () => {
    log.warn('slow answer', { status: 200 })
    log.warn('boom', { where: 'composer' }, new TypeError('x is undefined'))
    expect(fetchMock).not.toHaveBeenCalled()

    vi.advanceTimersByTime(2_000)

    expect(fetchMock).toHaveBeenCalledTimes(1)
    const [url, init] = fetchMock.mock.calls[0] as [string, RequestInit]
    expect(url).toBe('/api/web/client-logs')
    expect(init.method).toBe('POST')
    expect(init.keepalive).toBe(true)
    const [warning, error] = bodies()[0].entries
    expect(warning).toMatchObject({ level: 'warning', message: 'slow answer', context: { status: '200' } })
    expect(error).toMatchObject({ level: 'warning', message: 'boom: TypeError: x is undefined', context: { where: 'composer' } })
    expect(error.stack).toContain('TypeError')
  })

  it('posts nothing while nobody is signed in, and sends what waited once somebody is', () => {
    let signedIn = false
    setLogSession(() => signedIn)

    log.warn('The service worker could not be registered')
    vi.advanceTimersByTime(10_000)
    flush(true)
    expect(fetchMock).not.toHaveBeenCalled()

    signedIn = true
    log.warn('The stream closed')
    vi.advanceTimersByTime(2_000)

    expect(bodies()[0].entries.map((entry) => entry.message)).toEqual(['The service worker could not be registered', 'The stream closed'])
  })

  it('sends the trail that led to an entry, never the entry itself', () => {
    log.info('route chat')
    crumb('POST /api/web/conversations 200')
    log.warn('boom')

    vi.advanceTimersByTime(2_000)

    expect(bodies()[0].entries[0].breadcrumbs).toEqual(['info route chat', 'POST /api/web/conversations 200'])
  })

  it('keeps only the last twenty breadcrumbs', () => {
    for (let i = 0; i < 30; i++) crumb(`step ${i}`)
    log.warn('late')
    vi.advanceTimersByTime(2_000)

    const trail = bodies()[0].entries[0].breadcrumbs
    expect(trail).toHaveLength(20)
    expect(trail[0]).toBe('step 10')
  })

  it('says where the user was when the entry was written', () => {
    setLogLocation(() => ({ route: 'chat', path: '/chat/abc' }))
    log.warn('where')
    setLogLocation(() => ({ route: 'memory', path: '/memory' }))
    vi.advanceTimersByTime(2_000)

    expect(bodies()[0].entries[0]).toMatchObject({ route: 'chat', path: '/chat/abc' })
  })

  it('bounds what it sends: message, context size and empty values', () => {
    const context = Object.fromEntries(Array.from({ length: 15 }, (_, i) => [`k${i}`, `v${i}`]))
    log.warn('x'.repeat(500), { ...context, nothing: undefined, none: null })
    vi.advanceTimersByTime(2_000)

    const [entry] = bodies()[0].entries
    expect(entry.message).toHaveLength(300)
    expect(Object.keys(entry.context)).toHaveLength(10)
    expect(entry.context).not.toHaveProperty('nothing')
  })

  it('reports the same fault once a minute, not on every render', () => {
    for (let i = 0; i < 5; i++) log.warn('loop')
    vi.advanceTimersByTime(2_000)
    expect(bodies()[0].entries).toHaveLength(1)

    vi.advanceTimersByTime(60_000)
    log.warn('loop')
    vi.advanceTimersByTime(2_000)
    expect(bodies()[1].entries).toHaveLength(1)
  })

  it('posts at once when ten entries are waiting, and caps a session at twenty', () => {
    for (let i = 0; i < 10; i++) log.warn(`fault ${i}`)
    expect(fetchMock).toHaveBeenCalledTimes(1)
    expect(bodies()[0].entries).toHaveLength(10)

    for (let i = 10; i < 40; i++) log.warn(`fault ${i}`)
    vi.advanceTimersByTime(10_000)

    expect(bodies().reduce((sum, b) => sum + b.entries.length, 0)).toBe(20)
  })

  it('uses the beacon when the page is going away, and falls back on fetch if it refuses', () => {
    const beacon = vi.fn().mockReturnValueOnce(true).mockReturnValueOnce(false)
    vi.stubGlobal('navigator', { ...navigator, sendBeacon: beacon })

    log.warn('first')
    flush(true)
    log.warn('second')
    flush(true)

    expect(beacon).toHaveBeenCalledTimes(2)
    expect(beacon.mock.calls[0][0]).toBe('/api/web/client-logs')
    expect((beacon.mock.calls[0][1] as Blob).type).toBe('application/json')
    expect(fetchMock).toHaveBeenCalledTimes(1)
  })

  it('never throws, nor logs, when the post fails', async () => {
    fetchMock.mockRejectedValue(new Error('offline'))

    log.warn('boom')
    expect(() => vi.advanceTimersByTime(2_000)).not.toThrow()
    await vi.runAllTimersAsync()

    expect(fetchMock).toHaveBeenCalledTimes(1)
    expect(console.warn).toHaveBeenCalledTimes(1)
  })

  it('writes warnings and errors to the console', () => {
    log.warn('careful')
    log.error('broken', {}, new Error('why'))

    expect(console.warn).toHaveBeenCalledWith('careful', {})
    expect(console.error).toHaveBeenCalled()
  })

  describe('errors', () => {
    it('hands an error to the SDK with its cause, location and a timed trail, and posts nothing', async () => {
      setLogLocation(() => ({ route: 'chat', path: '/chat/abc' }))
      log.info('route chat')
      const error = new TypeError('x is undefined')
      log.error('Vue error', { source: 'vue', status: 500 }, error)
      await vi.dynamicImportSettled()
      vi.advanceTimersByTime(10_000)

      expect(captureMock).toHaveBeenCalledTimes(1)
      const [entry] = captureMock.mock.calls[0]
      expect(entry).toMatchObject({
        message: 'Vue error',
        text: 'Vue error: TypeError: x is undefined',
        error,
        route: 'chat',
        path: '/chat/abc',
        context: { source: 'vue', status: '500' },
      })
      expect(entry.breadcrumbs).toEqual([{ text: 'info route chat', at: expect.any(Number) }])
      expect(fetchMock).not.toHaveBeenCalled()
    })

    it('loads the SDK for an error only, never for a warning', async () => {
      log.warn('careful')
      await vi.dynamicImportSettled()

      expect(captureMock).not.toHaveBeenCalled()
    })

    it('falls back on the API log when the SDK cannot send', async () => {
      captureMock.mockImplementation(() => {
        throw new Error('chunk is gone')
      })

      log.error('boom', { source: 'window' }, new Error('x'))
      await vi.dynamicImportSettled()
      vi.advanceTimersByTime(2_000)

      expect(bodies()[0].entries[0]).toMatchObject({ level: 'error', message: 'boom: Error: x', context: { source: 'window' } })
    })

    it('counts an error against the session cap like any report', async () => {
      for (let i = 0; i < 30; i++) log.error(`fault ${i}`)
      await vi.dynamicImportSettled()

      expect(captureMock).toHaveBeenCalledTimes(20)
    })
  })
})
