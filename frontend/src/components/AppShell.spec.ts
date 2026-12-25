import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { nextTick } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import { useShell } from '@/composables/useShell'
import { useInboxStore } from '@/stores/inbox'
import { useSidebarStore } from '@/stores/sidebar'
import { goUp } from '@/lib/pageScroll'
import AppShell from './AppShell.vue'

vi.mock('@/lib/pageScroll', async (original) => ({ ...(await original<typeof import('@/lib/pageScroll')>()), goUp: vi.fn(async () => undefined) }))

describe('AppShell', () => {
  it('loads the sidebar once mounted: the sidebar itself is only presentational', async () => {
    setActivePinia(createPinia())
    const sidebar = useSidebarStore()
    sidebar.load = vi.fn(async () => undefined)
    const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/', component: { template: '<i />' } }] })
    await router.push('/')
    const stubs = { Sidebar: true, CommandPalette: true, PasskeyPrompt: true, NotificationPrompt: true, OfflineBanner: true }
    const wrapper = mount(AppShell, { global: { plugins: [router], stubs } })
    await flushPromises()
    expect(sidebar.load).toHaveBeenCalledTimes(1)
    wrapper.unmount()
  })

  it('puts the badge of the inbox store on the app icon, not the sum of the two counters', async () => {
    const setAppBadge = vi.fn().mockResolvedValue(undefined)
    const clearAppBadge = vi.fn().mockResolvedValue(undefined)
    vi.stubGlobal('navigator', { ...navigator, setAppBadge, clearAppBadge })
    setActivePinia(createPinia())
    const sidebar = useSidebarStore()
    sidebar.load = vi.fn(async () => undefined)
    const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/', component: { template: '<i />' } }] })
    await router.push('/')
    const stubs = { Sidebar: true, CommandPalette: true, PasskeyPrompt: true, NotificationPrompt: true, OfflineBanner: true }
    const wrapper = mount(AppShell, { global: { plugins: [router], stubs } })
    sidebar.unreadTotal = 1
    useInboxStore().set(1)
    useInboxStore().setBadge(1)
    await flushPromises()

    expect(setAppBadge).toHaveBeenLastCalledWith(1)

    useInboxStore().setBadge(0)
    await flushPromises()
    expect(clearAppBadge).toHaveBeenCalled()
    wrapper.unmount()
    vi.unstubAllGlobals()
  })

  describe('drawer', () => {
    it.each([
      { name: 'a link to another page', target: '/chat/b' },
      { name: 'a link to the current page', target: '/chat/a' },
    ])('closes on $name', async ({ target }) => {
      setActivePinia(createPinia())
      useSidebarStore().load = vi.fn(async () => undefined)
      const page = { template: '<i />' }
      const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/chat/:uuid', component: page }] })
      await router.push('/chat/a')
      const stubs = { Sidebar: true, CommandPalette: true, PasskeyPrompt: true, NotificationPrompt: true, OfflineBanner: true }
      const wrapper = mount(AppShell, { global: { plugins: [router], stubs } })
      const shell = useShell()
      shell.openDrawer()
      await nextTick()
      expect(wrapper.find('#sidebar-nav').classes()).toContain('drawer-open')

      await router.push(target)
      await flushPromises()
      expect(wrapper.find('#sidebar-nav').classes()).not.toContain('drawer-open')
      wrapper.unmount()
    })
  })

  describe('edge swipe', () => {
    afterEach(() => vi.unstubAllGlobals())

    const touch = (type: string, clientX: number) => {
      const event = new Event(type, { bubbles: true, cancelable: true })
      const point = { clientX, clientY: 100 }
      Object.assign(event, { touches: [point], changedTouches: [point] })
      document.dispatchEvent(event)
    }

    it('takes the closed drawer of a phone out of reach of the keyboard and of a screen reader', async () => {
      setActivePinia(createPinia())
      useSidebarStore().load = vi.fn(async () => undefined)
      vi.stubGlobal('matchMedia', () => ({ matches: true, addEventListener: () => undefined, removeEventListener: () => undefined }))
      const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/', component: { template: '<i />' } }] })
      await router.push('/')
      const stubs = { Sidebar: true, CommandPalette: true, PasskeyPrompt: true, NotificationPrompt: true, OfflineBanner: true }
      const wrapper = mount(AppShell, { attachTo: document.body, global: { plugins: [router], stubs } })
      const panel = wrapper.find('#sidebar-nav')
      const away = () => panel.element.hasAttribute('inert') || (panel.element as HTMLElement).inert === true
      expect(away()).toBe(true)

      useShell().openDrawer()
      await nextTick()
      expect(away()).toBe(false)

      useShell().closeDrawer()
      await nextTick()
      expect(away()).toBe(true)
      wrapper.unmount()
      vi.unstubAllGlobals()
    })

    it('keeps the panel under the finger until the open state is applied, so it never snaps closed and replays', async () => {
      setActivePinia(createPinia())
      useSidebarStore().load = vi.fn(async () => undefined)
      vi.stubGlobal('matchMedia', () => ({ matches: true, addEventListener: () => undefined, removeEventListener: () => undefined }))
      const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/', component: { template: '<i />' } }] })
      await router.push('/')
      const stubs = { Sidebar: true, CommandPalette: true, PasskeyPrompt: true, NotificationPrompt: true, OfflineBanner: true }
      const wrapper = mount(AppShell, { attachTo: document.body, global: { plugins: [router], stubs } })
      const panel = wrapper.find('#sidebar-nav')
      Object.defineProperty(panel.element, 'offsetWidth', { value: 300 })

      touch('touchstart', 5)
      touch('touchmove', 40)
      touch('touchmove', 250)
      await nextTick()
      expect(panel.classes()).toContain('drawer-dragging')
      expect((panel.element as HTMLElement).style.transform).toBe('translateX(-55px)')

      touch('touchend', 250)
      expect((panel.element as HTMLElement).style.transform).toBe('translateX(-55px)')

      await nextTick()
      await nextTick()
      expect(panel.classes()).toContain('drawer-open')
      expect(panel.classes()).not.toContain('drawer-dragging')
      expect((panel.element as HTMLElement).style.transform).toBe('')
      wrapper.unmount()
    })

    it.each([
      { name: 'a rightward swipe leaves the open drawer open', from: 50, to: 300, stays: true },
      { name: 'a leftward swipe closes the open drawer', from: 300, to: 50, stays: false },
    ])('$name', async ({ from, to, stays }) => {
      setActivePinia(createPinia())
      useSidebarStore().load = vi.fn(async () => undefined)
      vi.stubGlobal('matchMedia', () => ({ matches: true, addEventListener: () => undefined, removeEventListener: () => undefined }))
      const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/', component: { template: '<i />' } }] })
      await router.push('/')
      const stubs = { Sidebar: true, CommandPalette: true, PasskeyPrompt: true, NotificationPrompt: true, OfflineBanner: true }
      const wrapper = mount(AppShell, { attachTo: document.body, global: { plugins: [router], stubs } })
      const panel = wrapper.find('#sidebar-nav')
      Object.defineProperty(panel.element, 'offsetWidth', { value: 300 })

      touch('touchstart', 5)
      touch('touchmove', 40)
      touch('touchmove', 250)
      touch('touchend', 250)
      await nextTick()
      await nextTick()
      expect(panel.classes()).toContain('drawer-open')

      touch('touchstart', from)
      touch('touchmove', from + Math.sign(to - from) * 10)
      touch('touchmove', to)
      touch('touchend', to)
      await nextTick()
      await nextTick()
      expect(panel.classes().includes('drawer-open')).toBe(stays)
      wrapper.unmount()
    })

    it('goes back from where the finger let go', async () => {
      setActivePinia(createPinia())
      useSidebarStore().load = vi.fn(async () => undefined)
      vi.stubGlobal('matchMedia', () => ({ matches: true, addEventListener: () => undefined, removeEventListener: () => undefined }))
      const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/', component: { template: '<i />' } }] })
      await router.push('/')
      const stubs = { Sidebar: true, CommandPalette: true, PasskeyPrompt: true, NotificationPrompt: true, OfflineBanner: true }
      const wrapper = mount(AppShell, { attachTo: document.body, global: { plugins: [router], stubs } })
      Object.defineProperty(wrapper.find('#sidebar-nav').element, 'offsetWidth', { value: 300 })
      const shell = useShell()
      shell.backTo.value = '/list'

      touch('touchstart', 5)
      touch('touchmove', 40)
      touch('touchmove', 250)
      touch('touchend', 250)

      expect(goUp).toHaveBeenCalledWith(router, '/list', { swipe: 245 })
      shell.backTo.value = null
      wrapper.unmount()
    })

    it('moves the page with the finger and lets it glide back when the swipe stops short', async () => {
      setActivePinia(createPinia())
      useSidebarStore().load = vi.fn(async () => undefined)
      vi.stubGlobal('matchMedia', () => ({ matches: true, addEventListener: () => undefined, removeEventListener: () => undefined }))
      const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/', component: { template: '<i />' } }] })
      await router.push('/')
      const stubs = { Sidebar: true, CommandPalette: true, PasskeyPrompt: true, NotificationPrompt: true, OfflineBanner: true }
      const wrapper = mount(AppShell, { attachTo: document.body, global: { plugins: [router], stubs } })
      const shell = useShell()
      shell.backTo.value = '/list'
      const content = wrapper.find('#main-content').element as HTMLElement
      vi.mocked(goUp).mockClear()

      touch('touchstart', 5)
      touch('touchmove', 40)
      touch('touchmove', 100)
      expect(content.style.transform).toBe('translateX(95px)')
      expect(content.classList.contains('page-swiping')).toBe(true)
      // a slow drag: speed alone must not commit it
      vi.spyOn(Date, 'now').mockReturnValue(Date.now() + 5000)
      touch('touchend', 100)
      vi.mocked(Date.now).mockRestore()

      expect(goUp).not.toHaveBeenCalled()
      expect(content.style.transform).toBe('')
      expect(content.classList.contains('page-settling')).toBe(true)
      shell.backTo.value = null
      wrapper.unmount()
    })
  })
})
