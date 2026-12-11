import { mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h } from 'vue'
import { KEYBOARD_CHANGE, useViewport } from './useViewport'

const viewport = { height: 812, offsetTop: 0, scale: 1, addEventListener: vi.fn(), removeEventListener: vi.fn() }
const root = document.documentElement
let field: HTMLTextAreaElement

const Probe = defineComponent({ setup: () => (useViewport(), () => h('div')) })

// mounted on a calm screen (the base height is read there), then the keyboard comes up and the viewport reports it
function raise(state: Partial<typeof viewport>, focused = true): void {
  Object.assign(viewport, { height: 812, offsetTop: 0, scale: 1 })
  field.blur()
  mount(Probe)
  Object.assign(viewport, state)
  if (focused) field.focus()
  viewport.addEventListener.mock.calls.find(([type]) => type === 'resize')?.[1]()
}

beforeEach(() => {
  vi.stubGlobal('matchMedia', () => ({ matches: true }))
  vi.stubGlobal('visualViewport', viewport)
  Object.defineProperty(window, 'innerHeight', { configurable: true, value: 812 })
  vi.stubGlobal('requestAnimationFrame', (cb: () => void) => (cb(), 0))
  viewport.addEventListener.mockClear()
  window.scrollTo = vi.fn() as unknown as typeof window.scrollTo
  field = document.body.appendChild(document.createElement('textarea'))
})
afterEach(() => {
  field.remove()
  root.classList.remove('keyboard-open')
  root.style.removeProperty('--app-height')
  root.style.removeProperty('--keyboard-inset')
  vi.unstubAllGlobals()
})

describe('useViewport', () => {
  it('sees the keyboard even when iOS panned the visual viewport down by its height', () => {
    raise({ height: 420, offsetTop: 390 })
    expect(root.classList.contains('keyboard-open')).toBe(true)
    expect(root.style.getPropertyValue('--app-height')).toBe('420px')
    expect(window.scrollTo).toHaveBeenCalledWith(0, 0)
  })

  it('announces the keyboard coming and going, and only that', () => {
    const changed = vi.fn()
    window.addEventListener(KEYBOARD_CHANGE, changed)
    raise({ height: 420, offsetTop: 390 })
    expect(changed).toHaveBeenCalledTimes(1)

    const resize = viewport.addEventListener.mock.calls.find(([type]) => type === 'resize')![1]
    resize()
    expect(changed).toHaveBeenCalledTimes(1)

    Object.assign(viewport, { height: 812, offsetTop: 0 })
    field.blur()
    resize()
    expect(changed).toHaveBeenCalledTimes(2)
    window.removeEventListener(KEYBOARD_CHANGE, changed)
  })

  it('is not open without a focused field', () => {
    raise({ height: 420, offsetTop: 390 }, false)
    expect(root.classList.contains('keyboard-open')).toBe(false)
  })

  it('ignores the address bar collapsing', () => {
    raise({ height: 780 })
    expect(root.classList.contains('keyboard-open')).toBe(false)
  })

  it('ignores a pinch zoom', () => {
    raise({ height: 420, scale: 2 })
    expect(root.classList.contains('keyboard-open')).toBe(false)
  })
})
