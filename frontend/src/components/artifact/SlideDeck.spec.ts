import { mount } from '@vue/test-utils'
import { afterEach, describe, expect, it, vi } from 'vitest'
import SlideDeck from './SlideDeck.vue'

vi.mock('@/composables/useTrans', () => ({ useTrans: () => ({ t: (key: string, params?: Record<string, unknown>) => (params ? `${key} ${JSON.stringify(params)}` : key) }) }))

const DECK = '---\ntheme: brand\n---\n# Kickoff\n---\n## Goals\n\n- One\n\nNote:\nSay hello.\n---\n## End'
const build = (content: string) => mount(SlideDeck, { props: { content }, attachTo: document.body, global: { stubs: { Markdown: true, Icon: true, teleport: true } } })
const mounted: ReturnType<typeof build>[] = []
function render(content = DECK) {
  const w = build(content)
  mounted.push(w)
  return w
}
const shown = (w: ReturnType<typeof render>) => w.find('.slide-deck__stage').findComponent({ name: 'Markdown' }).props('source')
const button = (w: ReturnType<typeof render>, label: string) => w.find(`button[aria-label="${label}"]`)
const press = (key: string, target: EventTarget = document.body, init: KeyboardEventInit = {}) => {
  const event = new KeyboardEvent('keydown', { key, bubbles: true, cancelable: true, ...init })
  target.dispatchEvent(event)
  return event
}

afterEach(() => {
  mounted.splice(0).forEach((w) => w.unmount())
  document.body.innerHTML = ''
})

describe('SlideDeck', () => {
  it('shows the first slide in the theme of the deck, as a title slide', () => {
    const w = render()
    const frame = w.find('.slide-deck__stage .slide-frame')

    expect(shown(w)).toBe('# Kickoff')
    expect(frame.attributes('data-theme')).toBe('brand')
    expect(frame.find('.slide-stage').classes()).toContain('slide-stage--title')
    expect(w.text()).toContain('slides.position {"current":1,"total":3}')
  })

  it('moves with the buttons and stops at both ends', async () => {
    const w = render()

    expect(button(w, 'slides.previous').attributes('disabled')).toBeDefined()
    await button(w, 'slides.next').trigger('click')
    expect(shown(w)).toBe('## Goals\n\n- One')
    expect(w.find('.slide-deck__stage .slide-stage').classes()).not.toContain('slide-stage--title')
    expect(w.find('.slide-deck__stage .slide-number').text()).toBe('2')
    await button(w, 'slides.next').trigger('click')
    expect(shown(w)).toBe('## End')
    expect(button(w, 'slides.next').attributes('disabled')).toBeDefined()
  })

  it('lists every slide in a strip that goes to the one picked', async () => {
    const w = render()
    const thumbs = w.findAll('.slide-thumb')

    expect(thumbs).toHaveLength(3)
    expect(thumbs[0].attributes('aria-current')).toBe('true')
    await thumbs[2].trigger('click')
    expect(shown(w)).toBe('## End')
    expect(w.findAll('.slide-thumb')[2].attributes('aria-current')).toBe('true')

    await button(w, 'slides.all').trigger('click')
    expect(w.find('.slide-strip').exists()).toBe(false)
  })

  it('moves with the keyboard from anywhere in the deck', async () => {
    const w = render()

    await button(w, 'slides.all').trigger('keydown', { key: 'ArrowRight' })
    expect(shown(w)).toBe('## Goals\n\n- One')
    await w.find('.slide-deck__stage').trigger('keydown', { key: 'End' })
    expect(shown(w)).toBe('## End')
    await w.find('.slide-deck__stage').trigger('keydown', { key: 'ArrowLeft' })
    await w.find('.slide-deck__stage').trigger('keydown', { key: 'Home' })
    expect(shown(w)).toBe('# Kickoff')
    await w.find('.slide-deck__stage').trigger('keydown', { key: ' ' })
    expect(shown(w)).toBe('## Goals\n\n- One')
  })

  it('leaves the space bar to the button it is pressed on', async () => {
    const w = render()
    await button(w, 'slides.all').trigger('keydown', { key: ' ' })
    expect(shown(w)).toBe('# Kickoff')
  })

  describe('from the rest of the page', () => {
    it('moves with the left and right arrows without being clicked first', async () => {
      const w = render()

      expect(press('ArrowRight').defaultPrevented).toBe(true)
      await w.vm.$nextTick()
      expect(shown(w)).toBe('## Goals\n\n- One')
      press('ArrowLeft')
      await w.vm.$nextTick()
      expect(shown(w)).toBe('# Kickoff')
    })

    it('leaves the arrows to a field being typed in, to a menu or a dialog, and to a key already taken', async () => {
      const w = render()
      const field = document.body.appendChild(document.createElement('textarea'))

      expect(press('ArrowRight', field).defaultPrevented).toBe(false)

      const dialog = document.body.appendChild(document.createElement('dialog'))
      dialog.setAttribute('open', '')
      press('ArrowRight')
      dialog.remove()

      const taken = new KeyboardEvent('keydown', { key: 'ArrowRight', bubbles: true, cancelable: true })
      taken.preventDefault()
      document.body.dispatchEvent(taken)
      press('ArrowRight', document.body, { shiftKey: true })
      // up and down scroll the conversation
      press('ArrowDown')

      await w.vm.$nextTick()
      expect(shown(w)).toBe('# Kickoff')
    })

    it('keeps out of it while it is not on screen', async () => {
      const w = render()
      w.element.checkVisibility = () => false
      press('ArrowRight')
      await w.vm.$nextTick()
      expect(shown(w)).toBe('# Kickoff')
    })

    it('stops listening once gone', () => {
      const w = render()
      w.unmount()
      expect(press('ArrowRight').defaultPrevented).toBe(false)
    })
  })

  it('offers the notes only on a slide that has some, and shows them as plain text', async () => {
    const w = render()
    expect(button(w, 'slides.notes').exists()).toBe(false)

    await button(w, 'slides.next').trigger('click')
    await button(w, 'slides.notes').trigger('click')
    expect(w.find('.slide-notes').text()).toBe('Say hello.')
  })

  it('stays on a slide that still exists when the deck gets shorter', async () => {
    const w = render()
    await w.find('.slide-deck__stage').trigger('keydown', { key: 'End' })

    await w.setProps({ content: '# Kickoff\n---\n## Goals' })
    expect(shown(w)).toBe('## Goals')
  })

  it('presents from the slide shown and comes back to where the show ended', async () => {
    const w = render()
    await button(w, 'slides.next').trigger('click')

    await button(w, 'slides.present').trigger('click')
    const show = w.find('.slide-show')
    expect(show.exists()).toBe(true)
    expect(show.findComponent({ name: 'Markdown' }).props('source')).toBe('## Goals\n\n- One')

    // the deck under the show does not move twice for one key
    await show.trigger('keydown', { key: 'ArrowRight' })
    expect(w.text()).toContain('slides.position {"current":3,"total":3}')

    await show.trigger('keydown', { key: 'Escape' })
    expect(w.find('.slide-show').exists()).toBe(false)
    expect(shown(w)).toBe('## End')
    expect(document.activeElement).toBe(button(w, 'slides.present').element)
  })

  it('says so when there is no slide', () => {
    expect(render('  ').text()).toContain('slides.empty')
  })
})
