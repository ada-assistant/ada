import { mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import Field from '@/components/ui/Field.vue'
import FormPage from './FormPage.vue'

async function router() {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/', component: { template: '<i />' } },
      { path: '/things', name: 'things', component: { template: '<i />' } },
    ],
  })
  await router.push('/')
  return router
}

async function setup(props: Record<string, unknown> = {}) {
  const r = await router()
  return mount(FormPage, {
    props: { parentLabel: 'Things', parentTo: { name: 'things' }, current: 'New', title: 'New thing', cancelTo: '/things', submitLabel: 'Create', formId: 'thing-form', ...props },
    slots: { default: '<input id="name" />' },
    global: { plugins: [r] },
  })
}

describe('FormPage', () => {
  beforeEach(() => setActivePinia(createPinia()))

  it('puts the submit button in the header from sm up, tied to the form by its id', async () => {
    const wrapper = await setup()
    const submit = wrapper.find('header button[type="submit"]')
    expect(submit.attributes('form')).toBe('thing-form')
    expect(submit.classes()).toEqual(expect.arrayContaining(['hidden', 'sm:inline-flex']))
    expect(wrapper.find('form#thing-form').exists()).toBe(true)
    expect(wrapper.find('form button').exists()).toBe(false)
  })

  it('hides Cancel below sm and links it to cancelTo', async () => {
    const wrapper = await setup()
    const cancel = wrapper.find('header a.sm\\:inline-flex')
    expect(cancel.classes()).toContain('hidden')
    expect(cancel.attributes('href')).toBe('/things')
  })

  it('offers Cancel and submit in a bar under the form on a phone', async () => {
    const wrapper = await setup()
    const bar = wrapper.find('.form-action-bar')
    expect(bar.find('a').attributes('href')).toBe('/things')
    const submit = bar.find('button[type="submit"]')
    expect(submit.attributes('form')).toBe('thing-form')
    expect(submit.text()).toBe('Create')
    expect(wrapper.find('form .form-action-bar').exists()).toBe(false)
  })

  it('emits submit and shows the form error', async () => {
    const wrapper = await setup({ formError: 'Nope' })
    expect(wrapper.text()).toContain('Nope')
    await wrapper.find('form').trigger('submit')
    expect(wrapper.emitted('submit')).toHaveLength(1)
  })

  it('keeps the form, its sections and its labels while loading, and skeletons only the controls', async () => {
    const wrapper = mount(FormPage, {
      props: { parentLabel: 'Things', parentTo: { name: 'things' }, current: 'New', title: 'New thing', cancelTo: '/things', submitLabel: 'Create', formId: 'thing-form', loading: true },
      slots: { default: '<Field label="Name" help="Public"><input id="name" /></Field><Field label="Kept" skeleton="none"><input id="kept" /></Field>' },
      global: { plugins: [await router()], components: { Field } },
    })
    expect(wrapper.find('form#thing-form').attributes('aria-busy')).toBe('true')
    expect(wrapper.text()).toContain('New thing')
    expect(wrapper.text()).toContain('Name')
    expect(wrapper.text()).toContain('Public')
    expect(wrapper.find('#name').exists()).toBe(false)
    expect(wrapper.findAll('[data-skeleton-control]')).toHaveLength(1)
    expect(wrapper.find('#kept').exists()).toBe(true)
    expect(wrapper.find('header button[type="submit"]').attributes('disabled')).toBeDefined()
    expect(wrapper.find('.form-action-bar button[type="submit"]').attributes('disabled')).toBeDefined()
  })

  it('does not submit while loading, not even with Enter in a control that is kept', async () => {
    const wrapper = await setup({ loading: true })
    await wrapper.find('form').trigger('submit')
    expect(wrapper.emitted('submit')).toBeUndefined()
  })
})
