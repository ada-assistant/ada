import { mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { confirmState } from '@/composables/useConfirm'
import { type ChatMessage, emptyState, reduce } from '@/lib/conversationReducer'
import { useAuthStore } from '@/stores/auth'
import { useConversationStore } from '@/stores/conversation'
import { useTiersStore } from '@/stores/tiers'
import { useToastStore } from '@/stores/toasts'
import AssistantMessage from './AssistantMessage.vue'

const post = vi.hoisted(() => vi.fn())
vi.mock('@/api/client', async (original) => ({ ...(await original<typeof import('@/api/client')>()), api: { POST: post, GET: vi.fn() }, call: (request: Promise<unknown>) => request }))
vi.mock('@/composables/useMercure', () => ({ mercure: { subscribe: vi.fn(), onReopen: vi.fn() } }))

const step = (over: Record<string, unknown> = {}) => ({ tool: 'web_search', label: 'Searching', icon: 'lucide:globe', detail: '"trains"', started_at: 'a', ended_at: 'b', ok: true, ...over })

function message(over: Partial<ChatMessage> = {}): ChatMessage {
  const state = reduce({ ...emptyState(), conversationId: 1 }, { type: 'assistant_final', conversation_id: 1, stream_id: 's', content: 'Hello' })
  return { ...state.messages[0], createdAt: '2026-10-06T07:30:00Z', ...over }
}

const render = (m: ChatMessage, props: Record<string, unknown> = {}) =>
  mount(AssistantMessage, { props: { message: m, isLast: true, scheduled: false, ...props }, global: { plugins: [createPinia()], stubs: { Markdown: true, Icon: true, CopyButton: true } } })

const trigger = 'button[aria-haspopup="dialog"]'

const src = (index: number) => ({ name: `S${index}`, reference: `https://s${index}.test`, snippet: '', index, host: `s${index}.test` })

describe('AssistantMessage', () => {
  it('counts only the cited sources in the chip, and a grouped chip opens the sheet on them', async () => {
    const w = render(message({ content: 'Fact [2][3].', sources: [src(1), src(2), src(3)] }))
    expect(w.findComponent({ name: 'SourceStack' }).props('sources')).toHaveLength(2)
    expect(w.findComponent({ name: 'SourcesSheet' }).props('open')).toBe(false)

    w.findComponent({ name: 'Markdown' }).vm.$emit('cite', [2, 3])
    await w.vm.$nextTick()
    expect(w.findComponent({ name: 'SourcesSheet' }).props()).toMatchObject({ open: true, highlight: [2, 3] })
  })

  it('opens the sheet from the counter with nothing highlighted', async () => {
    const w = render(message({ content: 'Fact [1].', sources: [src(1)] }))
    await w.findComponent({ name: 'SourceStack' }).vm.$emit('open')
    expect(w.findComponent({ name: 'SourcesSheet' }).props()).toMatchObject({ open: true, highlight: [] })
  })

  it('has no counter when the answer cites nothing', () => {
    const w = render(message({ content: 'Read but not cited.', sources: [src(1), src(2)] }))
    expect(w.findComponent({ name: 'SourceStack' }).exists()).toBe(false)
  })

  it('hands the markdown only the sources it cites, as chips', () => {
    const w = render(message({ content: 'Fact [2].', sources: [src(1), src(2)] }))
    const sources = w.findComponent({ name: 'Markdown' }).props('sources') as Map<number, { url: string | null; site: string }>
    expect([...sources.keys()]).toEqual([2])
    expect(sources.get(2)).toEqual({ url: 'https://s2.test/', site: 's2' })
  })

  it('shows the media its steps made under the answer, even with the steps folded', () => {
    const drawn = step({ tool: 'image_generate', media: [{ id: 'a', kind: 'image', url: '/api/web/media/a' }] })
    const filmed = step({ tool: 'video_generate', media: [{ id: 'b', kind: 'video', url: '/api/web/media/b' }] })
    const w = render(message({ steps: [step(), drawn, filmed] }))

    const gallery = w.findComponent({ name: 'MediaGallery' })
    expect(gallery.exists()).toBe(true)
    expect(gallery.props('media')).toEqual([
      { id: 'a', kind: 'image', url: '/api/web/media/a' },
      { id: 'b', kind: 'video', url: '/api/web/media/b' },
    ])
    expect(w.find('ol').exists()).toBe(false)
  })

  it('has no gallery when no step made anything', () => {
    expect(render(message({ steps: [step()] })).findComponent({ name: 'MediaGallery' }).exists()).toBe(false)
  })

  it('has no steps button when the turn used no tool', () => {
    expect(render(message()).find(trigger).exists()).toBe(false)
  })

  it('opens the steps in a sheet, only on click', async () => {
    const w = render(message({ steps: [step(), step()], durationMs: 6000 }))
    expect(w.find(trigger).text()).toContain('chat.assistant.steps_timed')
    expect(w.findComponent({ name: 'StepsSheet' }).props('open')).toBe(false)
    expect(w.find('ol').exists()).toBe(false)
    await w.find(trigger).trigger('click')
    expect(w.findComponent({ name: 'StepsSheet' }).props('open')).toBe(true)
    expect(w.findAll('li')).toHaveLength(2)
  })

  it('never opens by itself while steps are added, and names the running one', async () => {
    const w = render(message({ streaming: true, steps: [step({ ended_at: null })] }))
    expect(w.findComponent({ name: 'StepsSheet' }).props('open')).toBe(false)
    expect(w.find(trigger).text()).toContain('Searching…')
    await w.setProps({ message: message({ streaming: true, steps: [step(), step({ label: 'Reading', ended_at: null })] }) })
    expect(w.findComponent({ name: 'StepsSheet' }).props('open')).toBe(false)
    expect(w.find(trigger).text()).toContain('Reading…')
  })

  it('says the model is thinking while nothing has streamed yet, with nothing to unfold', () => {
    const w = render(message({ streaming: true, content: '', steps: [] }))
    expect(w.find(trigger).exists()).toBe(false)
    const line = w.find('[data-status="running"]')
    expect(line.text()).toContain('tool.activity.reasoning…')
    expect(line.find('icon-stub').attributes('name')).toBe('lucide:loader-circle')
    expect(line.find('.shimmer').exists()).toBe(true)
  })

  it('has no button while text streams without any tool', () => {
    expect(render(message({ streaming: true, content: 'Hel', steps: [] })).find(trigger).exists()).toBe(false)
  })

  it('spins the loader of the running steps button instead of fading it', () => {
    const icon = render(message({ streaming: true, steps: [step({ ended_at: null })] })).find(`${trigger} icon-stub`)
    expect(icon.attributes('name')).toBe('lucide:loader-circle')
    expect(icon.classes()).toContain('animate-spin')
    expect(icon.classes()).not.toContain('animate-pulse')
  })

  it('never prints two ellipses when the label already ends in one', () => {
    const w = render(message({ streaming: true, steps: [step({ label: 'Working…', ended_at: null })] }))
    expect(w.text()).toContain('Working…')
    expect(w.text()).not.toContain('……')
  })

  it('shows only the count while streaming, no duration', () => {
    const w = render(message({ streaming: true, steps: [step()], durationMs: 3000 }))
    expect(w.find(trigger).text()).not.toContain('_timed')
  })

  it('falls back to the bare count when the duration is unknown', () => {
    const text = render(message({ steps: [step()], durationMs: null })).find(trigger).text()
    expect(text).toContain('chat.assistant.steps')
    expect(text).not.toContain('_timed')
  })

  it('carries no Ada signature and puts the full date in the foot of a scheduled answer', () => {
    expect(render(message()).text()).not.toContain('Ada')
    const time = render(message(), { scheduled: true }).find('time')
    expect(time.text()).not.toBe(render(message()).find('time').text())
  })

  it('counts the failed steps in the summary and marks their line', async () => {
    const w = render(message({ steps: [step(), step({ ok: false })], durationMs: 2000 }))
    const button = w.find(trigger)
    expect(button.text()).toContain('chat.assistant.steps_failed_timed')
    await button.trigger('click')
    expect(w.findAll('li [data-status="error"]')).toHaveLength(1)
  })

  it('times a step that took a second or more, and unfolds a detail too long for the line', async () => {
    const long = 'x'.repeat(80)
    const w = render(message({ steps: [step({ started_at: '2026-10-06T07:30:00Z', ended_at: '2026-10-06T07:30:04Z' }), step({ detail: long })] }))
    await w.find(trigger).trigger('click')
    const [timed, wordy] = w.findAll('li')
    expect(timed.text()).toMatch(/4\s?s/)
    expect(timed.find('button').exists()).toBe(false)
    expect(wordy.find('p').exists()).toBe(false)
    await wordy.find('button').trigger('click')
    expect(wordy.find('p').text()).toBe(long)
  })

  it('unfolds a step on what the tool was given, and hides what must not be shown', async () => {
    const w = render(message({ steps: [step({ detail: '“a souvenir”', arguments: [{ name: 'content', value: 'a souvenir' }, { name: 'headers', value: null }] })] }))
    expect(w.find('dl').exists()).toBe(false)
    await w.find(trigger).trigger('click')
    await w.find('li button').trigger('click')
    const terms = w.findAll('dt').map((n) => n.text())
    expect(terms).toEqual(['content', 'headers'])
    const values = w.findAll('dd').map((n) => n.text())
    expect(values[0]).toBe('a souvenir')
    expect(values[1]).not.toBe('')
    expect(values[1]).not.toBe('null')
    expect(w.find('li p').exists()).toBe(false)
  })

  it('unfolds a delegation on the calls of its sub-task while it runs, and lets it be opened afterwards', async () => {
    const call = step({ tool: 'web_fetch', label: 'Reading', detail: 'example.org' })
    const running = render(message({ streaming: true, steps: [step({ tool: 'delegate_task', label: 'Delegating', ended_at: null, children: [call, { ...call, ended_at: null }] })] }))
    await running.find(trigger).trigger('click')
    expect(running.findAll('ol ol li')).toHaveLength(2)
    expect(running.findAll('ol ol [data-status="running"]')).toHaveLength(1)

    const done = render(message({ steps: [step({ tool: 'delegate_task', label: 'Delegating', children: [call] })] }))
    await done.find(trigger).trigger('click')
    expect(done.find('ol ol').exists()).toBe(false)
    await done.find('ol button[aria-expanded]').trigger('click')
    expect(done.find('ol ol li').text()).toContain('Reading')
  })

  it('does not show as running a step that a finished turn left open', async () => {
    const w = render(message({ steps: [step({ ended_at: null, ok: null })] }))
    await w.find(trigger).trigger('click')
    expect(w.find('ol [data-status="running"]').exists()).toBe(false)
  })

  it('lists under a search the sites it brought back, but not the one site of a page that was read', async () => {
    const w = render(message({ steps: [step({ hosts: ['a.test', 'b.test'] }), step({ tool: 'web_fetch', hosts: ['a.test'] })] }))
    await w.find(trigger).trigger('click')
    const [search, read] = w.findAll('ol > li')
    expect(read.find('button').exists()).toBe(false)
    await search.find('button').trigger('click')
    expect(search.findAll('ul li').map((li) => li.text())).toEqual(['a.test', 'b.test'])
  })

  it('names the tier that answered next to the time', () => {
    expect(render(message({ model: 'expert' })).text()).toContain('expert')
  })

  it('previews a hovered citation with its source, and drops the card when the pointer leaves or the page scrolls', async () => {
    const w = render(message({ content: 'Fact [2].', sources: [src(1), { ...src(2), snippet: 'An excerpt' }] }))
    const markdown = w.findComponent({ name: 'Markdown' })
    const card = () => w.find('[role="tooltip"]')

    markdown.vm.$emit('preview', 2, new DOMRect(40, 100, 18, 18))
    await w.vm.$nextTick()
    expect(card().text()).toContain('s2.test')
    expect(card().text()).toContain('An excerpt')
    expect(card().attributes('style')).toContain('top: 124px')

    markdown.vm.$emit('preview', null)
    await w.vm.$nextTick()
    expect(card().exists()).toBe(false)

    markdown.vm.$emit('preview', 2, new DOMRect(40, 100, 18, 18))
    await w.vm.$nextTick()
    window.dispatchEvent(new Event('scroll'))
    await w.vm.$nextTick()
    expect(card().exists()).toBe(false)

    markdown.vm.$emit('preview', 9, new DOMRect(40, 100, 18, 18))
    await w.vm.$nextTick()
    expect(card().exists()).toBe(false)
  })

  it('offers regenerate on the last answer only, never in a scheduled conversation', () => {
    expect(render(message()).find('button[title="chat.assistant.regenerate"]').exists()).toBe(true)
    expect(render(message(), { isLast: false }).find('button[title="chat.assistant.regenerate"]').exists()).toBe(false)
    expect(render(message(), { scheduled: true }).find('button[title="chat.assistant.regenerate"]').exists()).toBe(false)
  })

  it('notes a reasoning-only turn, but never under an answer that has text', () => {
    const withText = render(message({ hasReasoning: true, streaming: false }))
    expect(withText.text()).not.toContain('chat.assistant.reasoning_only_fallback')

    const silent = render(message({ content: '', hasReasoning: true, streaming: false }))
    expect(silent.text()).toContain('chat.assistant.reasoning_only_fallback')

    const truncated = render(message({ content: '', hasReasoning: true, streaming: false, reasoningFallback: 'length' }))
    expect(truncated.text()).toContain('chat.assistant.reasoning_length_fallback')
  })

  it('stacks the sources under the answer', () => {
    const w = render(message({ content: 'Fact [2].', sources: [{ name: 'A', reference: 'https://a.test', snippet: '', index: 2, host: 'a.test' }] }))
    expect(w.text()).toContain('chat.assistant.sources_count')
  })
})

describe('AssistantMessage schedule action', () => {
  const withRouterLink = (m: ChatMessage, props: Record<string, unknown>) =>
    mount(AssistantMessage, {
      props: { message: m, isLast: true, scheduled: false, ...props },
      global: { plugins: [createPinia()], stubs: { Markdown: true, Icon: true, CopyButton: true, RouterLink: { props: ['to'], template: '<a :href="JSON.stringify(to)"><slot /></a>' } } },
    })

  it('is offered on the last answer of a conversation a task can come from', () => {
    const link = withRouterLink(message({ id: 9 }), { schedulable: true }).find('[data-schedule]')
    expect(JSON.parse(link.attributes('href') as string)).toEqual({ name: 'scheduled-task-new', query: { from_message: 9 } })
  })

  it('is not offered on an earlier answer, nor where a task cannot come from, nor on an error', () => {
    expect(withRouterLink(message({ id: 9 }), { schedulable: true, isLast: false }).find('[data-schedule]').exists()).toBe(false)
    expect(withRouterLink(message({ id: 9 }), { schedulable: false }).find('[data-schedule]').exists()).toBe(false)
    expect(withRouterLink(message({ id: 9, error: true }), { schedulable: true }).find('[data-schedule]').exists()).toBe(false)
  })

  describe('read aloud', () => {
    const settle = async (w: ReturnType<typeof render>) => {
      for (let i = 0; i < 10; i++) await Promise.resolve()
      await w.vm.$nextTick()
    }
    function voiced(m: ChatMessage, features: Record<string, unknown> = { read_aloud: true, read_aloud_external: false }) {
      const pinia = createPinia()
      setActivePinia(pinia)
      useAuthStore().session = { features } as never
      useConversationStore().detail = { uuid: 'c-1' } as never
      useTiersStore().tiers = [{ name: 'local', label: 'Local', privacy: 'private', reasoning: null }] as never
      return mount(AssistantMessage, { props: { message: m, isLast: true, scheduled: false }, global: { plugins: [pinia], stubs: { Markdown: true, Icon: true, CopyButton: true, AudioPlayer: true } } })
    }

    beforeEach(() => {
      post.mockReset().mockResolvedValue({ url: '/api/web/conversations/c-1/messages/7/speech/abc', truncated: true })
      confirmState.open = false
    })

    it('is offered on a saved answer only, and only when the instance has a voice', () => {
      expect(voiced(message({ id: 7 })).find('[data-read-aloud]').exists()).toBe(true)
      expect(voiced(message({ id: 7 }), { read_aloud: false }).find('[data-read-aloud]').exists()).toBe(false)
      expect(voiced(message({ id: null })).find('[data-read-aloud]').exists()).toBe(false)
      expect(voiced(message({ id: 7, error: true })).find('[data-read-aloud]').exists()).toBe(false)
      expect(voiced(message({ id: 7, streaming: true, showActions: true })).find('[data-read-aloud]').exists()).toBe(false)
    })

    it('asks the server for the audio, plays it under the answer and says when it is cut', async () => {
      const w = voiced(message({ id: 7 }))

      await w.find('[data-read-aloud]').trigger('click')
      await settle(w)

      expect(post).toHaveBeenCalledWith('/api/web/conversations/{uuid}/messages/{id}/speech', { params: { path: { uuid: 'c-1', id: '7' } } })
      expect(w.findComponent({ name: 'AudioPlayer' }).props()).toMatchObject({ src: '/api/web/conversations/c-1/messages/7/speech/abc', autoplay: true, download: false })
      expect(w.text()).toContain('chat.assistant.read_aloud_truncated')

      await w.find('[data-read-aloud]').trigger('click')
      await settle(w)
      expect(w.findComponent({ name: 'AudioPlayer' }).exists()).toBe(false)
    })

    it('asks once per conversation before a private answer goes to an external voice', async () => {
      const w = voiced(message({ id: 7, model: 'local' }), { read_aloud: true, read_aloud_external: true })

      await w.find('[data-read-aloud]').trigger('click')
      await settle(w)
      expect(confirmState.open).toBe(true)
      expect(post).not.toHaveBeenCalled()

      confirmState.resolve?.(false)
      await settle(w)
      expect(post).not.toHaveBeenCalled()

      await w.find('[data-read-aloud]').trigger('click')
      await settle(w)
      confirmState.resolve?.(true)
      await settle(w)
      expect(post).toHaveBeenCalledOnce()

      // the player is closed, then asked for again: no second question
      confirmState.open = false
      await w.find('[data-read-aloud]').trigger('click')
      await w.find('[data-read-aloud]').trigger('click')
      await settle(w)
      expect(confirmState.open).toBe(false)
      expect(post).toHaveBeenCalledTimes(2)
    })

    it('says why an answer could not be read', async () => {
      post.mockRejectedValue(new Error('down'))
      const w = voiced(message({ id: 7 }))

      await w.find('[data-read-aloud]').trigger('click')
      await settle(w)

      expect(useToastStore().items.map((toast) => toast.message)).toEqual(['chat.assistant.read_aloud_error.failed'])
      expect(w.findComponent({ name: 'AudioPlayer' }).exists()).toBe(false)
    })
  })
})
