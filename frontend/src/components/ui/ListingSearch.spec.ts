import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import ListingSearch from './ListingSearch.vue'

function setup(modelValue = '') {
  const wrapper = mount(ListingSearch, {
    props: { placeholder: 'Search a task', modelValue, 'onUpdate:modelValue': (value: string) => wrapper.setProps({ modelValue: value }) },
    attachTo: document.body,
  })
  return wrapper
}

describe('ListingSearch', () => {
  it('is a single named button until it is asked for', () => {
    const wrapper = setup()
    expect(wrapper.find('input').exists()).toBe(false)
    expect(wrapper.find('[data-search-open]').attributes('aria-label')).toBe('Search a task')
  })

  it('opens onto a focused field and reports what is typed', async () => {
    const wrapper = setup()
    await wrapper.find('[data-search-open]').trigger('click')
    const input = wrapper.find('input[type="search"]')
    expect(document.activeElement).toBe(input.element)
    await input.setValue('brief')
    expect(wrapper.emitted('update:modelValue')).toEqual([['brief']])
  })

  it('stays open on a query it was given, and through a blur while there is one', async () => {
    const wrapper = setup('brief')
    expect((wrapper.find('input').element as HTMLInputElement).value).toBe('brief')
    await wrapper.find('input').trigger('blur')
    expect(wrapper.find('input').exists()).toBe(true)
  })

  it('folds back when left empty', async () => {
    const wrapper = setup()
    await wrapper.find('[data-search-open]').trigger('click')
    await wrapper.find('input').trigger('blur')
    expect(wrapper.find('input').exists()).toBe(false)
  })

  it.each([
    ['Escape', (wrapper: ReturnType<typeof setup>) => wrapper.find('input').trigger('keydown', { key: 'Escape' })],
    ['the close button', (wrapper: ReturnType<typeof setup>) => wrapper.find('[aria-label="common.close"]').trigger('click')],
  ])('%s clears the query, folds the field and gives the focus back to the button', async (_name, close) => {
    const wrapper = setup('brief')
    await close(wrapper)
    expect(wrapper.emitted('update:modelValue')).toEqual([['']])
    expect(wrapper.find('input').exists()).toBe(false)
    expect(document.activeElement).toBe(wrapper.find('[data-search-open]').element)
  })
})
