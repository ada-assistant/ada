import { beforeEach, describe, expect, it, vi } from 'vitest'

interface Sent {
  url: string
  event: Record<string, any> // eslint-disable-line @typescript-eslint/no-explicit-any
}

const sent: Sent[] = []

// the setup file replaces this module for every other spec
vi.unmock('./sentry')

// the real client and scope, a transport that keeps what it is asked to send
vi.mock('@sentry/browser', async (original) => ({
  ...(await original<typeof import('@sentry/browser')>()),
  makeFetchTransport: (options: { url: string }) => ({
    send: async (envelope: unknown[]) => {
      const items = envelope[1] as Array<[{ type: string }, Record<string, unknown>]>
      for (const [header, payload] of items) if (header.type === 'event') sent.push({ url: options.url, event: payload })
      return {}
    },
    flush: async () => true,
  }),
}))

import { capture, resetSentry, type Capture } from './sentry'

const entry = (over: Partial<Capture> = {}): Capture => ({
  message: 'Vue error',
  text: 'Vue error: TypeError: x is undefined',
  error: new TypeError('x is undefined'),
  route: 'chat',
  path: '/chat/abc',
  context: { source: 'vue', component: 'Composer' },
  breadcrumbs: [{ text: 'route chat', at: 1_765_540_000_000 }],
  ...over,
})

beforeEach(() => {
  sent.length = 0
  resetSentry()
})

describe('sentry', () => {
  it('sends an Error as a typed exception with frames, tags, path and a timed trail, through the tunnel', async () => {
    capture(entry())
    await vi.waitFor(() => expect(sent).toHaveLength(1))

    const { url, event } = sent[0]
    expect(url).toBe('/api/web/client-envelope')
    expect(event.level).toBe('error')
    expect(event.exception.values[0]).toMatchObject({ type: 'TypeError', value: 'x is undefined' })
    expect(event.exception.values[0].stacktrace.frames.length).toBeGreaterThan(0)
    expect(event.tags).toMatchObject({ route: 'chat', source: 'vue', component: 'Composer', where: 'Vue error' })
    expect(event.request.url).toBe('/chat/abc')
    expect(event.breadcrumbs).toEqual([expect.objectContaining({ message: 'route chat', timestamp: 1_765_540_000 })])
  })

  it('sends what is not an Error as a message', async () => {
    capture(entry({ error: 'a string was thrown', text: 'Uncaught error: string: a string was thrown' }))
    await vi.waitFor(() => expect(sent).toHaveLength(1))

    expect(sent[0].event.message).toBe('Uncaught error: string: a string was thrown')
  })

  it('adds nothing of its own: no automatic breadcrumb, no user, no session', async () => {
    document.body.click()
    console.info('noise')
    capture(entry({ breadcrumbs: [] }))
    await vi.waitFor(() => expect(sent).toHaveLength(1))

    expect(sent[0].event.breadcrumbs ?? []).toEqual([])
    expect(sent[0].event.user).toBeUndefined()
  })
})
