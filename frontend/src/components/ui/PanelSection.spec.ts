import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import PanelSection from './PanelSection.vue'

async function setup(props: Record<string, unknown>) {
  const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/', component: { template: '<i />' } }, { path: '/edit', component: { template: '<i />' } }] })
  await router.push('/')
  return mount(PanelSection, { props: { label: 'Context', ...props }, slots: { default: '<p data-body>Real</p>' }, global: { plugins: [router] } })
}

describe('PanelSection', () => {
  it('shows its body', async () => {
    const w = await setup({})
    expect(w.find('[data-body]').exists()).toBe(true)
    expect(w.find('[data-skeleton-line]').exists()).toBe(false)
  })

  it('keeps the label and the action while loading, and swaps only the body for lines', async () => {
    const w = await setup({ loading: true, lines: 3, actionLabel: 'Edit', actionTo: '/edit' })
    expect(w.text()).toContain('Context')
    expect(w.find('a').text()).toBe('Edit')
    expect(w.find('[data-body]').exists()).toBe(false)
    expect(w.findAll('[data-skeleton-line]')).toHaveLength(3)
  })
})
