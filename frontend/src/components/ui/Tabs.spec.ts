import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import Tabs from './Tabs.vue'

const options = [
  { value: 'all', label: 'All' },
  { value: 'active', label: 'Active · 2' },
  { value: 'inactive', label: 'Inactive · 0' },
]

function setup(modelValue = 'all') {
  const wrapper = mount(Tabs, {
    props: { options, label: 'Filter', modelValue, 'onUpdate:modelValue': (value: string) => wrapper.setProps({ modelValue: value }) },
    attachTo: document.body,
  })
  return wrapper
}

const tabs = (wrapper: ReturnType<typeof setup>) => wrapper.findAll('[role="tab"]')

describe('Tabs', () => {
  it('is a labelled tablist whose selected tab is the only one in the tab order', () => {
    const wrapper = setup('active')
    expect(wrapper.find('[role="tablist"]').attributes('aria-label')).toBe('Filter')
    expect(tabs(wrapper).map((tab) => tab.attributes('aria-selected'))).toEqual(['false', 'true', 'false'])
    expect(tabs(wrapper).map((tab) => tab.attributes('tabindex'))).toEqual(['-1', '0', '-1'])
  })

  it('selects the tab that is clicked', async () => {
    const wrapper = setup()
    await tabs(wrapper)[2].trigger('click')
    expect(wrapper.emitted('update:modelValue')).toEqual([['inactive']])
    expect(tabs(wrapper)[2].attributes('aria-selected')).toBe('true')
  })

  it('moves with the arrow keys, wrapping at both ends, and takes the focus along', async () => {
    const wrapper = setup()
    await wrapper.find('[role="tablist"]').trigger('keydown', { key: 'ArrowLeft' })
    expect(tabs(wrapper)[2].attributes('aria-selected')).toBe('true')
    expect(document.activeElement).toBe(tabs(wrapper)[2].element)
    await wrapper.find('[role="tablist"]').trigger('keydown', { key: 'ArrowRight' })
    expect(tabs(wrapper)[0].attributes('aria-selected')).toBe('true')
    await wrapper.find('[role="tablist"]').trigger('keydown', { key: 'Enter' })
    expect(wrapper.emitted('update:modelValue')).toHaveLength(2)
  })

  it('offers the same choice as one menu button for a phone, naming the current view', async () => {
    const wrapper = setup('active')
    const trigger = wrapper.find('[aria-haspopup="menu"]')
    expect(trigger.text()).toBe('Active · 2')
    expect(trigger.attributes('aria-label')).toBe('Filter : Active · 2')
    const items = wrapper.findAll('[role="menuitem"]')
    expect(items.map((item) => item.attributes('aria-current'))).toEqual(['false', 'true', 'false'])

    await items[0].trigger('click')
    expect(wrapper.emitted('update:modelValue')).toEqual([['all']])
    expect(wrapper.find('[aria-haspopup="menu"]').text()).toBe('All')
  })
})
