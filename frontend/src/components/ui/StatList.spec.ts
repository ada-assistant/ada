import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import StatList from './StatList.vue'

describe('StatList', () => {
  it('pairs each label with its value, in order', () => {
    const w = mount(StatList, { props: { items: [{ label: 'Runs', value: 12 }, { label: 'Success', value: '92 %' }] } })
    expect(w.findAll('dt').map((n) => n.text())).toEqual(['Runs', 'Success'])
    expect(w.findAll('dd').map((n) => n.text())).toEqual(['12', '92 %'])
  })

  it('renders nothing but the list when empty', () => {
    expect(mount(StatList, { props: { items: [] } }).findAll('dt')).toHaveLength(0)
  })

  it('keeps the label of a figure still on its way and draws a bar where it will land', () => {
    const w = mount(StatList, { props: { items: [{ label: 'Runs', value: null }, { label: 'Success', value: '92 %' }] } })
    expect(w.findAll('dt').map((n) => n.text())).toEqual(['Runs', 'Success'])
    expect(w.findAll('[data-skeleton-stat]')).toHaveLength(1)
    expect(w.findAll('dd')[1].text()).toBe('92 %')
  })
})
