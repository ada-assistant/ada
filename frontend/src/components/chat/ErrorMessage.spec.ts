import { createPinia, setActivePinia } from 'pinia'
import { mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it } from 'vitest'
import { type ChatMessage, fromResource } from '@/lib/conversationReducer'
import ErrorMessage from './ErrorMessage.vue'

const message = (over: Partial<ChatMessage> = {}): ChatMessage => ({
  ...fromResource({ id: 1, role: 'assistant', content: 'Boom', error: true, has_reasoning: false, created_at: '2026-10-15T10:00:00+00:00', sources: [] } as never),
  ...over,
})
const render = (m: ChatMessage, retryable = false) => mount(ErrorMessage, { props: { message: m, scheduled: false, retryable }, global: { stubs: { Icon: true } } })

describe('ErrorMessage', () => {
  beforeEach(() => setActivePinia(createPinia()))

  it('shows the time of an error that cannot be tried again, without actions', () => {
    const w = render(message())

    expect(w.find('time').attributes('datetime')).toBe('2026-10-15T10:00:00+00:00')
    expect(w.find('button').exists()).toBe(false)
  })

  it('shows the retry action next to the time on an error reloaded from the API', () => {
    const w = render(message(), true)

    expect(w.find('button').exists()).toBe(true)
    expect(w.find('time').exists()).toBe(true)
  })

  it('shows no footer without a date nor actions', () => {
    const w = render(message({ createdAt: null }))

    expect(w.find('time').exists()).toBe(false)
  })
})
