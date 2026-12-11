import { describe, expect, it } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createMemoryHistory, createRouter } from 'vue-router'
import OfflineView from './OfflineView.vue'

async function setup(redirect?: string) {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/offline', component: OfflineView },
      { path: '/', component: { template: '<i />' } },
      { path: '/memory', component: { template: '<i />' } },
    ],
  })
  await router.push({ path: '/offline', query: redirect ? { redirect } : {} })
  const wrapper = mount(OfflineView, { global: { plugins: [router] } })
  return { router, wrapper }
}

describe('OfflineView', () => {
  it('returns to the page the user was heading to as soon as the network is back', async () => {
    const { router } = await setup('/memory')
    window.dispatchEvent(new Event('online'))
    await flushPromises()
    expect(router.currentRoute.value.path).toBe('/memory')
  })

  it('ignores an external redirect target', async () => {
    const { router, wrapper } = await setup('//evil.test')
    await wrapper.find('button').trigger('click')
    await flushPromises()
    expect(router.currentRoute.value.path).toBe('/')
  })
})
