import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import Select from './Select.vue'

describe('Select', () => {
  it('renders options inside the chevron wrapper and binds v-model', async () => {
    const w = mount(Select, {
      props: { modelValue: 'a' },
      slots: { default: '<option value="a">A</option><option value="b">B</option>' },
    })
    expect(w.classes()).toContain('field-row-control')
    expect(w.find('select').classes()).toContain('field-control')
    await w.find('select').setValue('b')
    expect(w.emitted('update:modelValue')?.[0]).toEqual(['b'])
  })

  it('forwards attributes to the select and the class to the wrapper', () => {
    const w = mount(Select, { attrs: { id: 'tier', class: 'max-w-xs' } })
    expect(w.find('select').attributes('id')).toBe('tier')
    expect(w.classes()).toContain('max-w-xs')
  })

  it('flags an invalid control', () => {
    const w = mount(Select, { props: { invalid: true } })
    expect(w.find('select').attributes('aria-invalid')).toBe('true')
  })
})
