import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import { setLocale } from '@/composables/useTrans'
import CalendarFormView from './CalendarFormView.vue'

const json = (body: unknown, url: string, status = 200) => {
  const response = new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } })
  Object.defineProperty(response, 'url', { value: url })
  return response
}

type Validation = { valid: boolean; upcoming_count: number; error?: string | null }

async function setup(path: string, validate: (url: string) => Promise<Validation> = async () => ({ valid: true, upcoming_count: 0 })) {
  const sent: { method: string; body: unknown }[] = []
  vi.stubGlobal(
    'fetch',
    vi.fn(async (input: RequestInfo | URL) => {
      const request = input instanceof Request ? input : new Request(String(input))
      if (new URL(request.url).pathname.endsWith('/validate')) {
        const { url } = (await request.clone().json()) as { url: string }
        return json(await validate(url), request.url)
      }
      if (request.method !== 'GET') sent.push({ method: request.method, body: await request.clone().json() })
      return json(request.method === 'GET' ? { calendars: [{ id: 3, label: 'Work', url_host: 'calendar.google.com' }] } : { id: 3, label: 'Work' }, request.url, request.method === 'POST' ? 201 : 200)
    }),
  )
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/settings/customize', name: 'customize', component: { template: '<i />' } },
      { path: '/settings/calendars/:id', name: 'calendar', component: { template: '<i />' } },
      { path: '/settings/calendars/new', component: CalendarFormView },
      { path: '/settings/calendars/:id/edit', component: CalendarFormView },
    ],
  })
  await router.push(path)
  const wrapper = mount(CalendarFormView, { global: { plugins: [router], stubs: { PageHeader: true } } })
  await flushPromises()
  return { wrapper, router, sent }
}

describe('CalendarFormView', () => {
  beforeEach(async () => {
    setActivePinia(createPinia())
    await setLocale('en')
  })
  afterEach(() => vi.unstubAllGlobals())

  it('opens one provider at a time, its steps as a numbered list', async () => {
    const { wrapper } = await setup('/settings/calendars/new')
    const toggles = wrapper.findAll('button[aria-expanded]')
    expect(toggles).toHaveLength(5)
    // Google is open by default
    expect(toggles[0].attributes('aria-expanded')).toBe('true')
    expect(wrapper.find('#provider-google').findAll('li')).toHaveLength(3)

    await toggles[1].trigger('click')
    expect(toggles[0].attributes('aria-expanded')).toBe('false')
    expect(toggles[1].attributes('aria-expanded')).toBe('true')
  })

  it('creates a calendar and opens its page', async () => {
    const { wrapper, router, sent } = await setup('/settings/calendars/new')
    await wrapper.find('input#label').setValue('Work')
    await wrapper.find('input#url').setValue('webcal://example.org/work.ics')
    await wrapper.find('form').trigger('submit')
    await flushPromises()
    expect(sent[0]).toEqual({ method: 'POST', body: { label: 'Work', url: 'webcal://example.org/work.ics' } })
    expect(router.currentRoute.value.name).toBe('calendar')
    expect(router.currentRoute.value.params.id).toBe('3')
  })

  it('keeps the stored secret URL on edit when the field is left blank', async () => {
    const { wrapper, sent } = await setup('/settings/calendars/3/edit')
    expect((wrapper.find('input#label').element as HTMLInputElement).value).toBe('Work')
    expect((wrapper.find('input#url').element as HTMLInputElement).value).toBe('')
    await wrapper.find('form').trigger('submit')
    await flushPromises()
    expect(sent[0]).toEqual({ method: 'PUT', body: { label: 'Work', url: null } })
  })

  describe('link validation', () => {
    beforeEach(() => vi.useFakeTimers())
    afterEach(() => vi.useRealTimers())

    it('checks the link 600 ms after the last keystroke and says how many events it found', async () => {
      const validate = vi.fn(async () => ({ valid: true, upcoming_count: 4 }))
      const { wrapper } = await setup('/settings/calendars/new', validate)
      const input = wrapper.find('input#url')

      await input.setValue('https://example.org/a.ics')
      await vi.advanceTimersByTimeAsync(400)
      await input.setValue('https://example.org/b.ics')
      await vi.advanceTimersByTimeAsync(400)
      expect(validate).not.toHaveBeenCalled()

      await vi.advanceTimersByTimeAsync(300)
      await flushPromises()
      expect(validate).toHaveBeenCalledTimes(1)
      expect(validate).toHaveBeenCalledWith('https://example.org/b.ics')
      expect(wrapper.find('[role="status"]').text()).toBe('Valid link · 4 upcoming events found')
    })

    it('reports why a link is refused and marks the field invalid', async () => {
      const { wrapper } = await setup('/settings/calendars/new', async () => ({ valid: false, upcoming_count: 0, error: 'HTTP 404' }))
      await wrapper.find('input#url').setValue('https://example.org/gone.ics')
      await vi.advanceTimersByTimeAsync(700)
      await flushPromises()
      expect(wrapper.find('[role="alert"]').text()).toBe('The link returns an error 404')
      expect(wrapper.find('input#url').attributes('aria-invalid')).toBe('true')
    })

    it('drops the answer to a link that was replaced while it was in flight', async () => {
      let release: (v: Validation) => void = () => undefined
      const slow = new Promise<Validation>((resolve) => (release = resolve))
      const { wrapper } = await setup('/settings/calendars/new', (url) => (url.endsWith('old.ics') ? slow : Promise.resolve({ valid: true, upcoming_count: 1 })))
      const input = wrapper.find('input#url')

      await input.setValue('https://example.org/old.ics')
      await vi.advanceTimersByTimeAsync(700)
      await input.setValue('https://example.org/new.ics')
      await vi.advanceTimersByTimeAsync(700)
      await flushPromises()
      release({ valid: false, upcoming_count: 0, error: 'unreachable' })
      await flushPromises()

      expect(wrapper.find('[role="alert"]').exists()).toBe(false)
      expect(wrapper.find('[role="status"]').text()).toContain('1 upcoming event found')
    })

    it('stays quiet while the field is empty', async () => {
      const { wrapper } = await setup('/settings/calendars/new')
      await wrapper.find('input#url').setValue('   ')
      await vi.advanceTimersByTimeAsync(700)
      expect(wrapper.find('[role="status"]').exists()).toBe(false)
    })
  })
})
