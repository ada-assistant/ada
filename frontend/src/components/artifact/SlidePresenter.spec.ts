import { mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import type { Deck } from '@/lib/slides'
import SlidePresenter from './SlidePresenter.vue'

vi.mock('@/composables/useTrans', () => ({ useTrans: () => ({ t: (key: string, params?: Record<string, unknown>) => (params ? `${key} ${JSON.stringify(params)}` : key) }) }))

const DECK: Deck = { theme: 'dark', slides: [{ markdown: '# One', notes: '' }, { markdown: '## Two', notes: '' }, { markdown: '## Three', notes: '' }] }

function render(index = 0) {
  const w = mount(SlidePresenter, {
    props: { deck: DECK, index, 'onUpdate:index': (value: number) => void w.setProps({ index: value }) },
    attachTo: document.body,
    global: { stubs: { Markdown: true, Icon: true, teleport: true } },
  })
  return w
}
const show = (w: ReturnType<typeof render>) => w.find('.slide-show')
const shown = (w: ReturnType<typeof render>) => w.findComponent({ name: 'Markdown' }).props('source')

describe('SlidePresenter', () => {
  beforeEach(() => vi.useFakeTimers())
  afterEach(() => {
    vi.useRealTimers()
    document.body.innerHTML = ''
  })

  it('takes the focus and shows the slide in the theme of the deck', () => {
    const w = render(1)

    expect(document.activeElement).toBe(show(w).element)
    expect(shown(w)).toBe('## Two')
    expect(w.find('.slide-frame').attributes('data-theme')).toBe('dark')
    expect(w.find('.slide-show__progress span').attributes('style')).toContain('width: 66.6')
  })

  it('moves with the keys of a slide show', async () => {
    const w = render()

    await show(w).trigger('keydown', { key: ' ' })
    expect(shown(w)).toBe('## Two')
    await show(w).trigger('keydown', { key: 'PageDown' })
    expect(shown(w)).toBe('## Three')
    await show(w).trigger('keydown', { key: 'Backspace' })
    expect(shown(w)).toBe('## Two')
    await show(w).trigger('keydown', { key: 'Home' })
    expect(shown(w)).toBe('# One')
    await show(w).trigger('keydown', { key: 'ArrowLeft' })
    expect(shown(w)).toBe('# One')
    await show(w).trigger('keydown', { key: 'End' })
    expect(shown(w)).toBe('## Three')
    expect(w.emitted('close')).toBeUndefined()
  })

  it('ends past the last slide, and on Escape', async () => {
    const w = render(2)
    await show(w).trigger('keydown', { key: 'ArrowRight' })
    expect(w.emitted('close')).toHaveLength(1)

    const other = render(0)
    await show(other).trigger('keydown', { key: 'Escape' })
    expect(other.emitted('close')).toHaveLength(1)
  })

  it('moves on with a tap and follows a swipe', async () => {
    const w = render()

    await show(w).trigger('pointerdown', { clientX: 300 })
    await show(w).trigger('pointerup', { clientX: 304 })
    expect(shown(w)).toBe('## Two')

    await show(w).trigger('pointerdown', { clientX: 100 })
    await show(w).trigger('pointerup', { clientX: 300 })
    expect(shown(w)).toBe('# One')

    await show(w).trigger('pointerdown', { clientX: 300 })
    await show(w).trigger('pointerup', { clientX: 100 })
    expect(shown(w)).toBe('## Two')
  })

  it('has buttons that do not count as a tap on the slide', async () => {
    const w = render(1)

    const previous = w.find('button[aria-label="slides.previous"]')
    await previous.trigger('pointerdown', { clientX: 10 })
    await previous.trigger('pointerup', { clientX: 10 })
    await previous.trigger('click')
    expect(shown(w)).toBe('# One')

    await w.find('button[aria-label="slides.exit"]').trigger('click')
    expect(w.emitted('close')).toHaveLength(1)
  })

  it('hides its controls once the pointer rests and brings them back when it moves', async () => {
    const w = render()

    expect(show(w).classes()).not.toContain('is-idle')
    vi.advanceTimersByTime(2600)
    await w.vm.$nextTick()
    expect(show(w).classes()).toContain('is-idle')
    await show(w).trigger('pointermove')
    expect(show(w).classes()).not.toContain('is-idle')
  })

  it('brings its controls back on a touch, which fires no pointermove', async () => {
    const w = render()

    vi.advanceTimersByTime(2600)
    await w.vm.$nextTick()
    expect(show(w).classes()).toContain('is-idle')
    await show(w).trigger('pointerdown', { clientX: 10 })
    expect(show(w).classes()).not.toContain('is-idle')
  })

  it('ends when the browser leaves full screen', async () => {
    const w = render()
    let element: Element | null = show(w).element
    Object.defineProperty(document, 'fullscreenElement', { configurable: true, get: () => element })

    document.dispatchEvent(new Event('fullscreenchange'))
    expect(w.emitted('close')).toBeUndefined()

    element = null
    document.dispatchEvent(new Event('fullscreenchange'))
    expect(w.emitted('close')).toHaveLength(1)
    Reflect.deleteProperty(document, 'fullscreenElement')
  })
})
