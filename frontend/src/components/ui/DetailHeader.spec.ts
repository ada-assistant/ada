import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import DetailHeader from './DetailHeader.vue'

describe('DetailHeader', () => {
  it('renders the title, the description and a monogram tile', () => {
    const w = mount(DetailHeader, { props: { title: 'Ada', description: 'The agent', monogram: 'A' } })
    expect(w.find('h1').text()).toBe('Ada')
    expect(w.text()).toContain('The agent')
    expect(w.find('span.bg-brand-soft').text()).toBe('A')
  })

  it('prefers an icon over the monogram', () => {
    const w = mount(DetailHeader, { props: { title: 'Ada', monogram: 'A', icon: 'lucide:calendar' } })
    expect(w.find('span.bg-brand-soft').exists()).toBe(false)
    expect(w.find('span.bg-fill').exists()).toBe(true)
  })

  it('has no tile without a monogram or an icon, and a status bar only with the slot', () => {
    const bare = mount(DetailHeader, { props: { title: 'Ada' } })
    expect(bare.find('span.bg-brand-soft, span.bg-fill').exists()).toBe(false)
    expect(bare.find('div.rounded-xl').exists()).toBe(false)
    const bar = mount(DetailHeader, { props: { title: 'Ada' }, slots: { bar: '<button>Run</button>' } })
    expect(bar.find('div.rounded-xl button').text()).toBe('Run')
  })
})
