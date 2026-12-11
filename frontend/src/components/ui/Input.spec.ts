import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import Input from './Input.vue'

describe('Input', () => {
  it('binds v-model and forwards attributes to the input, not to the wrapper', async () => {
    const w = mount(Input, { props: { modelValue: 'a' }, attrs: { id: 'name', placeholder: 'Name' } })
    const input = w.find('input')
    expect(input.element.value).toBe('a')
    expect(input.attributes('id')).toBe('name')
    await input.setValue('b')
    expect(w.emitted('update:modelValue')?.[0]).toEqual(['b'])
  })

  it('merges the caller class onto the wrapper', () => {
    const w = mount(Input, { attrs: { class: 'max-w-xs' } })
    expect(w.classes()).toContain('max-w-xs')
    expect(w.find('input').classes()).not.toContain('max-w-xs')
  })

  it('applies the invalid, compact and icon modifiers', () => {
    const w = mount(Input, { props: { invalid: true, compact: true, leadingIcon: 'lucide:search' } })
    const input = w.find('input')
    expect(input.attributes('aria-invalid')).toBe('true')
    expect(input.classes()).toEqual(expect.arrayContaining(['field-control', 'field-control--invalid', 'field-control--compact', 'field-control--leading-icon']))
  })

  it('is not aria-invalid by default', () => {
    expect(mount(Input).find('input').attributes('aria-invalid')).toBeUndefined()
  })
})
