import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h, ref } from 'vue'
import { mount } from '@vue/test-utils'
import type { MercureEvent } from '@/lib/events'
import { mercure } from './useMercure'
import { useReadMark } from './useReadMark'

let listener: ((e: MercureEvent) => void) | null = null

function setup(uuid: string | null = 'abc') {
  const id = ref(uuid)
  const wrapper = mount(defineComponent({ setup: () => (useReadMark(id), () => h('div')) }))
  return { wrapper, id }
}

const visibility = (state: 'visible' | 'hidden') => Object.defineProperty(document, 'visibilityState', { value: state, configurable: true })

beforeEach(() => {
  vi.useFakeTimers()
  visibility('visible')
  listener = null
  vi.spyOn(mercure, 'subscribe').mockImplementation((fn) => {
    listener = fn
    return () => undefined
  })
  vi.stubGlobal('fetch', vi.fn(async () => new Response(null, { status: 204 })))
  Object.defineProperty(navigator, 'sendBeacon', { value: vi.fn(() => true), configurable: true })
})
afterEach(() => {
  vi.useRealTimers()
  vi.unstubAllGlobals()
  vi.restoreAllMocks()
})

describe('useReadMark', () => {
  it('marks the conversation read after the debounce, once, however many frames arrive', () => {
    setup()
    vi.mocked(fetch).mockClear()
    for (let i = 0; i < 5; i++) listener?.({ type: 'assistant_update', conversation_id: 1, stream_id: 'a', content: 'x' })
    vi.advanceTimersByTime(999)
    expect(fetch).not.toHaveBeenCalled()
    vi.advanceTimersByTime(2)
    expect(fetch).toHaveBeenCalledTimes(1)
    expect(vi.mocked(fetch).mock.calls[0][0]).toBe('/api/web/conversations/abc/read')
  })

  it('flushes immediately on turn_complete', () => {
    setup()
    vi.mocked(fetch).mockClear()
    listener?.({ type: 'turn_complete', conversation_id: 1 })
    expect(fetch).toHaveBeenCalledTimes(1)
  })

  it('ignores a frame that arrives while the tab is hidden', () => {
    setup()
    vi.advanceTimersByTime(2000)
    vi.mocked(fetch).mockClear()
    visibility('hidden')
    listener?.({ type: 'turn_complete', conversation_id: 1 })
    vi.advanceTimersByTime(5000)
    expect(fetch).not.toHaveBeenCalled()
  })

  it('beacons the pending mark when the tab goes away', () => {
    setup()
    visibility('hidden')
    document.dispatchEvent(new Event('visibilitychange'))
    expect(navigator.sendBeacon).toHaveBeenCalledWith('/api/web/conversations/abc/read')
  })

  it('does nothing without a conversation', () => {
    setup(null)
    vi.advanceTimersByTime(5000)
    expect(fetch).not.toHaveBeenCalled()
  })
})
