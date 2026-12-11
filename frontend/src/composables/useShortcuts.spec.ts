import { mount } from '@vue/test-utils'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h } from 'vue'
import { handleShortcut, keyLabels, type Shortcut, useShortcut, useShortcuts } from './useShortcuts'

function register(...shortcuts: Shortcut[]) {
  return mount(
    defineComponent({
      setup() {
        shortcuts.forEach(useShortcut)
        return () => h('div')
      },
    }),
    { attachTo: document.body },
  )
}

function press(key: string, init: KeyboardEventInit = {}, target: EventTarget = document.body): KeyboardEvent {
  const event = new KeyboardEvent('keydown', { key, bubbles: true, cancelable: true, ...init })
  Object.defineProperty(event, 'target', { value: target })
  handleShortcut(event)
  return event
}

describe('useShortcuts', () => {
  afterEach(() => {
    document.body.innerHTML = ''
    useShortcuts().setSingleKeyEnabled(true)
  })

  it('matches mod on the Meta key as on the Control key, and takes the keystroke', () => {
    const run = vi.fn()
    const w = register({ id: 'new', keys: 'mod+shift+o', run })

    expect(press('O', { metaKey: true, shiftKey: true }).defaultPrevented).toBe(true)
    press('o', { ctrlKey: true, shiftKey: true })
    press('o', { ctrlKey: true })
    press('o', { shiftKey: true })

    expect(run).toHaveBeenCalledTimes(2)
    w.unmount()
  })

  it('forgets a shortcut with the component that declared it', () => {
    const run = vi.fn()
    register({ id: 'help', keys: '?', run }).unmount()

    press('?')

    expect(run).not.toHaveBeenCalled()
    expect(useShortcuts().shortcuts.value).toEqual([])
  })

  it('leaves a single key to the field it is typed in, whatever Shift does to it', () => {
    const run = vi.fn()
    const w = register({ id: 'help', keys: '?', run })
    const input = document.body.appendChild(document.createElement('textarea'))

    press('?', { shiftKey: true }, input)
    expect(run).not.toHaveBeenCalled()

    press('?', { shiftKey: true })
    expect(run).toHaveBeenCalledOnce()
    w.unmount()
  })

  it('still answers a named key or a modifier inside a field', () => {
    const run = vi.fn()
    const w = register({ id: 'stop', keys: 'escape', run }, { id: 'model', keys: 'mod+shift+m', run })
    const input = document.body.appendChild(document.createElement('textarea'))

    press('Escape', {}, input)
    press('m', { metaKey: true, shiftKey: true }, input)

    expect(run).toHaveBeenCalledTimes(2)
    w.unmount()
  })

  it('turns the single-key shortcuts off on request, and only them', () => {
    const run = vi.fn()
    const w = register({ id: 'focus', keys: ['/', 'shift+escape'], run })
    useShortcuts().setSingleKeyEnabled(false)

    press('/')
    expect(run).not.toHaveBeenCalled()
    press('Escape', { shiftKey: true })
    expect(run).toHaveBeenCalledOnce()
    expect(localStorage.getItem('ada.single_key_shortcuts')).toBe('off')
    w.unmount()
  })

  it('ignores a keystroke of an input method, and one something else already handled', () => {
    const run = vi.fn()
    const w = register({ id: 'stop', keys: 'escape', run })

    press('Escape', { isComposing: true })
    const handled = new KeyboardEvent('keydown', { key: 'Escape', cancelable: true })
    handled.preventDefault()
    handleShortcut(handled)

    expect(run).not.toHaveBeenCalled()
    w.unmount()
  })

  it('stays quiet under an open dialog, unless the shortcut says otherwise', () => {
    const stop = vi.fn()
    const palette = vi.fn()
    const w = register({ id: 'stop', keys: 'escape', run: stop }, { id: 'palette', keys: 'mod+k', run: palette, overOverlays: true })
    document.body.appendChild(document.createElement('dialog')).setAttribute('open', '')

    press('Escape')
    press('k', { metaKey: true })

    expect(stop).not.toHaveBeenCalled()
    expect(palette).toHaveBeenCalledOnce()
    w.unmount()
  })

  it('asks the next shortcut when the first one does not apply', () => {
    const stop = vi.fn()
    const other = vi.fn()
    const w = register({ id: 'other', keys: 'escape', run: other }, { id: 'stop', keys: 'escape', when: () => false, run: stop })

    press('Escape')

    expect(stop).not.toHaveBeenCalled()
    expect(other).toHaveBeenCalledOnce()
    w.unmount()
  })

  it('names the keys without looking at the platform', () => {
    expect(keyLabels('mod+shift+o')).toEqual(['⌘ / Ctrl', '⇧', 'O'])
    expect(keyLabels('shift+escape')).toEqual(['⇧', 'Esc'])
    expect(keyLabels('/')).toEqual(['/'])
  })
})
