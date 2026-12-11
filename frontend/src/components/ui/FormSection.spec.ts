import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import FormSection from './FormSection.vue'

describe('FormSection', () => {
  it('renders its title, description, content and footer', () => {
    const w = mount(FormSection, { props: { title: 'Identity', description: 'Who you are' }, slots: { default: '<p class="body">body</p>', footer: '<button>Save</button>' } })
    expect(w.find('h2').text()).toBe('Identity')
    expect(w.find('.form-section-description').text()).toBe('Who you are')
    expect(w.find('.body').text()).toBe('body')
    expect(w.find('.form-section-footer button').exists()).toBe(true)
  })

  it('omits the header and the footer when nothing feeds them', () => {
    const w = mount(FormSection, { slots: { default: 'x' } })
    expect(w.find('.form-section-head').exists()).toBe(false)
    expect(w.find('.form-section-footer').exists()).toBe(false)
  })

  it('marks the accent variant', () => {
    expect(mount(FormSection, { props: { accent: true } }).classes()).toContain('form-section--accent')
    expect(mount(FormSection).classes()).not.toContain('form-section--accent')
  })
})
