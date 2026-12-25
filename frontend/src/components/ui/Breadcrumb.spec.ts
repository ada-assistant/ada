import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import { nextTick } from 'vue'
import { useShell } from '@/composables/useShell'
import Breadcrumb from './Breadcrumb.vue'

async function setup(props: Record<string, unknown>) {
  const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/', component: { template: '<i />' } }] })
  await router.push('/')
  return mount(Breadcrumb, { props: { parentLabel: 'Projects', parentTo: '/', current: '', ...props }, global: { plugins: [router] } })
}

describe('Breadcrumb', () => {
  it('names the parent and where you are', async () => {
    const w = await setup({ current: 'Atlas' })
    expect(w.find('a').text()).toBe('Projects')
    expect(w.text()).toContain('Atlas')
  })

  it('shows only the current item on a phone', async () => {
    const w = await setup({ current: 'Atlas' })
    expect(w.find('a').classes()).toEqual(expect.arrayContaining(['hidden', 'sm:inline']))
    expect(w.find('span[aria-hidden="true"]').classes()).toEqual(expect.arrayContaining(['hidden', 'sm:inline']))
    expect(w.find('span.truncate').classes()).not.toContain('hidden')
  })

  it('holds the current item back on a phone until the heading it repeats has scrolled away', async () => {
    const shell = useShell()
    shell.scrollTop.value = 0
    const w = await setup({ current: 'Atlas' })
    expect(w.find('[data-current]').classes()).toContain('max-sm:opacity-0')
    shell.scrollTop.value = 80
    await nextTick()
    expect(w.find('[data-current]').classes()).not.toContain('max-sm:opacity-0')
    shell.scrollTop.value = 0
  })

  it('keeps the parent and puts a bar where a title still on its way will land', async () => {
    const w = await setup({ loading: true })
    expect(w.find('a').text()).toBe('Projects')
    expect(w.find('[data-skeleton-current]').exists()).toBe(true)
  })
})
