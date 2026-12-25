import { mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h, nextTick } from 'vue'
import { KEYBOARD_CHANGE } from '@/composables/useViewport'
import Menu from './Menu.vue'
import MenuFlyout from './menu/MenuFlyout.vue'
import MenuFlyoutTrigger from './menu/MenuFlyoutTrigger.vue'
import MenuItem from './menu/MenuItem.vue'
import MenuTrigger from './menu/MenuTrigger.vue'

const clicked = vi.fn()

function make(props: Record<string, unknown> = {}) {
  const Host = defineComponent({
    setup: () => () =>
      h(
        Menu,
        props,
        {
          trigger: () => h(MenuTrigger, null, () => 'open'),
          default: () => [h(MenuItem, { onClick: clicked }, () => 'one'), h(MenuItem, null, () => 'two'), h(MenuFlyoutTrigger, { flyoutId: 'sub', label: 'more' })],
          flyout: () => h(MenuFlyout, { id: 'sub', label: 'more' }, () => h(MenuItem, null, () => 'nested')),
        },
      ),
  })
  return mount(Host, { attachTo: document.body })
}

const panel = (w: ReturnType<typeof make>) => w.find('[role="menu"]')
const flush = async () => {
  await nextTick()
  await nextTick()
}

// a 200 × 100 panel in a 1000 × 800 viewport, the trigger at the given vertical position
function placed({ top, bottom }: { top: number; bottom: number }) {
  vi.stubGlobal('visualViewport', { width: 1000, height: 800, addEventListener: () => undefined, removeEventListener: () => undefined })
  const w = make({ placement: 'top' })
  w.find('button').element.getBoundingClientRect = () => ({ top, bottom, left: 100, right: 300, width: 200, height: bottom - top, x: 100, y: top, toJSON: () => ({}) })
  Object.defineProperty(panel(w).element, 'offsetHeight', { value: 100 })
  Object.defineProperty(panel(w).element, 'offsetWidth', { value: 200 })
  return w
}

afterEach(() => vi.unstubAllGlobals())

beforeEach(() => {
  clicked.mockClear()
  document.body.innerHTML = ''
  vi.stubGlobal('matchMedia', (q: string) => ({ matches: false, media: q, addEventListener: () => undefined, removeEventListener: () => undefined }))
})

describe('Menu', () => {
  it.each([
    ['end', '20px'],
    ['start', '100px'],
  ])('aligns the panel on the %s edge of a trigger narrower than it', async (align, left) => {
    vi.stubGlobal('visualViewport', { width: 1000, height: 800, addEventListener: () => undefined, removeEventListener: () => undefined })
    const w = make({ align })
    w.find('button').element.getBoundingClientRect = () => ({ top: 100, bottom: 130, left: 100, right: 220, width: 120, height: 30, x: 100, y: 100, toJSON: () => ({}) })
    Object.defineProperty(panel(w).element, 'offsetHeight', { value: 100 })
    Object.defineProperty(panel(w).element, 'offsetWidth', { value: 200 })
    await w.find('button').trigger('click')
    await flush()
    await flush()
    expect((panel(w).element as HTMLElement).style.left).toBe(left)
    w.unmount()
  })

  it('anchors to the element of a trigger rendered through a component', async () => {
    vi.stubGlobal('visualViewport', { width: 400, height: 800, addEventListener: () => undefined, removeEventListener: () => undefined })
    const Btn = defineComponent({ setup: (_, { slots }) => () => h('button', null, slots.default?.()) })
    const Host = defineComponent({
      setup: () => () => h(Menu, null, { trigger: () => h(MenuTrigger, { as: Btn }, () => 'open'), default: () => h(MenuItem, null, () => 'one') }),
    })
    const w = mount(Host, { attachTo: document.body })
    w.find('button').element.getBoundingClientRect = () => ({ top: 10, bottom: 40, left: 20, right: 60, width: 40, height: 30, x: 20, y: 10, toJSON: () => ({}) })
    Object.defineProperty(panel(w).element, 'offsetHeight', { value: 100 })
    Object.defineProperty(panel(w).element, 'offsetWidth', { value: 220 })
    await w.find('button').trigger('click')
    await flush()
    await flush()
    const style = (panel(w).element as HTMLElement).style
    expect(style.left).toBe('8px')
    expect(style.top).toBe('44px')
    w.unmount()
  })

  it('opens upwards from the trigger, pinned by its bottom edge, when asked to and there is room', async () => {
    const w = placed({ top: 600, bottom: 630 })
    await w.find('button').trigger('click')
    await flush()
    await flush()
    const style = (panel(w).element as HTMLElement).style
    expect(style.bottom).toBe('204px')
    expect(style.top).toBe('auto')
    w.unmount()
  })

  it('re-places itself when the keyboard closes and its trigger comes back down', async () => {
    const w = placed({ top: 100, bottom: 130 })
    await w.find('button').trigger('click')
    await flush()
    await flush()
    const style = (panel(w).element as HTMLElement).style
    expect(style.top).toBe('134px')

    w.find('button').element.getBoundingClientRect = () => ({ top: 600, bottom: 630, left: 100, right: 300, width: 200, height: 30, x: 100, y: 600, toJSON: () => ({}) })
    window.dispatchEvent(new Event(KEYBOARD_CHANGE))
    await flush()
    await flush()
    expect(style.bottom).toBe('204px')
    expect(style.top).toBe('auto')
    w.unmount()
  })

  it('falls back below the trigger when there is no room above', async () => {
    const w = placed({ top: 20, bottom: 50 })
    await w.find('button').trigger('click')
    await flush()
    await flush()
    expect((panel(w).element as HTMLElement).style.top).toBe('54px')
    w.unmount()
  })

  it('is closed until its trigger is clicked, and says so to assistive tech', async () => {
    const w = make()
    expect(panel(w).classes()).toContain('hidden')
    expect(w.find('button').attributes('aria-expanded')).toBe('false')
    await w.find('button').trigger('click')
    await flush()
    expect(panel(w).classes()).not.toContain('hidden')
    expect(w.find('button').attributes('aria-expanded')).toBe('true')
    w.unmount()
  })

  it('closes when an item is chosen, after running its own handler', async () => {
    const w = make()
    await w.find('button').trigger('click')
    await flush()
    await w.findAll('[role="menuitem"]')[0].trigger('click')
    expect(clicked).toHaveBeenCalledOnce()
    expect(panel(w).classes()).toContain('hidden')
    w.unmount()
  })

  it('closes on Escape and on a trusted click outside', async () => {
    const w = make()
    await w.find('button').trigger('click')
    await flush()
    document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }))
    await nextTick()
    expect(panel(w).classes()).toContain('hidden')

    await w.find('button').trigger('click')
    await flush()
    // a synthetic click (the iOS haptic shim) must not count as a dismissal
    document.body.dispatchEvent(new MouseEvent('click', { bubbles: true }))
    await nextTick()
    expect(panel(w).classes()).not.toContain('hidden')
    w.unmount()
  })

  it('walks the items with the arrow keys, wrapping around', async () => {
    const w = make()
    await w.find('button').trigger('click')
    await flush()
    const items = panel(w).findAll('[role="menuitem"]').map((i) => i.element as HTMLElement)
    // happy-dom has no layout: every item counts as visible
    items.forEach((el) => Object.defineProperty(el, 'offsetParent', { value: document.body }))
    const key = (k: string) => document.dispatchEvent(new KeyboardEvent('keydown', { key: k }))
    const at = () => items.indexOf(document.activeElement as HTMLElement)
    items[0].focus()
    key('ArrowDown')
    expect(at()).toBe(1)
    key('ArrowUp')
    expect(at()).toBe(0)
    key('ArrowUp')
    expect(at()).toBe(items.length - 1)
    key('ArrowDown')
    expect(at()).toBe(0)
    w.unmount()
  })

  it('opens a flyout from its row and puts it away with one Escape, leaving the menu open', async () => {
    const w = make()
    await w.find('button').trigger('click')
    await flush()
    const row = w.findAll('[role="menuitem"]').find((i) => i.text() === 'more')!
    await row.trigger('click')
    await flush()
    const menus = w.findAll('[role="menu"]')
    expect(menus[1].classes()).not.toContain('hidden')
    expect(row.attributes('aria-expanded')).toBe('true')
    document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }))
    await nextTick()
    expect(w.findAll('[role="menu"]')[1].classes()).toContain('hidden')
    expect(panel(w).classes()).not.toContain('hidden')
    w.unmount()
  })

  it('keeps a flyout the pointer opened when its row is then clicked, and closes it on a second tap', async () => {
    for (const [hover, open] of [[true, true], [false, false]] as const) {
      vi.stubGlobal('matchMedia', (q: string) => ({ matches: hover && q === '(hover: hover)', media: q, addEventListener: () => undefined, removeEventListener: () => undefined }))
      const w = make()
      await w.find('button').trigger('click')
      await flush()
      const row = w.findAll('[role="menuitem"]').find((i) => i.text() === 'more')!
      await row.trigger(hover ? 'mouseenter' : 'click')
      await flush()
      expect(row.attributes('aria-expanded')).toBe('true')

      await row.trigger('click')
      await flush()
      expect(row.attributes('aria-expanded')).toBe(String(open))
      w.unmount()
    }
  })

  it('leaves the main panel where it is when a flyout opens, even if the trigger moved meanwhile', async () => {
    vi.stubGlobal('visualViewport', { width: 1000, height: 800, addEventListener: () => undefined, removeEventListener: () => undefined })
    const w = make()
    const rect = (top: number) => ({ top, bottom: top + 30, left: 100, right: 300, width: 200, height: 30, x: 100, y: top, toJSON: () => ({}) })
    const trigger = w.find('button').element
    trigger.getBoundingClientRect = () => rect(100)
    await trigger.click()
    await flush()
    const before = panel(w).attributes('style')

    trigger.getBoundingClientRect = () => rect(175)
    await w.findAll('[role="menuitem"]').find((i) => i.text() === 'more')!.trigger('click')
    await flush()

    expect(panel(w).attributes('style')).toBe(before)
    expect(w.findAll('[role="menu"]')[1].attributes('style')).toContain('position: fixed')
    w.unmount()
  })

  it('labels the panel for assistive tech', async () => {
    const w = make({ label: 'Options' })
    await w.find('button').trigger('click')
    await flush()
    expect(panel(w).attributes('aria-label')).toBe('Options')
    expect(panel(w).classes()).not.toContain('native-sheet')
    w.unmount()
  })
})
