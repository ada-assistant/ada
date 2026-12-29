import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import PageBody from './PageBody.vue'

const width = (w?: string) => mount(PageBody, { props: w ? { width: w as 'wide' } : {} }).find('.mx-auto').classes()

describe('PageBody', () => {
  it('maps the design widths onto the existing scale', () => {
    expect(width('wide')).toContain('max-w-5xl')
    expect(width('narrow')).toContain('max-w-2xl')
    expect(width('split')).toContain('max-w-6xl')
  })

  it('keeps the legacy sizes and its default', () => {
    expect(width('4xl')).toContain('max-w-4xl')
    expect(width()).toContain('max-w-3xl')
  })

  it('renders the description above the content', () => {
    const w = mount(PageBody, { props: { description: 'About' }, slots: { default: '<p class="x" />' } })
    expect(w.find('p').text()).toBe('About')
    expect(w.find('.x').exists()).toBe(true)
  })
})
