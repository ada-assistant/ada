import { describe, expect, it, vi } from 'vitest'
import { applyBadge } from './swBadge'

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
