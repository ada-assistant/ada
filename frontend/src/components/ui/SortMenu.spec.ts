import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import SortMenu from './SortMenu.vue'

const options = [
  { value: 'recent', label: 'Recent' },
  { value: 'name', label: 'A–Z' },
]

describe('SortMenu', () => {
  it('is an icon button that names itself and marks the current order', () => {
    const wrapper = mount(SortMenu, { props: { options, label: 'Sort', modelValue: 'name' } })
    expect(wrapper.find('[aria-haspopup="menu"]').attributes('aria-label')).toBe('Sort')
    expect(wrapper.findAll('[role="menuitem"]').map((item) => item.attributes('aria-current'))).toEqual(['false', 'true'])
  })

  it('wears another icon when it picks something else than an order', () => {
    const sorted = mount(SortMenu, { props: { options, label: 'Sort', modelValue: 'name' } })
    const filtered = mount(SortMenu, { props: { options, label: 'Filter', modelValue: 'name', icon: 'lucide:list-filter' } })
    expect(filtered.find('[aria-haspopup="menu"]').html()).not.toBe(sorted.find('[aria-haspopup="menu"]').html())
  })

  it('emits the order that is picked', async () => {
    const wrapper = mount(SortMenu, { props: { options, label: 'Sort', modelValue: 'name' } })
    await wrapper.findAll('[role="menuitem"]')[0].trigger('click')
    expect(wrapper.emitted('update:modelValue')).toEqual([['recent']])
  })
})
