import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import InlineEdit from './InlineEdit.vue'

const mountIt = () => mount(InlineEdit, { props: { modelValue: 'Work', label: 'Name' }, attachTo: document.body })

describe('InlineEdit', () => {
  it('focuses its field on mount', () => {
    const wrapper = mountIt()
    expect(document.activeElement).toBe(wrapper.find('input').element)
    wrapper.unmount()
  })

  it('emits save on Enter (form submit) and cancel on Escape', async () => {
    const wrapper = mountIt()
    await wrapper.find('form').trigger('submit')
    expect(wrapper.emitted('save')).toHaveLength(1)
    await wrapper.find('input').trigger('keydown', { key: 'Escape' })
    expect(wrapper.emitted('cancel')).toHaveLength(1)
    wrapper.unmount()
  })

  it('updates its model as the user types', async () => {
    const wrapper = mountIt()
    await wrapper.find('input').setValue('Home')
    expect(wrapper.emitted('update:modelValue')?.[0]).toEqual(['Home'])
    wrapper.unmount()
  })
})
