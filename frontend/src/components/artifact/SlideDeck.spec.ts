import { mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import SlideDeck from './SlideDeck.vue'

vi.mock('@/composables/useTrans', () => ({ useTrans: () => ({ t: (key: string, params?: Record<string, unknown>) => (params ? `${key} ${JSON.stringify(params)}` : key) }) }))

const DECK = '---\ntheme: brand\n---\n# Kickoff\n---\n## Goals\n\n- One\n\nNote:\nSay hello.\n---\n## End'
const render = (content = DECK) => mount(SlideDeck, { props: { content }, global: { stubs: { Markdown: true, Icon: true } } })
const shown = (w: ReturnType<typeof render>) => w.findComponent({ name: 'Markdown' }).props('source')
const button = (w: ReturnType<typeof render>, label: string) => w.find(`button[aria-label="${label}"]`)

describe('SlideDeck', () => {
  it('shows the first slide in the theme of the deck, as a title slide', () => {
    const w = render()
    const stage = w.find('.slide-stage')

    expect(shown(w)).toBe('# Kickoff')
    expect(stage.attributes('data-theme')).toBe('brand')
    expect(stage.classes()).toContain('slide-stage--title')
    expect(w.text()).toContain('slides.position {"current":1,"total":3}')
  })

  it('moves with the buttons and stops at both ends', async () => {
    const w = render()

    expect(button(w, 'slides.previous').attributes('disabled')).toBeDefined()
    await button(w, 'slides.next').trigger('click')
    expect(shown(w)).toBe('## Goals\n\n- One')
    expect(w.find('.slide-stage').classes()).not.toContain('slide-stage--title')
    await button(w, 'slides.next').trigger('click')
    expect(shown(w)).toBe('## End')
    expect(button(w, 'slides.next').attributes('disabled')).toBeDefined()
  })

  it('moves with the keyboard on the stage', async () => {
    const w = render()
    const stage = w.find('.slide-stage')

    await stage.trigger('keydown', { key: 'ArrowRight' })
    expect(shown(w)).toBe('## Goals\n\n- One')
    await stage.trigger('keydown', { key: 'End' })
    expect(shown(w)).toBe('## End')
    await stage.trigger('keydown', { key: 'ArrowLeft' })
    await stage.trigger('keydown', { key: 'Home' })
    expect(shown(w)).toBe('# Kickoff')
  })

  it('offers the notes only on a slide that has some, and shows them as plain text', async () => {
    const w = render()
    expect(button(w, 'slides.notes').exists()).toBe(false)

    await button(w, 'slides.next').trigger('click')
    await button(w, 'slides.notes').trigger('click')
    expect(w.text()).toContain('Say hello.')
  })

  it('stays on a slide that still exists when the deck gets shorter', async () => {
    const w = render()
    await w.find('.slide-stage').trigger('keydown', { key: 'End' })

    await w.setProps({ content: '# Kickoff\n---\n## Goals' })
    expect(shown(w)).toBe('## Goals')
  })

  it('says so when there is no slide', () => {
    expect(render('  ').text()).toContain('slides.empty')
  })
})
