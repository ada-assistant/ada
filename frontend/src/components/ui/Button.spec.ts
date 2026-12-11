import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import Button from './Button.vue'

describe('Button', () => {
  it('renders a typed button with the primary md variant by default', () => {
    const wrapper = mount(Button, { slots: { default: 'Go' } })
    expect(wrapper.element.tagName).toBe('BUTTON')
    expect(wrapper.attributes('type')).toBe('button')
    expect(wrapper.classes()).toEqual(expect.arrayContaining(['bg-brand', 'h-9']))
  })

  it('lets the caller override a class instead of stacking conflicting ones', () => {
    const wrapper = mount(Button, { attrs: { class: 'h-8' }, slots: { default: 'Go' } })
    expect(wrapper.classes()).toContain('h-8')
    expect(wrapper.classes()).not.toContain('h-9')
  })

  it('squares a collapsed button off below sm', () => {
    const wrapper = mount(Button, { props: { size: 'md', collapse: true }, slots: { default: 'Go' } })
    expect(wrapper.classes()).toEqual(expect.arrayContaining(['w-9', 'px-0']))
  })

  it('omits the type attribute when it is not a button', () => {
    const wrapper = mount(Button, { props: { as: 'a' }, attrs: { href: '/x' }, slots: { default: 'Go' } })
    expect(wrapper.attributes('type')).toBeUndefined()
    expect(wrapper.attributes('href')).toBe('/x')
  })

  it('has a solid destructive variant for confirmations', () => {
    const wrapper = mount(Button, { props: { variant: 'destructive' }, slots: { default: 'Delete' } })
    expect(wrapper.classes()).toContain('bg-danger-solid')
  })

  it('sizes the ghost small, the text buttons medium and the icon button on the 28/36/32 scale', () => {
    expect(mount(Button, { props: { size: 'sm', variant: 'ghost' } }).classes()).toContain('h-7')
    expect(mount(Button, { props: { size: 'md' } }).classes()).toContain('h-9')
    expect(mount(Button, { props: { size: 'icon' } }).classes()).toEqual(expect.arrayContaining(['h-8', 'w-8']))
  })

  it('renders a small button of any other variant at the medium size', () => {
    for (const variant of ['primary', 'secondary', 'tinted', 'danger', 'destructive'] as const) {
      const classes = mount(Button, { props: { size: 'sm', variant } }).classes()
      expect(classes).toContain('h-9')
      expect(classes).not.toContain('h-7')
    }
  })

  it('rounds a pill fully, spans the line when block and shrinks a compact icon button to 28px', () => {
    expect(mount(Button, { props: { pill: true } }).classes()).toContain('rounded-full!')
    expect(mount(Button, { props: { block: true } }).classes()).toContain('w-full')
    expect(mount(Button, { props: { size: 'icon', compact: true } }).classes()).toEqual(expect.arrayContaining(['h-7', 'w-7']))
  })
})
