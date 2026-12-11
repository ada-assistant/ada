import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import FeedFormView from './FeedFormView.vue'

const json = (body: unknown, url: string) => {
  const response = new Response(JSON.stringify(body), { status: 200, headers: { 'Content-Type': 'application/json' } })
  Object.defineProperty(response, 'url', { value: url })
  return response
}

async function setup(discovered: { url: string; title: string }[]) {
  vi.stubGlobal('fetch', vi.fn((input: RequestInfo | URL) => Promise.resolve(json({ feeds: discovered }, (input instanceof Request ? input : new Request(String(input))).url))))
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/settings/customize', name: 'customize', component: { template: '<i />' } },
      { path: '/settings/feeds/new', component: FeedFormView },
    ],
  })
  await router.push('/settings/feeds/new')
  const wrapper = mount(FeedFormView, { global: { plugins: [router], stubs: { PageHeader: true } } })
  await flushPromises()
  return wrapper
}

const blurUrl = async (wrapper: Awaited<ReturnType<typeof setup>>, url: string) => {
  await wrapper.find('input#url').setValue(url)
  await wrapper.find('input#url').trigger('blur')
  await flushPromises()
}

describe('FeedFormView', () => {
  beforeEach(() => setActivePinia(createPinia()))
  afterEach(() => vi.unstubAllGlobals())

  it('fills the address and the blank name when the site advertises one feed', async () => {
    const wrapper = await setup([{ url: 'https://example.org/feed.xml', title: 'Example' }])
    await blurUrl(wrapper, 'https://example.org')
    expect((wrapper.find('input#url').element as HTMLInputElement).value).toBe('https://example.org/feed.xml')
    expect((wrapper.find('input#label').element as HTMLInputElement).value).toBe('Example')
  })

  it('lists several feeds as options and marks the chosen one, without clobbering a typed name', async () => {
    const wrapper = await setup([
      { url: 'https://example.org/a.xml', title: 'Alpha' },
      { url: 'https://example.org/b.xml', title: 'Beta' },
    ])
    await wrapper.find('input#label').setValue('My name')
    await blurUrl(wrapper, 'https://example.org')
    expect(wrapper.find('[role="status"]').text()).toContain('feed.discovered')

    const options = wrapper.findAll('button[aria-pressed]')
    expect(options).toHaveLength(2)
    await options[1].trigger('click')
    expect(options[1].attributes('aria-pressed')).toBe('true')
    expect(options[0].attributes('aria-pressed')).toBe('false')
    expect((wrapper.find('input#url').element as HTMLInputElement).value).toBe('https://example.org/b.xml')
    expect((wrapper.find('input#label').element as HTMLInputElement).value).toBe('My name')
  })

  it('says so when nothing was found', async () => {
    const wrapper = await setup([])
    await blurUrl(wrapper, 'https://nothing.example')
    // nothing found is the field's own error, not a status line
    expect(wrapper.find('[role="alert"]').text()).toContain('js.feed.none')
    expect(wrapper.find('[role="status"]').exists()).toBe(false)
  })
})
