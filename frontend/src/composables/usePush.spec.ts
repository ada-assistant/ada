import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { urlBase64ToUint8Array, usePush } from './usePush'

const subscription = {
  endpoint: 'https://push.test/abc',
  toJSON: () => ({ endpoint: 'https://push.test/abc', keys: { p256dh: 'p', auth: 'a' } }),
  unsubscribe: vi.fn(async () => true),
}
const pushManager = { getSubscription: vi.fn(async () => null as unknown), subscribe: vi.fn(async () => subscription) }

function stubBrowser(registered = true) {
  Object.defineProperty(navigator, 'serviceWorker', { value: { getRegistration: async () => (registered ? { pushManager } : undefined) }, configurable: true })
  vi.stubGlobal('PushManager', Object.assign(function PushManager() {}, { supportedContentEncodings: ['aes128gcm'] }))
  vi.stubGlobal('Notification', Object.assign(function Notification() {}, { permission: 'default', requestPermission: vi.fn(async () => 'granted') }))
}

beforeEach(() => {
  pushManager.getSubscription.mockResolvedValue(null)
  vi.stubGlobal('fetch', vi.fn(async () => new Response(null, { status: 204 })))
})
afterEach(() => {
  vi.unstubAllGlobals()
  vi.clearAllMocks()
})

describe('urlBase64ToUint8Array', () => {
  it('decodes the url-safe base64 of a VAPID key, padding included', () => {
    expect(Array.from(urlBase64ToUint8Array('AQID_-4'))).toEqual([1, 2, 3, 255, 238])
  })
})

describe('usePush', () => {
  it('reports unsupported without a registered worker', async () => {
    stubBrowser(false)
    const push = usePush()
    await push.refresh()
    expect(push.permission.value).toBe('unsupported')
    expect(await push.subscribe('AQID')).toBe(false)
    expect(fetch).not.toHaveBeenCalled()
  })

  it('is not ready before its first look at the browser, and is after it, supported or not', async () => {
    stubBrowser(false)
    // the flag is module state: a fresh copy is the only one that has never looked
    vi.resetModules()
    const push = (await import('./usePush')).usePush()
    const pending = push.refresh()
    expect(push.ready.value).toBe(false)
    await pending
    expect(push.ready.value).toBe(true)
  })

  it('subscribes through the worker and tells the server', async () => {
    stubBrowser()
    const push = usePush()
    expect(await push.subscribe('AQID')).toBe(true)

    expect(pushManager.subscribe).toHaveBeenCalledWith(expect.objectContaining({ userVisibleOnly: true }))
    const request = vi.mocked(fetch).mock.calls[0][0] as Request
    expect(new URL(request.url).pathname).toBe('/api/web/push/subscribe')
    expect(await request.json()).toEqual({ endpoint: 'https://push.test/abc', keys: { p256dh: 'p', auth: 'a' }, supportedContentEncodings: ['aes128gcm'] })
    expect(push.subscribed.value).toBe(true)
  })

  it('does not subscribe when the permission is denied', async () => {
    stubBrowser()
    vi.mocked(Notification.requestPermission).mockResolvedValue('denied')
    const push = usePush()
    expect(await push.subscribe('AQID')).toBe(false)
    expect(pushManager.subscribe).not.toHaveBeenCalled()
  })

  it('unsubscribes on the server, then in the browser', async () => {
    stubBrowser()
    pushManager.getSubscription.mockResolvedValue(subscription)
    const push = usePush()
    await push.unsubscribe()

    const request = vi.mocked(fetch).mock.calls[0][0] as Request
    expect(new URL(request.url).pathname).toBe('/api/web/push/unsubscribe')
    expect(await request.json()).toEqual({ endpoint: 'https://push.test/abc' })
    expect(subscription.unsubscribe).toHaveBeenCalled()
    expect(push.subscribed.value).toBe(false)
  })
  describe('resync', () => {
    const KEY = 'AQID'
    const bound = (bytes: number[]) => ({ ...subscription, options: { applicationServerKey: new Uint8Array(bytes).buffer } })

    it('tells the server again about a subscription the browser kept', async () => {
      stubBrowser()
      ;(Notification as unknown as { permission: string }).permission = 'granted'
      pushManager.getSubscription.mockResolvedValue(bound([1, 2, 3]))
      const push = usePush()

      await push.resync(KEY)

      expect(pushManager.subscribe).not.toHaveBeenCalled()
      const [request] = vi.mocked(fetch).mock.calls[0] as [Request]
      expect(new URL(request.url).pathname).toBe('/api/web/push/subscribe')
      expect(push.subscribed.value).toBe(true)
    })

    it('replaces a subscription made for another VAPID key', async () => {
      stubBrowser()
      ;(Notification as unknown as { permission: string }).permission = 'granted'
      pushManager.getSubscription.mockResolvedValue(bound([9, 9, 9]))

      await usePush().resync(KEY)

      expect(subscription.unsubscribe).toHaveBeenCalledTimes(1)
      expect(pushManager.subscribe).toHaveBeenCalledTimes(1)
      expect(fetch).toHaveBeenCalledTimes(1)
    })

    it('never asks for a permission nor subscribes a browser that is not', async () => {
      stubBrowser()
      await usePush().resync(KEY)
      ;(Notification as unknown as { permission: string }).permission = 'granted'
      await usePush().resync(KEY)

      expect(Notification.requestPermission).not.toHaveBeenCalled()
      expect(pushManager.subscribe).not.toHaveBeenCalled()
      expect(fetch).not.toHaveBeenCalled()
    })
  })
})
