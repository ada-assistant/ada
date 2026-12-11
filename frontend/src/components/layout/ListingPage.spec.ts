import { mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import { ApiError } from '@/api/client'
import ListingPage from './ListingPage.vue'

async function setup(props: Record<string, unknown> = {}) {
  const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/', component: { template: '<i />' } }] })
  await router.push('/')
  return mount(ListingPage, {
    props: { title: 'Things', ...props },
    slots: {
      default: '<div data-card />',
      tabs: '<div data-tabs />',
      tools: '<div data-tools />',
      action: '<div data-action />',
      empty: '<div data-empty />',
    },
    global: { plugins: [router] },
  })
}

describe('ListingPage', () => {
  beforeEach(() => setActivePinia(createPinia()))

  it('renders the cards under a header holding the tabs, the tools and the action', async () => {
    const wrapper = await setup()
    expect(wrapper.find('[data-card]').exists()).toBe(true)
    expect(wrapper.find('h1').text()).toBe('Things')
    for (const part of ['tabs', 'tools', 'action']) expect(wrapper.find(`[data-${part}]`).exists()).toBe(true)
  })

  it('shows a skeleton while loading', async () => {
    const wrapper = await setup({ loading: true })
    expect(wrapper.find('[data-skeleton-card]').exists()).toBe(true)
    expect(wrapper.find('[data-card]').exists()).toBe(false)
  })

  it('shows the empty slot with the action alone, unless toolsWhenEmpty', async () => {
    const empty = await setup({ empty: true })
    expect(empty.find('[data-empty]').exists()).toBe(true)
    expect(empty.find('[data-tools]').exists()).toBe(false)
    expect(empty.find('[data-tabs]').exists()).toBe(false)
    expect(empty.find('[data-action]').exists()).toBe(true)
    const kept = await setup({ empty: true, toolsWhenEmpty: true })
    expect(kept.find('[data-tools]').exists()).toBe(true)
    expect(kept.find('[data-tabs]').exists()).toBe(true)
  })

  it('keeps the tabs and the tools on screen while loading', async () => {
    const wrapper = await setup({ loading: true, empty: true })
    expect(wrapper.find('[data-tools]').exists()).toBe(true)
    expect(wrapper.find('[data-tabs]').exists()).toBe(true)
  })

  it('shapes the card meta and the tile like the cards it stands in for', async () => {
    const badges = await setup({ loading: true, skeletonMeta: 'badges', skeletonIcon: 'lucide:rss' })
    expect(badges.findAll('[data-skeleton-meta] .h-5')).toHaveLength(8)
    expect(badges.find('[data-skeleton-card] .ring-1.bg-fill').exists()).toBe(true)
    const text = await setup({ loading: true })
    expect(text.find('[data-skeleton-meta]').exists()).toBe(true)
    expect(text.findAll('[data-skeleton-meta] .h-5')).toHaveLength(0)
  })

  it('lists rows instead of cards when asked to, skeleton included', async () => {
    const wrapper = await setup({ list: true })
    expect(wrapper.find('ul [data-card]').exists()).toBe(true)
    const loading = await setup({ list: true, loading: true })
    expect(loading.findAll('[data-skeleton-row]')).toHaveLength(4)
    expect(loading.find('[data-skeleton-card]').exists()).toBe(false)
  })

  it('shows "no results" during a search', async () => {
    const wrapper = await setup({ noResults: true })
    expect(wrapper.text()).toContain('common.search_empty')
    expect(wrapper.find('[data-card]').exists()).toBe(false)
  })

  it('emits retry from the error state', async () => {
    const wrapper = await setup({ error: new ApiError(500, 'boom') })
    await wrapper.findAll('button').at(-1)!.trigger('click')
    expect(wrapper.emitted('retry')).toHaveLength(1)
  })
})
