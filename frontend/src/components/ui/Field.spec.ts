import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import { ref } from 'vue'
import { FORM_LOADING } from '@/lib/formLoading'
import Field from './Field.vue'

describe('Field', () => {
  it('ties the label to its control and flags a required one', () => {
    const w = mount(Field, { props: { label: 'Name', for: 'name', required: true }, slots: { default: '<input id="name">' } })
    const label = w.find('label')
    expect(label.attributes('for')).toBe('name')
    expect(label.classes()).toContain('required')
  })

  it('shows help, then the errors, and marks the row invalid', () => {
    const w = mount(Field, { props: { label: 'Name', help: 'Public', errors: ['Too short', 'Taken'] } })
    expect(w.find('.field-row-help').text()).toBe('Public')
    expect(w.findAll('.field-row-errors li').map((li) => li.text())).toEqual(['Too short', 'Taken'])
    expect(w.classes()).toContain('field-row--invalid')
  })

  it('stays valid without errors and keeps an inline label next to its control', () => {
    const w = mount(Field, { props: { label: 'Enabled', inline: true, errors: [] }, slots: { default: '<input type="checkbox">' } })
    expect(w.classes()).not.toContain('field-row--invalid')
    expect(w.find('.field-row-main label').exists()).toBe(true)
  })

  const loadingForm = { global: { provide: { [FORM_LOADING as symbol]: ref(true) } } }

  it('swaps its control for a placeholder while the form loads, and keeps the label and the help', () => {
    const w = mount(Field, { props: { label: 'Name', help: 'Public' }, slots: { default: '<input id="name">' }, ...loadingForm })
    expect(w.find('#name').exists()).toBe(false)
    expect(w.find('[data-skeleton-control]').classes()).toContain('h-9')
    expect(w.find('label').text()).toBe('Name')
    expect(w.find('.field-row-help').text()).toBe('Public')
  })

  it('sizes the placeholder like the control it replaces', () => {
    const area = mount(Field, { props: { label: 'Body', skeleton: 'textarea', skeletonRows: 6 }, ...loadingForm })
    expect((area.find('[data-skeleton-control]').element as HTMLElement).style.minHeight).toBe('84px')
    expect(area.find('[data-skeleton-control]').attributes('style')).toContain('6 * 1.269rem')
    const segmented = mount(Field, { props: { label: 'Mode', skeleton: 'segmented' }, ...loadingForm })
    expect(segmented.find('[data-skeleton-control]').classes()).toContain('h-8')
    const toggle = mount(Field, { props: { label: 'On', inline: true }, ...loadingForm })
    expect(toggle.find('[data-skeleton-control]').classes()).toContain('rounded-full')
  })

  it('keeps a control the data does not fill, and follows its own loading flag over the form', () => {
    const kept = mount(Field, { props: { label: 'Url', skeleton: 'none' }, slots: { default: '<input id="url">' }, ...loadingForm })
    expect(kept.find('#url').exists()).toBe(true)
    const own = mount(Field, { props: { label: 'Model', loading: true }, slots: { default: '<select id="model" />' } })
    expect(own.find('#model').exists()).toBe(false)
    const done = mount(Field, { props: { label: 'Model', loading: false }, slots: { default: '<select id="model" />' }, ...loadingForm })
    expect(done.find('#model').exists()).toBe(true)
  })
})
