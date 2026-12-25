import { describe, expect, it, vi } from 'vitest'
import { applyBadge, readPush } from './swBadge'

const nav = () => ({ setAppBadge: vi.fn().mockResolvedValue(undefined), clearAppBadge: vi.fn().mockResolvedValue(undefined) })

describe('applyBadge', () => {
  it('sets the badge to a positive count', async () => {
    const n = nav()
    const report = vi.fn()
    await applyBadge(n, 3, report)
    expect(n.setAppBadge).toHaveBeenCalledWith(3)
    expect(report).not.toHaveBeenCalled()
  })

  it('clears it at zero', async () => {
    const n = nav()
    await applyBadge(n, 0, vi.fn())
    expect(n.clearAppBadge).toHaveBeenCalled()
    expect(n.setAppBadge).not.toHaveBeenCalled()
  })

  it('reports a payload without a count', async () => {
    const n = nav()
    const report = vi.fn()
    await applyBadge(n, undefined, report)
    expect(report).toHaveBeenCalledWith('push without a numeric unreadCount')
    expect(n.setAppBadge).not.toHaveBeenCalled()
  })

  it('reports a missing Badging API', async () => {
    const report = vi.fn()
    await applyBadge({}, 2, report)
    expect(report).toHaveBeenCalledWith('Badging API unavailable in the service worker')
  })

  it('reports a refusal by name only', async () => {
    const n = { setAppBadge: vi.fn().mockRejectedValue(new DOMException('secret detail', 'NotAllowedError')), clearAppBadge: vi.fn() }
    const report = vi.fn()
    await applyBadge(n, 2, report)
    expect(report).toHaveBeenCalledWith('app badge refused: NotAllowedError')
  })
})

describe('readPush', () => {
  const data = { url: '/chat/abc', unreadCount: 2 }

  it('reads a declarative push and keeps what the system alone uses out of the options', () => {
    const push = readPush({
      web_push: 8030,
      notification: { title: 'Title', navigate: 'https://ada.test/chat/abc', app_badge: '2', body: 'Body', data },
      title: 'Title',
      options: { body: 'Body', data },
    })
    expect(push).toEqual({ title: 'Title', options: { body: 'Body', data }, unread: 2 })
  })

  it('falls back to the count of the data when app_badge is unreadable', () => {
    const push = readPush({ web_push: 8030, notification: { title: 'Title', navigate: '/', app_badge: 'many', data } })
    expect(push?.unread).toBe(2)
  })

  it('reads the shape that came before the declarative one', () => {
    expect(readPush({ title: 'Title', options: { body: 'Body', data } })).toEqual({ title: 'Title', options: { body: 'Body', data }, unread: 2 })
    expect(readPush({ title: 'Title' })).toEqual({ title: 'Title', options: {}, unread: undefined })
  })

  it('shows nothing for a payload without a title', () => {
    expect(readPush({ web_push: 8030, notification: { body: 'Body' } })).toBeUndefined()
    expect(readPush('text')).toBeUndefined()
    expect(readPush(null)).toBeUndefined()
  })
})
