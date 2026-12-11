import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import Textarea from './Textarea.vue'

describe('Textarea', () => {
  it('binds v-model and merges the caller class with the control class', async () => {
    const w = mount(Textarea, { props: { modelValue: 'a' }, attrs: { class: 'min-h-40', rows: 4 } })
    expect(w.classes()).toEqual(expect.arrayContaining(['field-control', 'min-h-40']))
    expect(w.attributes('rows')).toBe('4')
    await w.setValue('b')
    expect(w.emitted('update:modelValue')?.[0]).toEqual(['b'])
  })

  it('flags an invalid control', () => {
    const w = mount(Textarea, { props: { invalid: true } })
    expect(w.attributes('aria-invalid')).toBe('true')
    expect(w.classes()).toContain('field-control--invalid')
  })
})
