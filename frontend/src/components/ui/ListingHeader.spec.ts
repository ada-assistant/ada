import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import ListingHeader from './ListingHeader.vue'

describe('ListingHeader', () => {
  it('is the title alone when it is given nothing else', () => {
    const wrapper = mount(ListingHeader, { props: { title: 'Projects' } })
    expect(wrapper.find('h1').text()).toBe('Projects')
    expect(wrapper.element.children).toHaveLength(1)
    expect(wrapper.find('p').exists()).toBe(false)
  })

  it('lays the tabs, the tools and the action out in that order on one row', () => {
    const wrapper = mount(ListingHeader, {
      props: { title: 'Tasks' },
      slots: { action: '<a data-action />', tools: '<i data-tools />', tabs: '<b data-tabs />' },
    })
    const row = wrapper.element.children[1]
    expect([...row.querySelectorAll('a, b, i')].map((el) => el.tagName)).toEqual(['B', 'I', 'A'])
    expect(wrapper.classes()).not.toContain('sm:flex-row')
  })

  it('shares the title row with the tools when there are no tabs', () => {
    const wrapper = mount(ListingHeader, { props: { title: 'Projects' }, slots: { action: '<a data-action />' } })
    expect(wrapper.classes()).toContain('sm:flex-row')
  })

  it('shows a description when one is given', () => {
    const wrapper = mount(ListingHeader, { props: { title: 'Sign in', description: 'Enter the code' } })
    expect(wrapper.find('p').text()).toBe('Enter the code')
  })
})
