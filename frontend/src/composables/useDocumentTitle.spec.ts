import { beforeEach, describe, expect, it } from 'vitest'
import { createPinia, setActivePinia } from 'pinia'
import { defineComponent, h, nextTick, ref } from 'vue'
import { mount } from '@vue/test-utils'
import { createMemoryHistory, createRouter } from 'vue-router'
import { useInboxStore } from '@/stores/inbox'
import { useSidebarStore } from '@/stores/sidebar'
import { composeTitle, useDocumentTitle, usePageTitle } from './useDocumentTitle'

describe('composeTitle', () => {
  it.each([
    ['Memories', 0, 'Memories · Ada'],
    ['Memories', 3, '(3) Memories · Ada'],
    [null, 0, 'Ada'],
    [null, 2, '(2) Ada'],
  ])('%s with %i unread → %s', (page, unread, expected) => {
    expect(composeTitle(page, unread)).toBe(expected)
  })
})

const stub = defineComponent({ render: () => h('div') })

async function setup() {
  const pinia = createPinia()
  setActivePinia(pinia)
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/memory', component: stub, meta: { titleKey: 'memory.heading' } },
      { path: '/projects', component: stub, meta: { titleKey: 'project.heading' } },
      { path: '/bare', component: stub },
    ],
  })
  await router.push('/memory')
  const wrapper = mount(defineComponent({ setup: () => (useDocumentTitle(), () => h('div')) }), { global: { plugins: [pinia, router] } })
  return { router, wrapper, sidebar: useSidebarStore() }
}

beforeEach(() => {
  document.title = ''
})

describe('useDocumentTitle', () => {
  it('names the page after its route, and follows navigation', async () => {
    const { router } = await setup()
    expect(document.title).toBe('memory.heading · Ada')
    await router.push('/projects')
    await nextTick()
    expect(document.title).toBe('project.heading · Ada')
    await router.push('/bare')
    await nextTick()
    expect(document.title).toBe('Ada')
  })

  it('shows the unread badge only while something is unread', async () => {
    const { sidebar } = await setup()
    sidebar.unreadTotal = 2
    await nextTick()
    expect(document.title).toBe('(2) memory.heading · Ada')
    sidebar.unreadTotal = 0
    await nextTick()
    expect(document.title).toBe('memory.heading · Ada')
  })

  it('adds the inbox to the unread conversations', async () => {
    const { sidebar } = await setup()
    sidebar.unreadTotal = 2
    useInboxStore().set(3)
    await nextTick()
    expect(document.title).toBe('(5) memory.heading · Ada')
  })

  it('lets a view override the page name live, then gives it back when it unmounts', async () => {
    const { router } = await setup()
    const title = ref<string | null>('First')
    const view = mount(defineComponent({ setup: () => (usePageTitle(() => title.value), () => h('div')) }))
    await nextTick()
    expect(document.title).toBe('First · Ada')
    title.value = 'Renamed'
    await nextTick()
    expect(document.title).toBe('Renamed · Ada')
    title.value = null
    await nextTick()
    expect(document.title).toBe('memory.heading · Ada')
    title.value = 'Again'
    await nextTick()
    view.unmount()
    await nextTick()
    expect(document.title).toBe('memory.heading · Ada')
    expect(router.currentRoute.value.path).toBe('/memory')
  })
})
