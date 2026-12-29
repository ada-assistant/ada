import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import SplitLayout from './SplitLayout.vue'

const render = (split: boolean, slots: Record<string, string> = { list: '<p class="item" />', default: '<section />' }) => mount(SplitLayout, { props: { split }, slots })

describe('SplitLayout', () => {
  it('puts the list beside the content, and keeps it in view, when there is room', () => {
    const w = render(true)
    expect(w.classes()).toContain('grid')
    expect(w.find('[data-split-list]').classes()).toContain('sticky')
    expect(w.find('[data-split-list] + section').exists()).toBe(true)
  })

  it('stacks them when there is not', () => {
    const w = render(false)
    expect(w.classes()).not.toContain('grid')
    expect(w.find('[data-split-list]').classes()).not.toContain('sticky')
  })

  it('keeps no column for a list that is not there', () => {
    const w = render(true, { default: '<section />' })
    expect(w.classes()).not.toContain('grid')
    expect(w.find('[data-split-list]').exists()).toBe(false)
  })

  it('takes the element of its list from the caller, and its name', () => {
    const w = mount(SplitLayout, { props: { split: true, listAs: 'nav', listLabel: 'Pages' }, slots: { list: '<p class="item" />' } })
    expect(w.find('nav[aria-label="Pages"] .item').exists()).toBe(true)
  })
})
