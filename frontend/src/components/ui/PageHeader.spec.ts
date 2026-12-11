import { mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import { createRouter, createMemoryHistory, createWebHistory } from 'vue-router'
import { useShell } from '@/composables/useShell'
import PageHeader from './PageHeader.vue'

const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/', component: { template: '<div />' } }, { path: '/x', component: { template: '<div />' } }] })
const render = (props: Record<string, unknown>) => mount(PageHeader, { props, global: { plugins: [router] } })

describe('PageHeader', () => {
  it('shows the drawer button on a root screen and a back link on a child one', () => {
    expect(render({ title: 'Projects' }).find('button').exists()).toBe(true)
    const child = render({ title: 'Project', backTo: '/' })
    expect(child.find('a').exists()).toBe(true)
    expect(child.find('button').exists()).toBe(false)
  })

  it('goes back in the history when the parent is the previous page, and leaves a modified click alone', async () => {
    // goUp reads the browser's history state, which a memory history never writes
    const web = createRouter({ history: createWebHistory(), routes: router.options.routes })
    const back = vi.spyOn(web, 'back')
    await web.push('/')
    await web.push('/x')
    const w = mount(PageHeader, { props: { title: 'X', backTo: '/' }, global: { plugins: [web] } })
    await w.find('a').trigger('click', { metaKey: true })
    expect(back).not.toHaveBeenCalled()
    await w.find('a').trigger('click')
    expect(back).toHaveBeenCalledOnce()
  })

  it('renders no leading control when asked for none', () => {
    const w = render({ title: 'Projects', leading: 'none' })
    expect(w.find('button').exists()).toBe(false)
    expect(w.find('a').exists()).toBe(false)
  })

  it('forces the menu even when a way up exists, and cannot go back without one', () => {
    expect(render({ backTo: '/', leading: 'menu' }).find('button').exists()).toBe(true)
    expect(render({ leading: 'back' }).find('a').exists()).toBe(false)
  })

  it('renders the title and the actions', () => {
    const w = mount(PageHeader, { props: { title: 'Projects' }, slots: { actions: '<i class="act" />' }, global: { plugins: [router] } })
    expect(w.find('h1').text()).toBe('Projects')
    expect(w.find('.act').exists()).toBe(true)
  })

  it('floats the leading control and the actions as pills, unless the actions bring their own surface', () => {
    const slots = { actions: '<i class="act" />' }
    const pills = mount(PageHeader, { props: { title: 'X' }, slots, global: { plugins: [router] } })
    expect(pills.find('button').classes()).toContain('header-pill')
    expect(pills.find('.act').element.parentElement?.classList.contains('header-pill')).toBe(true)
    const bare = mount(PageHeader, { props: { title: 'X', pillActions: false }, slots, global: { plugins: [router] } })
    expect(bare.find('.act').element.parentElement?.classList.contains('header-pill')).toBe(false)
    expect(render({ title: 'X' }).find('.header-pill--group').exists()).toBe(false)
  })

  it('marks the bar once content has scrolled under it, for its colour fade', async () => {
    const shell = useShell()
    shell.scrollTop.value = 0
    const w = render({ title: 'Projects' })
    expect(w.find('header').attributes('data-scrolled')).toBeUndefined()
    shell.scrollTop.value = 12
    await w.vm.$nextTick()
    expect(w.find('header').attributes('data-scrolled')).toBeDefined()
    shell.scrollTop.value = 0
  })

  it('shows a listing title in the bar only after the big one has scrolled away', async () => {
    const shell = useShell()
    shell.scrollTop.value = 0
    const w = render({ title: 'Projects', titleOnScroll: true })
    expect(w.find('h1').exists()).toBe(false)
    shell.scrollTop.value = 80
    await w.vm.$nextTick()
    expect(w.find('h1').text()).toBe('Projects')
    shell.scrollTop.value = 0
  })
})
