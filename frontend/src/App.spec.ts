import { mount } from '@vue/test-utils'
import { createPinia } from 'pinia'
import { describe, expect, it } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import App from './App.vue'

function setup(at = '/') {
  const history = createMemoryHistory()
  history.replace(at)
  const router = createRouter({
    history,
    routes: [
      { path: '/chat/:uuid', name: 'chat', component: { template: '<i />' } },
      { path: '/', name: 'new', component: { template: '<i />' } },
      ...['notifications', 'conversations', 'projects', 'library', 'scheduled-tasks', 'customize', 'profile', 'memory'].map((name) => ({ path: `/${name}`, name, component: { template: '<i />' } })),
      { path: '/login', name: 'login', component: { template: '<i />' }, meta: { public: true } },
    ],
  })
  const stubs = { ToastHost: true, ConfirmDialog: true, AppShell: { template: '<main data-shell><slot /></main>' } }
  return { router, mount: () => mount(App, { global: { plugins: [router, createPinia()], stubs } }) }
}

describe('App', () => {
  it('paints a splash, not a blank screen, until the first navigation resolves', async () => {
    const { router, mount: mountApp } = setup()
    const wrapper = mountApp()
    expect(wrapper.find('[role="status"]').exists()).toBe(true)
    expect(wrapper.find('[data-shell]').exists()).toBe(false)
    expect(wrapper.findAll('nav[aria-label] a')).toHaveLength(6)
    expect(wrapper.find('[data-skeleton-row]').exists()).toBe(true)

    await router.push('/')
    expect(wrapper.find('[role="status"]').exists()).toBe(false)
    expect(wrapper.find('[data-shell]').exists()).toBe(true)
  })

  it('renders a public route bare, with no shell and no splash', async () => {
    const { router, mount: mountApp } = setup()
    await router.push('/login')
    const wrapper = mountApp()
    expect(wrapper.find('[data-shell]').exists()).toBe(false)
    expect(wrapper.find('[role="status"]').exists()).toBe(false)
  })

  it('sketches the thread of a conversation address, and nothing under a blank page otherwise', () => {
    const chat = setup('/chat/abc').mount()
    expect(chat.find('textarea').exists()).toBe(true)
    expect(chat.find('[data-skeleton-signature]').exists()).toBe(true)
    expect(setup('/projects').mount().find('textarea').exists()).toBe(false)
  })
})
