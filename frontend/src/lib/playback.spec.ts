import { afterEach, describe, expect, it, vi } from 'vitest'
import { formatBytes, formatDuration, pauseOthers } from './playback'

describe('formatDuration', () => {
  it('prints minutes and zero-padded seconds', () => {
    expect(formatDuration(0)).toBe('0:00')
    expect(formatDuration(7.9)).toBe('0:07')
    expect(formatDuration(83)).toBe('1:23')
    expect(formatDuration(3600)).toBe('60:00')
  })

  it('falls back to zero for an unknown length', () => {
    expect(formatDuration(Number.NaN)).toBe('0:00')
    expect(formatDuration(Number.POSITIVE_INFINITY)).toBe('0:00')
    expect(formatDuration(-3)).toBe('0:00')
  })
})

describe('pauseOthers', () => {
  afterEach(() => {
    document.body.innerHTML = ''
  })

  it('pauses the other players that are playing, never the current one', () => {
    document.body.innerHTML = '<audio id="a"></audio><video id="v"></video><audio id="c"></audio><audio id="idle"></audio>'
    const el = (id: string) => document.getElementById(id) as HTMLMediaElement
    for (const id of ['a', 'v', 'c']) {
      const media = el(id)
      Object.defineProperty(media, 'paused', { value: false })
      media.pause = vi.fn()
    }
    el('idle').pause = vi.fn()

    pauseOthers(el('c'))

    expect(el('a').pause).toHaveBeenCalledOnce()
    expect(el('v').pause).toHaveBeenCalledOnce()
    expect(el('c').pause).not.toHaveBeenCalled()
    expect(el('idle').pause).not.toHaveBeenCalled()
  })
})

describe('formatBytes', () => {
  it('picks the unit', () => {
    expect(formatBytes(512)).toBe('512 B')
    expect(formatBytes(1536)).toBe('1.5 kB')
    expect(formatBytes(20 * 1024)).toBe('20 kB')
    expect(formatBytes(3 * 1024 * 1024)).toBe('3.0 MB')
  })
})
