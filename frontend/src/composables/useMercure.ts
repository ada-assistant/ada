import { type MercureEvent, parseEvent } from '@/lib/events'
import { crumb, log } from '@/lib/log'

type Listener = (event: MercureEvent) => void

const RECONNECT_DELAY = 3000

// one EventSource for the whole session, carrying every topic; `Last-Event-ID` makes the browser
// replay what it missed after a drop (replay is idempotent: updates carry the accumulated text)
class MercureConnection {
  private source: EventSource | null = null
  private listeners = new Set<Listener>()
  private reopenListeners = new Set<() => void>()
  private reconnectTimer: ReturnType<typeof setTimeout> | undefined
  private url: string | null = null
  private opened = false

  connect(hubUrl: string, topics: string[], patterns: string[], refreshSession: () => Promise<unknown>): void {
    const url = new URL(hubUrl, location.origin)
    for (const topic of topics) url.searchParams.append('match', topic)
    for (const pattern of patterns) url.searchParams.append('match_urlpattern', pattern)
    if (this.url === url.toString() && this.source?.readyState !== EventSource.CLOSED) return

    this.close()
    this.url = url.toString()
    this.open(refreshSession)
  }

  private open(refreshSession: () => Promise<unknown>): void {
    if (!this.url) return
    const source = new EventSource(this.url, { withCredentials: true })
    this.source = source

    source.onopen = () => {
      // a reconnection (not the first open) may have missed frames beyond what the hub replays
      if (this.opened) {
        crumb('mercure reconnected')
        this.reopenListeners.forEach((fn) => fn())
      }
      this.opened = true
    }
    source.onmessage = (message: MessageEvent<string>) => {
      const event = parseEvent(message.data)
      if (event) this.listeners.forEach((fn) => fn(event))
    }
    source.onerror = () => {
      // the browser retries on its own while CONNECTING; a CLOSED source (e.g. an expired cookie
      // answered 401) needs a new cookie from /me first
      if (source.readyState !== EventSource.CLOSED) {
        crumb('mercure error, the browser is retrying')
        return
      }
      log.warn('The Mercure stream closed; refreshing the session before reconnecting', { delay_ms: RECONNECT_DELAY, was_open: this.opened })
      this.reconnectTimer = setTimeout(() => {
        refreshSession()
          .catch((error: unknown) => log.warn('Refreshing the session before reconnecting to Mercure failed', {}, error))
          .finally(() => this.open(refreshSession))
      }, RECONNECT_DELAY)
    }
  }

  close(): void {
    clearTimeout(this.reconnectTimer)
    this.source?.close()
    this.source = null
    this.url = null
    this.opened = false
  }

  subscribe(listener: Listener): () => void {
    this.listeners.add(listener)
    return () => this.listeners.delete(listener)
  }

  onReopen(listener: () => void): () => void {
    this.reopenListeners.add(listener)
    return () => this.reopenListeners.delete(listener)
  }
}

export const mercure = new MercureConnection()

export function useMercure() {
  return { subscribe: mercure.subscribe.bind(mercure), onReopen: mercure.onReopen.bind(mercure) }
}
