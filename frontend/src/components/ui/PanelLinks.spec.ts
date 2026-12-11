import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import PanelLinks from './PanelLinks.vue'

describe('PanelLinks', () => {
  it('renders one link per entry, its meta on the right and an error in the danger tone', () => {
    const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/', component: { template: '<i />' } }] })
    const w = mount(PanelLinks, {
      props: {
        links: [
          { key: 1, to: '/a', icon: 'lucide:rss', label: 'Alpha', meta: 'Feed' },
          { key: 2, to: '/b', icon: 'lucide:calendar', label: 'Beta', meta: 'Error', error: true },
        ],
      },
      global: { plugins: [router], stubs: { Icon: true } },
    })
    expect(w.findAll('a')).toHaveLength(2)
    expect(w.find('a[href="/a"]').text()).toContain('Alpha')
    expect(w.findAll('a')[1].find('.text-danger-ink').text()).toBe('Error')
    expect(w.findAll('a')[0].find('.text-danger-ink').exists()).toBe(false)
  })
})
