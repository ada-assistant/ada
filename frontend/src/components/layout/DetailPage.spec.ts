import { mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import DetailPage from './DetailPage.vue'

async function setup(props: Record<string, unknown>, slots: Record<string, string> = {}) {
  const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/', component: { template: '<i />' } }, { path: '/things', component: { template: '<i />' } }] })
  await router.push('/')
  return mount(DetailPage, {
    props: { parentLabel: 'Things', parentTo: '/things', editTo: '/things/1/edit', title: null, ...props },
    slots: { main: '<div data-main />', aside: '<div data-aside />', ...slots },
    global: { plugins: [router] },
  })
}

describe('DetailPage', () => {
  beforeEach(() => setActivePinia(createPinia()))

  it('renders the slots once the title is known', async () => {
    const w = await setup({ title: 'Atlas' }, { before: '<div data-before />' })
    expect(w.find('[data-main]').exists()).toBe(true)
    expect(w.find('[data-aside]').exists()).toBe(true)
    expect(w.find('h1').text()).toBe('Atlas')
    expect(w.find('[data-skeleton-current]').exists()).toBe(false)
  })

  it('shapes the loading state with what the page declared, and keeps the static before slot', async () => {
    const w = await setup(
      { loading: true, icon: 'lucide:rss' },
      { before: '<div data-before />', 'loading-main': '<h2 data-heading>Conversations</h2>', 'loading-aside': '<aside data-panel />', 'loading-bar': '<span data-bar>Syncing</span>' },
    )
    expect(w.find('[data-main]').exists()).toBe(false)
    expect(w.find('[data-before]').exists()).toBe(true)
    expect(w.find('[data-heading]').text()).toBe('Conversations')
    expect(w.find('[data-panel]').exists()).toBe(true)
    expect(w.find('[data-bar]').exists()).toBe(true)
    expect(w.find('[data-skeleton-current]').exists()).toBe(true)
  })

  it('falls back to a generic list and two panels when the page declares nothing', async () => {
    const w = await setup({ loading: true })
    expect(w.findAll('[data-skeleton-row]')).toHaveLength(4)
    expect(w.find('[data-skeleton-bar]').exists()).toBe(false)
  })
})
