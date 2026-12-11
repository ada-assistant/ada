import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { nextTick } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import { useShell } from '@/composables/useShell'
import CommandPalette from './CommandPalette.vue'

describe('CommandPalette', () => {
  afterEach(() => vi.unstubAllGlobals())

  it('shows a skeleton, not the empty message, when typing before the first response lands', async () => {
    let respond!: (response: Response) => void
    vi.stubGlobal('fetch', vi.fn(() => new Promise<Response>((r) => (respond = r))))
    HTMLDialogElement.prototype.showModal ??= function (this: HTMLDialogElement) {
      this.setAttribute('open', '')
    }
    const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/', component: { template: '<i />' } }] })
    const wrapper = mount(CommandPalette, { global: { plugins: [router], stubs: { Icon: true } } })

    useShell().openPalette()
    await nextTick()
    await nextTick()
    await wrapper.find('input').setValue('zzz')
    expect(wrapper.find('[role="status"]').exists()).toBe(true)
    expect(wrapper.findAll('[data-skeleton-row]')).toHaveLength(4)
    expect(wrapper.text()).not.toContain('palette.empty')

    const response = new Response(JSON.stringify({ conversations: [], projects: [] }), { status: 200, headers: { 'Content-Type': 'application/json' } })
    Object.defineProperty(response, 'url', { value: 'https://localhost/api/web/search/palette' })
    respond(response)
    await flushPromises()

    expect(wrapper.find('[role="status"]').exists()).toBe(false)
    expect(wrapper.text()).toContain('palette.empty')
    wrapper.unmount()
  })
})
