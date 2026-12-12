import { ref } from 'vue'
import { api, call } from '@/api/client'

export function urlBase64ToUint8Array(value: string): Uint8Array<ArrayBuffer> {
  const padded = value + '='.repeat((4 - (value.length % 4)) % 4)
  const raw = atob(padded.replace(/-/g, '+').replace(/_/g, '/'))
  return Uint8Array.from(raw, (char) => char.charCodeAt(0))
}

const permission = ref<NotificationPermission | 'unsupported'>('unsupported')
const subscribed = ref(false)
// false until the first refresh has read the browser's state: a switch drawn before it would flip right after
const ready = ref(false)

const hasApis = () => 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window

// no registration in dev (the worker is production-only), so there is nothing to subscribe through
async function registration(): Promise<ServiceWorkerRegistration | undefined> {
  return hasApis() ? navigator.serviceWorker.getRegistration() : undefined
}

const sameBytes = (a: Uint8Array, b: Uint8Array): boolean => a.length === b.length && a.every((byte, i) => byte === b[i])

async function register(sub: PushSubscription): Promise<void> {
  const { endpoint, keys } = sub.toJSON() as { endpoint: string; keys: { p256dh: string; auth: string } }
  await call(api.POST('/api/web/push/subscribe', { body: { endpoint, keys, supportedContentEncodings: PushManager.supportedContentEncodings as string[] } }))
}

export function usePush() {
  async function refresh(): Promise<void> {
    try {
      const reg = await registration()
      if (!reg) {
        permission.value = 'unsupported'
        subscribed.value = false
        return
      }
      permission.value = Notification.permission
      subscribed.value = (await reg.pushManager.getSubscription()) !== null
    } finally {
      ready.value = true
    }
  }

  /** Resolves true once the browser is subscribed and the server knows about it. */
  async function subscribe(vapidPublicKey: string): Promise<boolean> {
    const reg = await registration()
    if (!reg) return false

    const result = await Notification.requestPermission()
    permission.value = result
    if (result !== 'granted') return false

    const sub = await reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: urlBase64ToUint8Array(vapidPublicKey) })
    await register(sub)
    subscribed.value = true
    return true
  }

  /**
   * Puts the server back in step with a browser that is already subscribed. The browser keeps its
   * subscription whatever happens to the server: a rebuilt database has forgotten it, and one made
   * for another VAPID key is refused by the push service for good.
   */
  async function resync(vapidPublicKey: string): Promise<void> {
    const reg = await registration()
    if (!reg || Notification.permission !== 'granted') return
    let sub = await reg.pushManager.getSubscription()
    if (!sub) return

    const key = urlBase64ToUint8Array(vapidPublicKey)
    const boundTo = sub.options?.applicationServerKey
    if (boundTo && !sameBytes(new Uint8Array(boundTo), key)) {
      await sub.unsubscribe()
      sub = await reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: key })
    }
    await register(sub)
    subscribed.value = true
  }

  async function unsubscribe(): Promise<void> {
    const sub = await (await registration())?.pushManager.getSubscription()
    if (!sub) {
      subscribed.value = false
      return
    }
    await call(api.POST('/api/web/push/unsubscribe', { body: { endpoint: sub.endpoint } }))
    await sub.unsubscribe()
    subscribed.value = false
  }

  return { permission, subscribed, ready, refresh, subscribe, resync, unsubscribe }
}
