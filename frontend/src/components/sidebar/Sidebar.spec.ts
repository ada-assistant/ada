import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import { useAuthStore } from '@/stores/auth'
import { useInboxStore } from '@/stores/inbox'
import { useSidebarStore } from '@/stores/sidebar'
import Sidebar from './Sidebar.vue'

const page = { template: '<i />' }
const names = ['notifications', 'conversations', 'projects', 'library', 'scheduled-tasks', 'customize', 'feeds', 'new', 'profile', 'memory', 'login']
const routes = [
  ...names.map((name) => ({ path: `/${name === 'customize' || name === 'feeds' ? `settings/${name}` : name}`, name, component: page })),
  { path: '/chat/:uuid', name: 'chat', component: page },
]

async function render(path: string, { loaded = true, signedIn = true, hasMore = false } = {}) {
  setActivePinia(createPinia())
  if (signedIn) useAuthStore().session = { user: { name: 'Ada Lovelace', email: 'ada@example.com', first_name: 'Ada', last_name: 'Lovelace' } } as never
  const sidebar = useSidebarStore()
  sidebar.load = vi.fn(async () => undefined)
  sidebar.loaded = loaded
  sidebar.hasMore = hasMore
  const router = createRouter({ history: createMemoryHistory(), routes })
  await router.push(path)
  const wrapper = mount(Sidebar, { attachTo: document.body, global: { plugins: [router], stubs: { Icon: true } } })
  await flushPromises()
  return wrapper
}

describe('Sidebar', () => {
  beforeEach(() => {
    document.body.innerHTML = ''
  })

  it('has a flat six-entry navigation, the current section marked', async () => {
    const w = await render('/projects')
    const links = w.findAll('nav[aria-label] a')
    expect(links).toHaveLength(6)
    expect(links.map((l) => l.attributes('href'))).toEqual(['/conversations', '/projects', '/library', '/scheduled-tasks', '/notifications', '/settings/customize'])
    expect(links.filter((l) => l.attributes('aria-current') === 'page')).toHaveLength(1)
    expect(links[1].attributes('aria-current')).toBe('page')
    w.unmount()
  })

  it('counts the unread notifications on the notifications entry, and shows nothing at zero', async () => {
    const w = await render('/projects')
    const inbox = w.findAll('nav[aria-label] a')[4]
    expect(inbox.text()).toBe('sidebar.inbox')
    useInboxStore().apply({ type: 'notification', unread: 3, badge: 3 })
    await flushPromises()
    expect(inbox.text()).toContain('3')
    expect(inbox.find('[aria-label="sidebar.unread_count"]').exists()).toBe(true)
    w.unmount()
  })

  it('keeps Personnaliser current on every settings page', async () => {
    const w = await render('/settings/feeds')
    expect(w.findAll('nav[aria-label] a')[5].attributes('aria-current')).toBe('page')
    w.unmount()
  })

  it('opens the account menu from a named trigger, with the name and e-mail on top', async () => {
    const w = await render('/projects')
    const trigger = w.find('button[aria-controls="user-menu-panel"]')
    expect(trigger.attributes('aria-label')).toBe('sidebar.account_menu')
    expect(trigger.text()).toContain('Ada Lovelace')
    await trigger.trigger('click')
    await flushPromises()
    const menu = w.find('#user-menu-panel')
    expect(menu.classes()).not.toContain('hidden')
    expect(menu.text()).toContain('ada@example.com')
    // profile, memory, keyboard shortcuts, sign out
    expect(menu.findAll('[role="menuitem"]')).toHaveLength(4)
    w.unmount()
  })

  it('closes on Escape and gives the focus back to the trigger', async () => {
    const w = await render('/projects')
    const trigger = w.find('button[aria-controls="user-menu-panel"]')
    await trigger.trigger('click')
    await flushPromises()
    document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }))
    await flushPromises()
    expect(w.find('#user-menu-panel').classes()).toContain('hidden')
    expect(document.activeElement).toBe(trigger.element)
    w.unmount()
  })

  it('shows the New conversation pill', async () => {
    const w = await render('/projects')
    expect(w.find('a[href="/new"]').text()).toContain('sidebar.new_conversation')
    w.unmount()
  })

  it('keeps the navigation and the New conversation pill real while the list loads, and only skeletons the rows', async () => {
    const w = await render('/projects', { loaded: false })
    expect(w.findAll('nav[aria-label] a')).toHaveLength(6)
    expect(w.find('a[href="/new"]').exists()).toBe(true)
    expect(w.find('[role="status"]').exists()).toBe(true)
    expect(w.findAll('[data-skeleton-row]')).toHaveLength(8)
    w.unmount()
  })

  it('shows the real rows, no skeleton, once the list is loaded', async () => {
    const w = await render('/projects')
    expect(w.find('[role="status"]').exists()).toBe(false)
    w.unmount()
  })

  it('does not fetch by itself: the shell owns the load', async () => {
    const w = await render('/projects', { loaded: false })
    expect(useSidebarStore().load).not.toHaveBeenCalled()
    w.unmount()
  })

  it('skeletons the account footer until the session is known', async () => {
    const w = await render('/projects', { loaded: false, signedIn: false })
    expect(w.find('[data-skeleton-user]').exists()).toBe(true)
    expect(w.find('button[aria-controls="user-menu-panel"]').exists()).toBe(false)
    w.unmount()
  })

  describe('the end of the recents', () => {
    it('points to the listing when there are more conversations than shown', async () => {
      const w = await render('/projects', { hasMore: true })
      const more = w.findAll('a').find((a) => a.text().includes('sidebar.see_all'))!
      expect(more.attributes('href')).toBe('/conversations')
      w.unmount()
    })

    it('shows no link once the whole list is there', async () => {
      const w = await render('/projects', { hasMore: false })
      expect(w.findAll('a').some((a) => a.text().includes('sidebar.see_all'))).toBe(false)
      w.unmount()
    })
  })
})
