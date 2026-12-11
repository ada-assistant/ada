import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import ItemList from './ItemList.vue'
import ItemRow from './ItemRow.vue'

describe('ItemList / ItemRow', () => {
  it('renders rows as list items inside a framed list', () => {
    const w = mount(ItemList, { slots: { default: [() => ''] } })
    expect(w.element.tagName).toBe('UL')
    const row = mount(ItemRow, { props: { title: 'Daily brief', meta: 'Every day, 8:00', icon: 'lucide:clock' } })
    expect(row.element.tagName).toBe('LI')
    expect(row.text()).toContain('Daily brief')
    expect(row.text()).toContain('Every day, 8:00')
  })

  it('mutes the title of a muted row', () => {
    const row = mount(ItemRow, { props: { title: 'Paused', muted: true } })
    expect(row.find('.text-ink-secondary').text()).toBe('Paused')
    expect(mount(ItemRow, { props: { title: 'Live' } }).find('.text-ink-secondary').exists()).toBe(false)
  })

  it('shows a meta slot and an actions slot only when given', () => {
    const bare = mount(ItemRow, { props: { title: 'x' } })
    expect(bare.text()).toBe('x')
    const full = mount(ItemRow, { props: { title: 'x' }, slots: { meta: '<b>7</b>', actions: '<button>Run</button>' } })
    expect(full.find('b').text()).toBe('7')
    expect(full.find('button').text()).toBe('Run')
  })

  it('renders the interactive element it is told to', () => {
    const row = mount(ItemRow, { props: { title: 'x', as: 'a' }, attrs: { href: '/x' } })
    expect(row.find('a').attributes('href')).toBe('/x')
    expect(row.find('a').classes()).toContain('hover:bg-hover')
  })

  it('keeps the actions outside the interactive element', () => {
    const row = mount(ItemRow, { props: { title: 'x', as: 'a' }, attrs: { href: '/x' }, slots: { actions: '<button>Menu</button>' } })
    expect(row.find('a button').exists()).toBe(false)
    expect(row.find('li > span button').exists()).toBe(true)
  })
})
