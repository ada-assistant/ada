import { mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h, nextTick } from 'vue'
import { type ChatMessage, emptyState, reduce } from '@/lib/conversationReducer'
import { buildExchanges } from '@/lib/outline'
import MessageList from './MessageList.vue'

vi.mock('vue-router', () => ({ useRoute: () => ({ hash: '' }) }))

let n = 0
const msg = (role: 'user' | 'assistant'): ChatMessage => {
  const base = reduce({ ...emptyState(), conversationId: 1 }, { type: 'assistant_final', conversation_id: 1, stream_id: `x${n++}`, content: '' }).messages[0]
  return { ...base, key: `m${n}`, id: n, role, content: `${role} ${n}`, streamId: null, streaming: false, createdAt: '2026-10-06T09:41:00Z' }
}

// the anchors the message nav steps through
const Anchored = defineComponent({ props: { message: { type: Object, required: true } }, setup: (p) => () => h('div', { id: `message-${(p.message as ChatMessage).id}` }) })

const geometry = { scrollHeight: 2000, clientHeight: 600, scrollTop: 600 }

async function setup(scheduled = true) {
  const messages = [msg('user'), msg('assistant'), msg('user'), msg('assistant')]
  const state = { ...emptyState(), conversationId: 1, messages }
  const w = mount(MessageList, {
    props: { state, exchanges: buildExchanges(messages), readOnly: false, scheduled, lastUserMessageId: null, hasMore: false },
    global: { stubs: { AssistantMessage: Anchored, UserMessage: true, Icon: true } },
  })
  // the initial pin to the bottom lands over two frames
  await vi.advanceTimersByTimeAsync(100)
  return w
}

type Mounted = Awaited<ReturnType<typeof setup>>

async function scrollTo(w: Mounted, top: number): Promise<void> {
  geometry.scrollTop = top
  await w.find('main').trigger('scroll')
  await nextTick()
}

const nav = (w: Mounted) => w.find('[data-testid="message-nav"]')
const hidden = (w: Mounted) => nav(w).classes().includes('opacity-0')

beforeEach(() => {
  vi.useFakeTimers()
  geometry.scrollTop = 600
  for (const key of ['scrollHeight', 'clientHeight', 'scrollTop'] as const) {
    Object.defineProperty(HTMLElement.prototype, key, { configurable: true, get: () => geometry[key], set: (v: number) => key === 'scrollTop' && (geometry.scrollTop = v) })
  }
  HTMLElement.prototype.scrollTo = vi.fn()
})
afterEach(() => {
  vi.useRealTimers()
  for (const key of ['scrollHeight', 'clientHeight', 'scrollTop'] as const) delete (HTMLElement.prototype as unknown as Record<string, unknown>)[key]
})

describe('MessageList message navigation', () => {
  it('is not offered outside a scheduled conversation', async () => {
    const w = await setup(false)
    await scrollTo(w, 600)
    expect(nav(w).exists()).toBe(false)
  })

  it('shows while reading and gives way to the reader scrolling, then comes back', async () => {
    const w = await setup()
    await scrollTo(w, 600)
    await vi.advanceTimersByTimeAsync(900)
    expect(nav(w).exists()).toBe(true)
    expect(hidden(w)).toBe(false)

    await scrollTo(w, 650)
    expect(hidden(w)).toBe(true)

    await vi.advanceTimersByTimeAsync(900)
    expect(hidden(w)).toBe(false)
  })

  it('is hidden at the very bottom of the thread', async () => {
    const w = await setup()
    await scrollTo(w, 1400)
    await vi.advanceTimersByTimeAsync(900)
    expect(hidden(w)).toBe(true)
    expect(nav(w).attributes('inert')).toBeDefined()
  })

  it('stays put while one of its own buttons scrolls', async () => {
    const w = await setup()
    await scrollTo(w, 600)
    await vi.advanceTimersByTimeAsync(900)
    await nav(w).findAll('button')[1].trigger('click')
    await scrollTo(w, 700)
    expect(hidden(w)).toBe(false)
  })
})

describe('MessageList new message pinning', () => {
  const scrollTo = () => HTMLElement.prototype.scrollTo as unknown as ReturnType<typeof vi.fn>

  async function update(w: Mounted, messages: ChatMessage[], extra: Record<string, unknown> = {}): Promise<void> {
    await w.setProps({ state: { ...emptyState(), conversationId: 1, messages, ...extra }, exchanges: buildExchanges(messages) })
    await vi.advanceTimersByTimeAsync(100)
  }

  it('scrolls once to the top of the new exchange and reserves the room for its answer', async () => {
    const w = await setup(false)
    const messages = (w.props('state') as { messages: ChatMessage[] }).messages
    scrollTo().mockClear()

    await update(w, [...messages, msg('user')])

    expect(scrollTo()).toHaveBeenCalledTimes(1)
    expect(scrollTo()).toHaveBeenCalledWith({ top: 584, behavior: 'smooth' })
    const sections = w.findAll('section')
    expect(sections[sections.length - 1].attributes('style')).toContain('min-height: 584px')
    expect(sections[0].attributes('style')).toBeUndefined()
  })

  it('does not move for the answer, the typing state or the streamed text', async () => {
    const w = await setup(false)
    const messages = (w.props('state') as { messages: ChatMessage[] }).messages
    const question = msg('user')
    await update(w, [...messages, question])
    scrollTo().mockClear()

    await update(w, [...messages, question], { typing: true })
    const answer = msg('assistant')
    await update(w, [...messages, question, answer])
    await update(w, [...messages, question, { ...answer, content: `${answer.content} and more` }])

    expect(scrollTo()).not.toHaveBeenCalled()
  })
})

describe('MessageList keyboard dismissal', () => {
  let field: HTMLTextAreaElement

  async function drag(w: Mounted, from: number, to: number): Promise<void> {
    const main = w.find('main')
    await main.trigger('touchstart', { touches: [{ clientY: from }] })
    await main.trigger('touchmove', { touches: [{ clientY: to }] })
  }

  beforeEach(() => {
    field = document.body.appendChild(document.createElement('textarea'))
    field.focus()
  })
  afterEach(() => {
    field.remove()
    document.documentElement.classList.remove('keyboard-open')
  })

  it('puts the keyboard away when going back up through the history', async () => {
    document.documentElement.classList.add('keyboard-open')
    await drag(await setup(), 300, 400)
    expect(document.activeElement).not.toBe(field)
  })

  it('keeps the keyboard when reading on towards the newest messages', async () => {
    document.documentElement.classList.add('keyboard-open')
    await drag(await setup(), 300, 200)
    expect(document.activeElement).toBe(field)
  })

  it('keeps the focus on a small movement', async () => {
    document.documentElement.classList.add('keyboard-open')
    await drag(await setup(), 300, 295)
    expect(document.activeElement).toBe(field)
  })

  it('keeps the focus when no keyboard is open or when the list scrolls by itself', async () => {
    const w = await setup()
    await drag(w, 300, 400)
    expect(document.activeElement).toBe(field)

    document.documentElement.classList.add('keyboard-open')
    await scrollTo(w, 1400)
    expect(document.activeElement).toBe(field)
  })
})

describe('MessageList error actions', () => {
  const Failure = defineComponent({ props: { message: { type: Object, required: true }, retryable: Boolean }, setup: (p) => () => h('div', { 'data-error': (p.message as ChatMessage).id, 'data-retryable': String(p.retryable) }) })
  const failed = (): ChatMessage => ({ ...msg('assistant'), error: true, showActions: false })

  function render(over: { busy?: boolean; readOnly?: boolean; scheduled?: boolean } = {}) {
    const messages = [msg('user'), failed(), msg('user'), failed()]
    const w = mount(MessageList, {
      props: { state: { ...emptyState(), conversationId: 1, messages, busy: over.busy ?? false }, exchanges: buildExchanges(messages), readOnly: over.readOnly ?? false, scheduled: over.scheduled ?? false, lastUserMessageId: null, hasMore: false },
      global: { stubs: { ErrorMessage: Failure, UserMessage: true, Icon: true } },
    })
    return w.findAll('[data-error]').map((e) => e.attributes('data-retryable'))
  }

  it('offers them on the error that answers the last question, however the message was loaded', () => {
    expect(render()).toEqual(['false', 'true'])
  })

  it('withholds them while a turn runs and where the conversation cannot be written to', () => {
    expect(render({ busy: true })).toEqual(['false', 'false'])
    expect(render({ readOnly: true })).toEqual(['false', 'false'])
    expect(render({ scheduled: true })).toEqual(['false', 'false'])
  })
})
