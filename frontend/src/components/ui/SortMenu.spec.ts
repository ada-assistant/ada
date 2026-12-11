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

  it('emits the order that is picked', async () => {
    const wrapper = mount(SortMenu, { props: { options, label: 'Sort', modelValue: 'name' } })
    await wrapper.findAll('[role="menuitem"]')[0].trigger('click')
    expect(wrapper.emitted('update:modelValue')).toEqual([['recent']])
  })
})
