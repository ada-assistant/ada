import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import { setLocale } from '@/composables/useTrans'
import { confirm } from '@/composables/useConfirm'
import TaskFormView from './TaskFormView.vue'

vi.mock('@/composables/useConfirm', () => ({ confirm: vi.fn(async () => true) }))

let draftAnswer: Record<string, unknown> = { draft: { prompt: 'x' }, understood: [] }
// a request held back until the test lets it through, to look at the page while it waits
const gates: { draft: Promise<void> | null; feeds: Promise<void> | null } = { draft: null, feeds: null }

const presets = [
  { id: 'daily_briefing', icon: 'lucide:sun', title: 'Daily briefing', description: 'Your day', prompt: 'Brief me', frequency: 'daily', time: '07:30', weekdays: [] },
  { id: 'evening_preview', icon: 'lucide:moon', title: 'Evening preview', description: 'Tomorrow', prompt: 'Preview', frequency: 'daily', time: '20:00', weekdays: [] },
]
const tiers = [
  { name: 'fast', label: 'Fast', description: 'Quick', is_default: true, privacy: 'public', reasoning: null },
  { name: 'expert', label: 'Expert', description: 'Deep', is_default: false, privacy: 'private', reasoning: [{ name: 'off', label: 'Off', description: 'No thinking', is_default: true }, { name: 'deep', label: 'Deep', description: 'Thinks a lot', is_default: false }] },
]
const existing = { id: 4, title: 'Weekly review', description: 'Fridays', prompt: 'Review', model: 'expert', reasoning: 'deep', frequency: 'weekly', once_at: null, time: '09:00', weekdays: [5], interval_hours: null, minute: null, day_of_month: null, timezone: 'Europe/Paris', ends_on: null, schedule_label: 'Every Friday at 09:00', active: true, trigger: 'schedule', feed_id: null, calendar_id: null, minutes_before: null, keywords: [] }
const watching = { ...existing, id: 6, frequency: 'daily', weekdays: [], trigger: 'feed', feed_id: 12, keywords: ['symfony', 'php'] }
const sources = { feeds: [{ id: 12, label: 'Symfony Blog' }], calendars: [{ id: 3, label: 'Work' }] }

const json = (body: unknown, url: string, status = 200) => {
  const response = new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } })
  Object.defineProperty(response, 'url', { value: url })
  return response
}

const previewLabel = (body: { frequency: string; time?: string | null; weekdays?: number[] }) => `${body.frequency} ${body.time ?? ''} ${(body.weekdays ?? []).join(',')}`.trim()

async function setup(path: string, settle = true, available = sources) {
  const bodies: { method: string; path: string; body: unknown }[] = []
  vi.stubGlobal(
    'fetch',
    vi.fn(async (input: RequestInfo | URL) => {
      const request = input instanceof Request ? input : new Request(String(input))
      const pathname = new URL(request.url).pathname
      if (request.method !== 'GET') bodies.push({ method: request.method, path: pathname, body: await request.clone().json() })
      if (pathname === '/api/web/scheduled-tasks/preview') return json({ label: previewLabel(await request.clone().json()), upcoming_run_at: ['2031-03-14T08:00:00+00:00'] }, request.url)
      if (pathname === '/api/web/scheduled-tasks/draft') {
        await gates.draft
        return json(draftAnswer, request.url)
      }
      if (pathname === '/api/web/tiers') return json({ tiers }, request.url)
      if (pathname === '/api/web/feeds') {
        await gates.feeds
      }
      if (pathname === '/api/web/feeds') return json({ feeds: available.feeds }, request.url)
      if (pathname === '/api/web/calendars') return json({ calendars: available.calendars }, request.url)
      if (pathname === '/api/web/scheduled-tasks/9' && request.method === 'GET') return json({ task: { ...existing, id: 9, notify: 'when_relevant', remember: true }, runs: [] }, request.url)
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
    vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] })
    setActivePinia(createPinia())
    await setLocale('en')
  })
  afterEach(() => {
    vi.useRealTimers()
    vi.unstubAllGlobals()
    gates.draft = null
    gates.feeds = null
  })

  describe('drafting', () => {
    const answer = { draft: { title: 'Digest', prompt: 'Summarise the news', trigger: 'schedule', frequency: 'weekly', time: '07:30', weekdays: [1, 2, 3, 4, 5], notify: 'always', remember: false }, understood: ['title', 'trigger', 'frequency', 'time', 'weekdays'] }

    it('prepares the form from a sentence, marks what was deduced, and sends nothing to save', async () => {
      draftAnswer = answer
      const { wrapper, bodies } = await setup('/scheduled-tasks/new')
      await wrapper.find('textarea#describe').setValue('every weekday at 7:30 summarise the news')
      await wrapper.find('[data-prepare]').trigger('click')
      await flushPromises()

      expect(bodies.find((b) => b.path.endsWith('/draft'))?.body).toEqual({ text: 'every weekday at 7:30 summarise the news' })
      expect((wrapper.find('input#title').element as HTMLInputElement).value).toBe('Digest')
      expect((wrapper.find('textarea#prompt').element as HTMLTextAreaElement).value).toBe('Summarise the news')
      expect((wrapper.find('input#time').element as HTMLInputElement).value).toBe('07:30')
      expect(wrapper.findAll('[data-weekday][aria-pressed="true"]')).toHaveLength(5)
      // the schedule and the task sections say they were deduced; the notification one, left at its default, does not
      expect(wrapper.findAll('[data-deduced]').length).toBeGreaterThanOrEqual(2)
      expect(wrapper.find('[data-draft-blind]').exists()).toBe(false)
      expect(bodies.some((b) => b.method === 'POST' && b.path === '/api/web/scheduled-tasks')).toBe(false)
    })

    it('says so when it could not tell anything, and keeps the text as the instructions', async () => {
      draftAnswer = { draft: { prompt: 'water the plants' }, understood: [] }
      const { wrapper } = await setup('/scheduled-tasks/new')
      await wrapper.find('textarea#describe').setValue('water the plants')
      await wrapper.find('[data-prepare]').trigger('click')
      await flushPromises()

      expect(wrapper.find('[data-draft-blind]').exists()).toBe(true)
      expect((wrapper.find('textarea#prompt').element as HTMLTextAreaElement).value).toBe('water the plants')
      expect(wrapper.find('[data-deduced]').exists()).toBe(false)
    })

    it('asks before overwriting a form that was already filled in, and leaves it alone on a refusal', async () => {
      draftAnswer = answer
      const { wrapper, bodies } = await setup('/scheduled-tasks/new')
      await wrapper.find('input#title').setValue('Mine')
      await wrapper.find('textarea#describe').setValue('something else')
      vi.mocked(confirm).mockResolvedValueOnce(false)

      await wrapper.find('[data-prepare]').trigger('click')
      await flushPromises()

      expect(confirm).toHaveBeenCalled()
      expect(bodies.some((b) => b.path.endsWith('/draft'))).toBe(false)
      expect((wrapper.find('input#title').element as HTMLInputElement).value).toBe('Mine')
    })

    it('does not ask when the form is empty, nor prepare an empty description', async () => {
      draftAnswer = answer
      vi.mocked(confirm).mockClear()
      const { wrapper } = await setup('/scheduled-tasks/new')
      expect(wrapper.find('[data-prepare]').attributes('disabled')).toBeDefined()

      await wrapper.find('textarea#describe').setValue('go')
      await wrapper.find('[data-prepare]').trigger('click')
      await flushPromises()
      expect(confirm).not.toHaveBeenCalled()
    })

    it('opens already drafted from a message of the chat', async () => {
      draftAnswer = answer
      const { wrapper, bodies } = await setup('/scheduled-tasks/new?from_message=42')
      expect(bodies.find((b) => b.path.endsWith('/draft'))?.body).toEqual({ message_id: 42 })
      expect((wrapper.find('input#title').element as HTMLInputElement).value).toBe('Digest')
    })

    it('says it is preparing the task while the draft of a message is awaited, without the blank-form suggestions', async () => {
      draftAnswer = answer
      let release = () => {}
      gates.draft = new Promise<void>((resolve) => (release = resolve))
      const { wrapper } = await setup('/scheduled-tasks/new?from_message=42')

      expect(wrapper.find('[data-drafting]').text()).toContain('from your message')
      expect(wrapper.find('[data-describe]').exists()).toBe(false)
      expect(wrapper.findAll('[data-skeleton-preset]')).toHaveLength(0)

      release()
      await flushPromises()
      expect(wrapper.find('[data-drafting]').exists()).toBe(false)
      expect(wrapper.find('[data-describe]').exists()).toBe(true)
      expect((wrapper.find('input#title').element as HTMLInputElement).value).toBe('Digest')
    })

    it('asks for the draft of a message without waiting for the sources', async () => {
      draftAnswer = answer
      let release = () => {}
      gates.feeds = new Promise<void>((resolve) => (release = resolve))
      const { bodies } = await setup('/scheduled-tasks/new?from_message=42')

      expect(bodies.some((b) => b.path.endsWith('/draft'))).toBe(true)
      release()
      await flushPromises()
    })

    it('says it is preparing the task while a sentence is drafted, and keeps the sentence box', async () => {
      draftAnswer = answer
      const { wrapper } = await setup('/scheduled-tasks/new')
      let release = () => {}
      gates.draft = new Promise<void>((resolve) => (release = resolve))
      await wrapper.find('textarea#describe').setValue('every weekday at 7:30')
      await wrapper.find('[data-prepare]').trigger('click')
      await flushPromises()

      expect(wrapper.find('[data-drafting]').text()).toContain('your description')
      expect(wrapper.find('[data-describe]').exists()).toBe(true)

      release()
      await flushPromises()
      expect(wrapper.find('[data-drafting]').exists()).toBe(false)
    })

    it('has no description field when editing', async () => {
      const { wrapper } = await setup('/scheduled-tasks/4/edit')
      expect(wrapper.find('textarea#describe').exists()).toBe(false)
    })
  })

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

  it('lets every option picker wrap, so none is wider than a phone', async () => {
    const { wrapper } = await setup('/scheduled-tasks/new')
    const pickers = wrapper.findAll('.segmented-track:not(.segmented-track--inline)')

    expect(pickers.length).toBeGreaterThanOrEqual(3)
    for (const picker of pickers) expect(picker.classes()).toContain('segmented-track--wrap')
  })

  it('duplicates a task from ?from=', async () => {
    const { wrapper } = await setup('/scheduled-tasks/new?from=4')
    expect((wrapper.find('input#title').element as HTMLInputElement).value).toBe('Weekly review')
    await vi.advanceTimersByTimeAsync(300)
    expect(wrapper.find('[role="status"]').text()).toContain('weekly 09:00 5')
  })

  it('asks the server to describe the schedule once the fields settle, not on every keystroke', async () => {
    const { wrapper, bodies } = await setup('/scheduled-tasks/new')
    await vi.advanceTimersByTimeAsync(300)
    expect(wrapper.find('[role="status"]').text()).toContain('daily 09:00')

    await wrapper.find('input#time').setValue('18:15')
    await wrapper.find('input#time').setValue('18:20')
    expect(wrapper.find('[role="status"]').text()).not.toContain('18:20')
    await vi.advanceTimersByTimeAsync(300)
    expect(wrapper.find('[role="status"]').text()).toContain('daily 18:20')
    expect(bodies.filter((b) => b.path.endsWith('/preview'))).toHaveLength(2)

    await wrapper.find('[data-frequency="once"]').trigger('click')
    await vi.advanceTimersByTimeAsync(300)
    expect(wrapper.find('[role="status"]').exists()).toBe(false)
    await wrapper.find('input#once_date').setValue('2031-03-14')
    await vi.advanceTimersByTimeAsync(300)
    expect(wrapper.find('[role="status"]').text()).toContain('once')
  })

  it('weekly: several days can be picked, the last one stays, and two shortcuts fill the week', async () => {
    const { wrapper } = await setup('/scheduled-tasks/new')
    await wrapper.find('[data-frequency="weekly"]').trigger('click')
    const pressed = () => wrapper.findAll('[data-weekday][aria-pressed="true"]').map((b) => b.attributes('data-weekday'))
    expect(pressed()).toEqual(['1'])

    await wrapper.find('[data-weekday="3"]').trigger('click')
    expect(pressed()).toEqual(['1', '3'])
    await wrapper.find('[data-weekday="1"]').trigger('click')
    await wrapper.find('[data-weekday="3"]').trigger('click')
    expect(pressed()).toEqual(['3'])

    await wrapper.find('[data-weekdays-workdays]').trigger('click')
    expect(pressed()).toEqual(['1', '2', '3', '4', '5'])
    await wrapper.find('[data-weekdays-all]').trigger('click')
    expect(pressed()).toHaveLength(7)
  })

  it('hourly asks for an interval and a minute, and sends them without a time', async () => {
    const { wrapper, bodies } = await setup('/scheduled-tasks/new')
    await wrapper.find('input#title').setValue('Poll')
    await wrapper.find('textarea#prompt').setValue('Check')

    await wrapper.find('[data-frequency="hourly"]').trigger('click')
    expect(wrapper.find('input#time').exists()).toBe(false)
    await wrapper.find('select#interval_hours').setValue('6')
    await wrapper.find('input#minute').setValue('15')
    await wrapper.find('input#ends_on').setValue('2031-06-30')
    await wrapper.find('form').trigger('submit')
    await flushPromises()

    expect(bodies.find((b) => b.method === 'POST' && !b.path.endsWith('/preview'))?.body).toMatchObject({ frequency: 'hourly', interval_hours: 6, minute: 15, time: null, weekdays: [], ends_on: '2031-06-30' })
  })

  it('monthly asks for a day, the last one included, and a time', async () => {
    const { wrapper, bodies } = await setup('/scheduled-tasks/new')
    await wrapper.find('input#title').setValue('Report')
    await wrapper.find('textarea#prompt').setValue('Summarise')

    await wrapper.find('[data-frequency="monthly"]').trigger('click')
    await wrapper.find('select#day_of_month').setValue('last')
    await wrapper.find('form').trigger('submit')
    await flushPromises()

    expect(bodies.find((b) => b.method === 'POST' && !b.path.endsWith('/preview'))?.body).toMatchObject({ frequency: 'monthly', day_of_month: 'last', time: '09:00', interval_hours: null })
  })

  it('the time zone is shown, can be changed, and is sent', async () => {
    const { wrapper, bodies } = await setup('/scheduled-tasks/4/edit')
    expect(wrapper.text()).toContain('Time zone: Europe/Paris')
    expect(wrapper.find('select#timezone').exists()).toBe(false)

    await wrapper.find('[data-timezone-change]').trigger('click')
    await wrapper.find('select#timezone').setValue('Asia/Tokyo')
    await wrapper.find('form').trigger('submit')
    await flushPromises()
    expect(bodies.find((b) => b.method === 'PUT')?.body).toMatchObject({ timezone: 'Asia/Tokyo' })
  })

  it('a custom schedule is shown as it is and saved untouched unless another frequency is picked', async () => {
    const custom = { ...existing, id: 8, frequency: 'custom', weekdays: [], time: null, schedule_label: 'Custom schedule (*/15 9-17 * * 1-5)' }
    const base = setup
    void base
    vi.stubGlobal(
      'fetch',
      vi.fn(async (input: RequestInfo | URL) => {
        const request = input instanceof Request ? input : new Request(String(input))
        const pathname = new URL(request.url).pathname
        if (pathname === '/api/web/tiers') return json({ tiers }, request.url)
        if (pathname === '/api/web/feeds') return json({ feeds: [] }, request.url)
        if (pathname === '/api/web/calendars') return json({ calendars: [] }, request.url)
        if (pathname === '/api/web/scheduled-tasks/8' && request.method === 'GET') return json({ task: custom, runs: [] }, request.url)
        if (pathname === '/api/web/scheduled-tasks/8') {
          sent.push(await request.clone().json())
          return json(custom, request.url)
        }
        return json({}, request.url)
      }),
    )
    const sent: Record<string, unknown>[] = []
    const router = createRouter({
      history: createMemoryHistory(),
      routes: [
        { path: '/scheduled-tasks', name: 'scheduled-tasks', component: { template: '<i />' } },
        { path: '/scheduled-tasks/:id', name: 'scheduled-task', component: { template: '<i />' } },
        { path: '/scheduled-tasks/:id/edit', component: TaskFormView },
      ],
    })
    await router.push('/scheduled-tasks/8/edit')
    const wrapper = mount(TaskFormView, { global: { plugins: [router], stubs: { PageHeader: true } } })
    await flushPromises()

    expect(wrapper.find('[data-custom-notice]').text()).toContain('Custom schedule (*/15 9-17 * * 1-5)')
    expect(wrapper.find('input#time').exists()).toBe(false)
    await wrapper.find('form').trigger('submit')
    await flushPromises()
    expect(sent[0]).toMatchObject({ frequency: 'custom', time: null, weekdays: [] })

    await wrapper.find('[data-frequency="daily"]').trigger('click')
    expect(wrapper.find('[data-custom-notice]').exists()).toBe(false)
    expect(wrapper.find('input#time').exists()).toBe(true)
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
    expect(bodies.find((b) => b.method === 'PUT')).toMatchObject({ method: 'PUT', path: '/api/web/scheduled-tasks/4', body: { frequency: 'weekly', time: '09:00', weekdays: [5], once_at: null, model: 'expert', reasoning: 'deep' } })
  })

  it('notifying only when there is something new turns memory on, which can then be switched off again', async () => {
    const { wrapper, bodies } = await setup('/scheduled-tasks/new')
    const remember = () => (wrapper.find('input#remember').element as HTMLInputElement).checked
    expect(remember()).toBe(false)
    expect(wrapper.find('[data-notify="always"]').attributes('aria-pressed')).toBe('true')

    await wrapper.find('[data-notify="when_relevant"]').trigger('click')
    expect(remember()).toBe(true)
    await wrapper.find('input#remember').setValue(false)
    expect(remember()).toBe(false)

    await wrapper.find('input#title').setValue('Price watch')
    await wrapper.find('textarea#prompt').setValue('Tell me if the price drops below 400 €')
    await wrapper.find('form').trigger('submit')
    await flushPromises()

    expect(bodies.find((b) => b.method === 'POST' && !b.path.endsWith('/preview'))?.body).toMatchObject({ notify: 'when_relevant', remember: false })
  })

  it('going back to every run leaves the memory switch where the person put it', async () => {
    const { wrapper } = await setup('/scheduled-tasks/new')
    await wrapper.find('[data-notify="when_relevant"]').trigger('click')
    await wrapper.find('[data-notify="always"]').trigger('click')
    expect((wrapper.find('input#remember').element as HTMLInputElement).checked).toBe(true)
  })

  it('editing brings the notification mode and the memory back as saved', async () => {
    const { wrapper } = await setup('/scheduled-tasks/9/edit')
    expect(wrapper.find('[data-notify="when_relevant"]').attributes('aria-pressed')).toBe('true')
    expect((wrapper.find('input#remember').element as HTMLInputElement).checked).toBe(true)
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

    expect(bodies.filter((b) => !b.path.endsWith("/preview"))[0]).toMatchObject({
      method: 'POST',
      path: '/api/web/scheduled-tasks',
      body: { trigger: 'feed', feed_id: 12, keywords: ['release', 'security'], frequency: null, time: null, once_at: null, weekdays: [], calendar_id: null, minutes_before: null },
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

    expect(bodies.filter((b) => !b.path.endsWith("/preview"))[0].body).toMatchObject({ trigger: 'calendar', calendar_id: null, minutes_before: 30, keywords: [], feed_id: null, frequency: null })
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

    expect(bodies.filter((b) => !b.path.endsWith("/preview"))[0].body).toMatchObject({ trigger: 'webhook', keywords: [], feed_id: null, calendar_id: null, minutes_before: null })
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
