import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import { setLocale } from '@/composables/useTrans'
import TaskFormView from './TaskFormView.vue'

const presets = [
  { id: 'daily_briefing', icon: 'lucide:sun', title: 'Daily briefing', description: 'Your day', prompt: 'Brief me', frequency: 'daily', time: '07:30', weekday: null },
  { id: 'evening_preview', icon: 'lucide:moon', title: 'Evening preview', description: 'Tomorrow', prompt: 'Preview', frequency: 'daily', time: '20:00', weekday: null },
]
const tiers = [
  { name: 'fast', label: 'Fast', description: 'Quick', is_default: true, privacy: 'public', reasoning: null },
  { name: 'expert', label: 'Expert', description: 'Deep', is_default: false, privacy: 'private', reasoning: [{ name: 'off', label: 'Off', description: 'No thinking', is_default: true }, { name: 'deep', label: 'Deep', description: 'Thinks a lot', is_default: false }] },
]
const existing = { id: 4, title: 'Weekly review', description: 'Fridays', prompt: 'Review', model: 'expert', reasoning: 'deep', frequency: 'weekly', once_at: null, time: '09:00', weekday: 5, has_advanced_cron: false, active: true, trigger: 'schedule', feed_id: null, calendar_id: null, minutes_before: null, keywords: [] }
const watching = { ...existing, id: 6, frequency: 'daily', weekday: null, trigger: 'feed', feed_id: 12, keywords: ['symfony', 'php'] }
const sources = { feeds: [{ id: 12, label: 'Symfony Blog' }], calendars: [{ id: 3, label: 'Work' }] }

const json = (body: unknown, url: string, status = 200) => {
  const response = new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } })
  Object.defineProperty(response, 'url', { value: url })
  return response
}

async function setup(path: string, settle = true, available = sources) {
  const bodies: { method: string; path: string; body: unknown }[] = []
  vi.stubGlobal(
    'fetch',
    vi.fn(async (input: RequestInfo | URL) => {
      const request = input instanceof Request ? input : new Request(String(input))
      const pathname = new URL(request.url).pathname
      if (request.method !== 'GET') bodies.push({ method: request.method, path: pathname, body: await request.clone().json() })
      if (pathname === '/api/web/tiers') return json({ tiers }, request.url)
      if (pathname === '/api/web/feeds') return json({ feeds: available.feeds }, request.url)
      if (pathname === '/api/web/calendars') return json({ calendars: available.calendars }, request.url)
      if (pathname === '/api/web/scheduled-tasks/6' && request.method === 'GET') return json({ task: watching, runs: [] }, request.url)
      if (pathname === '/api/web/scheduled-tasks' && request.method === 'GET') return json({ tasks: [], presets }, request.url)
      if (pathname === '/api/web/scheduled-tasks/4' && request.method === 'GET') return json({ task: existing, runs: [] }, request.url)
      return json({ ...existing, id: 9 }, request.url, 201)
    }),
  )
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/scheduled-tasks', name: 'scheduled-tasks', component: { template: '<i />' } },
      { path: '/scheduled-tasks/new', name: 'scheduled-task-new', component: TaskFormView },
      { path: '/scheduled-tasks/:id', name: 'scheduled-task', component: { template: '<i />' } },
      { path: '/scheduled-tasks/:id/edit', component: TaskFormView },
    ],
  })
  await router.push(path)
  const wrapper = mount(TaskFormView, { global: { plugins: [router], stubs: { PageHeader: true } } })
  if (settle) await flushPromises()
  return { wrapper, router, bodies }
}

describe('TaskFormView', () => {
  beforeEach(async () => {
    setActivePinia(createPinia())
    await setLocale('en')
  })
  afterEach(() => vi.unstubAllGlobals())

  it('creating: the fields it fills itself stay real while the presets and the models load', async () => {
    const { wrapper } = await setup('/scheduled-tasks/new', false)
    expect(wrapper.find('input#title').exists()).toBe(true)
    expect(wrapper.findAll('[data-skeleton-preset]')).toHaveLength(3)
    expect(wrapper.findAll('[data-skeleton-control]')).toHaveLength(1)
    expect(wrapper.find('select#model').exists()).toBe(false)
    await flushPromises()
    expect(wrapper.findAll('[data-skeleton-preset]')).toHaveLength(0)
    expect(wrapper.find('select#model').exists()).toBe(true)
  })

  it('editing: every value waits behind a placeholder, the sections and labels do not, and no summary is made up', async () => {
    const { wrapper } = await setup('/scheduled-tasks/4/edit', false)
    expect(wrapper.find('input#title').exists()).toBe(false)
    expect(wrapper.findAll('.form-section-head').length).toBeGreaterThanOrEqual(2)
    expect(wrapper.find('label[for="title"]').exists()).toBe(true)
    expect(wrapper.find('[role="status"]').exists()).toBe(false)
    await flushPromises()
    expect((wrapper.find('input#title').element as HTMLInputElement).value).toBe('Weekly review')
    expect(wrapper.find('[data-skeleton-control]').exists()).toBe(false)
  })

  it('offers the presets when creating, and a preset fills the form and is marked chosen', async () => {
    const { wrapper, router } = await setup('/scheduled-tasks/new')
    const buttons = wrapper.findAll('button').filter((b) => b.text().includes('briefing') || b.text().includes('preview'))
    expect(buttons).toHaveLength(2)

    await buttons[0].trigger('click')
    await flushPromises()
    expect((wrapper.find('input#title').element as HTMLInputElement).value).toBe('Daily briefing')
    expect((wrapper.find('input#time').element as HTMLInputElement).value).toBe('07:30')
    expect(buttons[0].attributes('aria-pressed')).toBe('true')
    expect(router.currentRoute.value.query.preset).toBe('daily_briefing')
  })

  it('opens already filled from ?preset=', async () => {
    const { wrapper } = await setup('/scheduled-tasks/new?preset=evening_preview')
    expect((wrapper.find('input#title').element as HTMLInputElement).value).toBe('Evening preview')
    expect((wrapper.find('input#time').element as HTMLInputElement).value).toBe('20:00')
  })

  it('duplicates a task from ?from=', async () => {
    const { wrapper } = await setup('/scheduled-tasks/new?from=4')
    expect((wrapper.find('input#title').element as HTMLInputElement).value).toBe('Weekly review')
    expect(wrapper.find('[role="status"]').text()).toContain('Every Friday at 09:00 AM')
  })

  it('describes the schedule as the fields change', async () => {
    const { wrapper } = await setup('/scheduled-tasks/new')
    expect(wrapper.find('[role="status"]').text()).toContain('Every day at 09:00 AM')

    await wrapper.find('input#time').setValue('18:15')
    expect(wrapper.find('[role="status"]').text()).toContain('Every day at 06:15 PM')

    const once = wrapper.findAll('button').find((b) => b.text() === 'enum.schedule_frequency.once' || b.text() === 'Once')!
    await once.trigger('click')
    expect(wrapper.find('[role="status"]').exists()).toBe(false)
    await wrapper.find('input#once_date').setValue('2031-03-14')
    expect(wrapper.find('[role="status"]').text()).toContain('Once, on Friday, March 14, 2031 at 06:15 PM')
  })

  it('shows the privacy of the chosen tier and only the modes it declares', async () => {
    const { wrapper } = await setup('/scheduled-tasks/new')
    expect(wrapper.text()).toContain('Public: your private facts are not sent to it.')
    expect(wrapper.text()).not.toContain('No thinking')

    await wrapper.find('select#model').setValue('expert')
    expect(wrapper.text()).toContain('Private: runs on your own machine')
    expect(wrapper.text()).toContain('No thinking')
  })

  it('sends the schedule fields of its frequency and nothing else', async () => {
    const { wrapper, bodies } = await setup('/scheduled-tasks/4/edit')
    await wrapper.find('form').trigger('submit')
    await flushPromises()
    expect(bodies[0]).toMatchObject({ method: 'PUT', path: '/api/web/scheduled-tasks/4', body: { frequency: 'weekly', time: '09:00', weekday: 5, once_at: null, model: 'expert', reasoning: 'deep' } })
  })

  it('a feed trigger hides the clock and sends the feed and its keywords instead', async () => {
    const { wrapper, bodies } = await setup('/scheduled-tasks/new')
    expect(wrapper.find('input#time').exists()).toBe(true)

    await wrapper.find('[data-trigger="feed"]').trigger('click')
    expect(wrapper.find('input#time').exists()).toBe(false)
    expect(wrapper.find('select#feed_id').findAll('option').map((option) => option.text())).toEqual(['Every feed you follow', 'Symfony Blog'])

    await wrapper.find('input#title').setValue('Watch')
    await wrapper.find('textarea#prompt').setValue('Summarise each article')
    await wrapper.find('select#feed_id').setValue('12')
    await wrapper.find('input#keywords').setValue(' release, security ,')
    await wrapper.find('form').trigger('submit')
    await flushPromises()

    expect(bodies[0]).toMatchObject({
      method: 'POST',
      path: '/api/web/scheduled-tasks',
      body: { trigger: 'feed', feed_id: 12, keywords: ['release', 'security'], frequency: null, time: null, once_at: null, weekday: null, calendar_id: null, minutes_before: null },
    })
  })

  it('a calendar trigger sends its lead time, and every calendar when none is picked', async () => {
    const { wrapper, bodies } = await setup('/scheduled-tasks/new')
    await wrapper.find('[data-trigger="calendar"]').trigger('click')
    await wrapper.find('input#title').setValue('Brief')
    await wrapper.find('textarea#prompt').setValue('Prepare me')
    await wrapper.find('input#minutes_before').setValue('30')
    await wrapper.find('form').trigger('submit')
    await flushPromises()

    expect(bodies[0].body).toMatchObject({ trigger: 'calendar', calendar_id: null, minutes_before: 30, keywords: [], feed_id: null, frequency: null })
  })

  it('a webhook trigger asks for nothing more, and says where the URL comes from', async () => {
    const { wrapper, bodies } = await setup('/scheduled-tasks/new')
    await wrapper.find('[data-trigger="webhook"]').trigger('click')
    expect(wrapper.find('input#keywords').exists()).toBe(false)
    expect(wrapper.text()).toContain('secret URL')

    await wrapper.find('input#title').setValue('Deploys')
    await wrapper.find('textarea#prompt').setValue('Tell me what shipped')
    await wrapper.find('form').trigger('submit')
    await flushPromises()

    expect(bodies[0].body).toMatchObject({ trigger: 'webhook', keywords: [], feed_id: null, calendar_id: null, minutes_before: null })
  })

  it('editing a triggered task brings its trigger back as it was saved', async () => {
    const { wrapper } = await setup('/scheduled-tasks/6/edit')
    expect(wrapper.find('[data-trigger="feed"]').attributes('aria-pressed')).toBe('true')
    expect((wrapper.find('select#feed_id').element as HTMLSelectElement).value).toBe('12')
    expect((wrapper.find('input#keywords').element as HTMLInputElement).value).toBe('symfony, php')
    expect(wrapper.find('input#time').exists()).toBe(false)
  })

  it('without a feed to watch, the form says where to add one', async () => {
    const { wrapper } = await setup('/scheduled-tasks/new', true, { feeds: [], calendars: [] })
    expect(wrapper.find('[data-no-source]').exists()).toBe(false)
    await wrapper.find('[data-trigger="feed"]').trigger('click')
    expect(wrapper.find('[data-no-source] a').attributes('href')).toBe('/settings/customize?tab=feeds')
  })
})
