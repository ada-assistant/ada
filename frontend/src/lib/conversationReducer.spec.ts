import { describe, expect, it } from 'vitest'
import type { ConversationEvent } from './events'
import { type ConversationState, currentStep, emptyState, hydrate, reduce, withOptimisticUserMessage, withoutOptimistic } from './conversationReducer'

const CID = 7
const start = (): ConversationState => ({ ...emptyState(), conversationId: CID, uuid: 'u' })
const apply = (state: ConversationState, ...events: Array<Partial<ConversationEvent> & { type: ConversationEvent['type'] }>): ConversationState =>
  events.reduce((s, e) => reduce(s, { conversation_id: CID, ...e } as ConversationEvent), state)

describe('conversation reducer', () => {
  it('runs a whole turn: user → typing → stream → final → complete', () => {
    const state = apply(
      start(),
      { type: 'user_message', message_id: 1, content: 'hi' },
      { type: 'typing' },
      { type: 'assistant_start', stream_id: 'a', content: '' },
      { type: 'assistant_update', stream_id: 'a', content: 'Hel', tool: null },
      { type: 'assistant_update', stream_id: 'a', content: 'Hello' },
      { type: 'assistant_final', stream_id: 'a', content: 'Hello!' },
      { type: 'turn_complete' },
    )
    expect(state.messages.map((m) => [m.role, m.content])).toEqual([['user', 'hi'], ['assistant', 'Hello!']])
    expect(state.messages[1]).toMatchObject({ streaming: false, showActions: true })
    expect(state).toMatchObject({ busy: false, typing: false })
  })

  it('shows the typing indicator until the first stream frame, then hides it', () => {
    let state = apply(start(), { type: 'user_message', message_id: 1, content: 'x' }, { type: 'typing' })
    expect(state.typing).toBe(true)
    state = apply(state, { type: 'assistant_start', stream_id: 'a', content: '' })
    expect(state.typing).toBe(false)
    expect(state.busy).toBe(true)
  })

  it('keeps who wrote a message echoed from a conversation several people write in', () => {
    const state = apply(start(), { type: 'user_message', message_id: 1, content: 'hi', author_name: 'Léa' }, { type: 'user_message', message_id: 2, content: 'yo' })
    expect(state.messages.map((m) => m.authorName)).toEqual(['Léa', null])
  })

  it('morphs one bubble in place while a tool is announced then cleared', () => {
    const state = apply(
      start(),
      { type: 'assistant_start', stream_id: 'a', content: '', tool: { name: 'web_fetch', label: 'tool.x', icon: 'lucide:globe' } },
      { type: 'assistant_update', stream_id: 'a', content: 'text', tool: null },
    )
    expect(state.messages).toHaveLength(1)
    expect(state.messages[0].tool).toBeNull()
  })

  it('is idempotent under replay: the same events twice give the same state', () => {
    const events = [
      { type: 'user_message', message_id: 1, content: 'hi' },
      { type: 'assistant_update', stream_id: 'a', content: 'Hel' },
      { type: 'assistant_update', stream_id: 'a', content: 'Hello' },
      { type: 'assistant_final', stream_id: 'a', content: 'Hello' },
      { type: 'approval_request', id: 5, tool_name: 't', tool_label: 'l' },
    ] as const
    const once = apply(start(), ...events)
    const twice = apply(once, ...events)
    expect(twice.messages).toEqual(once.messages)
    expect(twice.approvals).toEqual(once.approvals)
  })

  it('does not resurrect a finalized stream from a late update', () => {
    const state = apply(start(), { type: 'assistant_final', stream_id: 'a', content: 'done' }, { type: 'assistant_update', stream_id: 'a', content: 'do' })
    expect(state.messages).toHaveLength(1)
    expect(state.messages[0].content).toBe('done')
  })

  it('keeps two turns apart by stream_id', () => {
    const state = apply(
      start(),
      { type: 'assistant_final', stream_id: 'a', content: 'first' },
      { type: 'assistant_start', stream_id: 'b', content: '' },
      { type: 'assistant_update', stream_id: 'b', content: 'second' },
    )
    expect(state.messages.map((m) => m.content)).toEqual(['first', 'second'])
  })

  it('ignores events of another conversation', () => {
    const state = reduce(start(), { type: 'typing', conversation_id: 99 })
    expect(state.typing).toBe(false)
  })

  it('ignores everything until a conversation is bound', () => {
    expect(reduce(emptyState(), { type: 'typing', conversation_id: CID })).toEqual(emptyState())
  })

  it('replaces the optimistic bubble with its echo instead of duplicating it', () => {
    let state = withOptimisticUserMessage(start(), 'hello')
    expect(state.messages[0]).toMatchObject({ pending: true, key: 'o1' })
    state = apply(state, { type: 'user_message', message_id: 3, content: 'hello' })
    expect(state.messages).toHaveLength(1)
    expect(state.messages[0]).toMatchObject({ id: 3, pending: false, key: 'm3' })
  })

  it('confirms the optimistic bubble when the echo only differs by line endings', () => {
    let state = withOptimisticUserMessage(start(), 'a\nb')
    state = apply(state, { type: 'user_message', message_id: 3, content: 'a\r\nb', created_at: '2026-01-01T10:00:00+00:00' })
    expect(state.messages).toHaveLength(1)
    expect(state.messages[0]).toMatchObject({ id: 3, pending: false, createdAt: '2026-01-01T10:00:00+00:00' })
  })

  it('confirms the oldest waiting bubble even when the echo text differs', () => {
    let state = withOptimisticUserMessage(start(), 'hello')
    state = apply(state, { type: 'user_message', message_id: 3, content: 'hello!' })
    expect(state.messages).toHaveLength(1)
    expect(state.messages[0]).toMatchObject({ id: 3, pending: false })
  })

  it('does not append the same user message twice', () => {
    const state = apply(start(), { type: 'user_message', message_id: 1, content: 'a' }, { type: 'user_message', message_id: 1, content: 'a' })
    expect(state.messages).toHaveLength(1)
  })

  it('drops the optimistic bubble when the send fails', () => {
    const state = withoutOptimistic(withOptimisticUserMessage(start(), 'x'))
    expect(state.messages).toEqual([])
    expect(state.busy).toBe(false)
  })

  it('replaces a streaming bubble by the error that ended it, with its actions', () => {
    const state = apply(
      start(),
      { type: 'assistant_update', stream_id: 'a', content: 'partial' },
      { type: 'error', stream_id: 'a', message: 'boom', show_actions: true, tier_name: 'fast' },
    )
    expect(state.messages).toHaveLength(1)
    expect(state.messages[0]).toMatchObject({ error: true, content: 'boom', showActions: true, tierName: 'fast', streaming: false })
    expect(state.busy).toBe(false)
  })

  it('adds and removes tool approvals, once each', () => {
    let state = apply(start(), { type: 'approval_request', id: 1, tool_name: 'a', tool_label: 'A' }, { type: 'approval_request', id: 1, tool_name: 'a', tool_label: 'A' })
    expect(state.approvals).toHaveLength(1)
    state = apply(state, { type: 'approval_removed', id: 1 })
    expect(state.approvals).toEqual([])
  })

  it('removes a bubble on assistant_removed', () => {
    const state = apply(start(), { type: 'assistant_update', stream_id: 'a', content: 'x' }, { type: 'assistant_removed', stream_id: 'a' })
    expect(state.messages).toEqual([])
  })

  it('closes a stream left open by a turn that ended without a final', () => {
    const state = apply(start(), { type: 'assistant_update', stream_id: 'a', content: 'cut' }, { type: 'turn_complete' })
    expect(state.messages[0]).toMatchObject({ streaming: false, showActions: true })
  })

  it('keeps the size of the last request, and forgets it once the conversation is folded', () => {
    const usage = { prompt_tokens: 30_000, completion_tokens: 400, cached_tokens: 0, context_tokens: 12_400 }
    const sized = apply(start(), { type: 'assistant_final', stream_id: 'a', content: 'Hello', usage })
    expect(sized.contextTokens).toBe(12_400)

    // a backend that reports no usage must not erase what is known
    const silent = apply(sized, { type: 'assistant_final', stream_id: 'b', content: 'Again', usage: { ...usage, context_tokens: 0 } })
    expect(silent.contextTokens).toBe(12_400)

    expect(apply(silent, { type: 'conversation_compacted', folded: 6 }).contextTokens).toBeNull()
  })

  it('does not duplicate a persisted answer when its final arrives after a reload', () => {
    const detail = {
      id: CID,
      uuid: 'u',
      awaiting_reply: false,
      pending_approvals: [],
      messages: [{ id: 2, role: 'assistant', content: 'Same', error: false, has_reasoning: false, sources: [] }],
    }
    const state = apply(hydrate(detail as never), { type: 'assistant_final', stream_id: 'a', content: 'Same' })
    expect(state.messages).toHaveLength(1)
  })

  describe('a turn still running when the conversation is read', () => {
    const step = { tool: 'web_search', label: 'Search', icon: 'lucide:search', detail: null, started_at: '2026-12-01T10:00:00+00:00', ended_at: null, ok: null }
    const running = () =>
      hydrate({ id: CID, uuid: 'u', awaiting_reply: true, pending_approvals: [], messages: [{ id: 1, role: 'user', content: 'q', error: false, sources: [], steps: [] }], running_turn: { stream_id: `${CID}-1`, steps: [step] } } as never)

    it('brings back its bubble with the steps known so far', () => {
      const state = running()
      const bubble = state.messages[state.messages.length - 1]
      expect(bubble).toMatchObject({ role: 'assistant', streaming: true, streamId: `${CID}-1`, steps: [step] })
      expect(state.busy).toBe(true)
      expect(state.typing).toBe(false)
    })

    it('keeps the steps while the answer streams in, then finalizes the same bubble', () => {
      let state = apply(running(), { type: 'assistant_update', stream_id: `${CID}-1`, content: 'Hel' })
      expect(state.messages.filter((m) => m.role === 'assistant')).toHaveLength(1)
      expect(state.messages[state.messages.length - 1].steps).toEqual([step])
      state = apply(state, { type: 'assistant_final', stream_id: `${CID}-1`, content: 'Hello' })
      expect(state.messages.filter((m) => m.role === 'assistant')).toHaveLength(1)
      expect(state.messages[state.messages.length - 1]).toMatchObject({ content: 'Hello', streaming: false, steps: [step] })
    })
  })

  describe('a turn that goes on after an approval', () => {
    const step = (tool: string) => ({ tool, label: `L ${tool}`, icon: 'lucide:globe', detail: null, started_at: '2026-12-01T10:00:00+00:00', ended_at: '2026-12-01T10:00:01+00:00', ok: true })
    const waiting = () =>
      apply(
        start(),
        { type: 'user_message', message_id: 1, content: 'schedule it' },
        { type: 'assistant_start', stream_id: 'a', content: '', steps: [step('reasoning'), step('schedule_create')] },
        { type: 'assistant_final', stream_id: 'a', content: 'I need your approval.' },
        { type: 'turn_complete' },
      )

    it('goes on in the bubble that waited instead of opening a second one', () => {
      const before = waiting()
      let state = apply(before, { type: 'assistant_resumed', stream_id: 'b', message_id: 2, steps: [step('reasoning')] })
      expect(state.messages).toHaveLength(2)
      expect(state.messages[1]).toMatchObject({ key: before.messages[1].key, streamId: 'b', streaming: true, content: '', showActions: false })
      expect(state).toMatchObject({ busy: true, typing: false })

      state = apply(
        state,
        { type: 'assistant_start', stream_id: 'b', content: '' },
        { type: 'assistant_steps', stream_id: 'b', steps: [step('reasoning'), step('schedule_create'), step('reasoning')] },
        { type: 'assistant_final', stream_id: 'b', content: 'Scheduled.' },
        { type: 'turn_complete' },
      )
      expect(state.messages.map((m) => [m.role, m.content])).toEqual([['user', 'schedule it'], ['assistant', 'Scheduled.']])
      expect(state.messages[1].steps.map((s) => s.tool)).toEqual(['reasoning', 'schedule_create', 'reasoning'])
    })

    it('finds the bubble by its id once the conversation was loaded', () => {
      const loaded = hydrate({
        id: CID,
        uuid: 'u',
        awaiting_reply: false,
        pending_approvals: [],
        messages: [
          { id: 1, role: 'user', content: 'q', error: false, sources: [], steps: [] },
          { id: 2, role: 'assistant', content: 'I need your approval.', error: false, sources: [], steps: [step('schedule_create')] },
        ],
      } as never)
      const state = apply(loaded, { type: 'assistant_resumed', stream_id: 'b', message_id: 2, steps: [] }, { type: 'assistant_final', stream_id: 'b', content: 'Scheduled.' })
      expect(state.messages.map((m) => [m.key, m.content])).toEqual([['m1', 'q'], ['m2', 'Scheduled.']])
    })

    it('is ignored when replayed, and when no bubble waits', () => {
      const resumed = apply(waiting(), { type: 'assistant_resumed', stream_id: 'b', message_id: 2 }, { type: 'assistant_update', stream_id: 'b', content: 'Sched' })
      expect(apply(resumed, { type: 'assistant_resumed', stream_id: 'b', message_id: 2 })).toEqual(resumed)

      const asked = apply(start(), { type: 'user_message', message_id: 1, content: 'q' })
      expect(apply(asked, { type: 'assistant_resumed', stream_id: 'b', message_id: 2 })).toEqual(asked)
    })

    it('shows one bubble when the conversation is read while it goes on', () => {
      const state = hydrate({
        id: CID,
        uuid: 'u',
        awaiting_reply: true,
        pending_approvals: [],
        messages: [
          { id: 1, role: 'user', content: 'q', error: false, sources: [], steps: [] },
          { id: 2, role: 'assistant', content: 'I need your approval.', error: false, sources: [], steps: [step('schedule_create')] },
        ],
        running_turn: { stream_id: `${CID}-2`, steps: [step('reasoning')], resumes_message_id: 2 },
      } as never)
      expect(state.messages.map((m) => m.key)).toEqual(['m1', `s${CID}-2`])
    })
  })

  it('hydrates a conversation that is still awaiting its reply', () => {
    const state = hydrate({ id: CID, uuid: 'u', awaiting_reply: true, pending_approvals: [{ id: 4, tool_name: 't', tool_label: 'T', sticky: false }], messages: [] } as never)
    expect(state).toMatchObject({ busy: true, typing: true })
    expect(state.approvals).toHaveLength(1)
  })
  describe('connector sign-in requests', () => {
    const request = { type: 'connector_auth_required', connector_id: 3, label: 'Cookbook' } as const

    it('keeps one request per connector, however often the model retries', () => {
      const state = apply(start(), request, request, { ...request, connector_id: 4, label: 'Nuxt' })
      expect(state.connectorAuths).toEqual([
        { connector_id: 3, label: 'Cookbook' },
        { connector_id: 4, label: 'Nuxt' },
      ])
    })

    it('drops them when the user starts another turn', () => {
      expect(withOptimisticUserMessage(apply(start(), request), 'hello').connectorAuths).toEqual([])
      expect(apply(start(), request, { type: 'user_message', message_id: 1, content: 'hello' }).connectorAuths).toEqual([])
    })

    it('starts empty, also for a conversation loaded from the server', () => {
      expect(emptyState().connectorAuths).toEqual([])
    })
  })

  describe('turn steps', () => {
    const step = (tool: string, over: Record<string, unknown> = {}) => ({ tool, label: `L ${tool}`, icon: 'lucide:globe', started_at: '2026-10-06T07:00:00Z', ended_at: null, ...over })

    it('folds assistant_steps into the stream and keeps them on a text update that carries none', () => {
      const state = apply(
        start(),
        { type: 'assistant_start', stream_id: 'a', content: '' },
        { type: 'assistant_steps', stream_id: 'a', steps: [step('web_search')] },
        { type: 'assistant_update', stream_id: 'a', content: 'Hel' },
        { type: 'assistant_update', stream_id: 'a', content: 'Hello', steps: null },
      )
      expect(state.messages[0].steps.map((s) => s.tool)).toEqual(['web_search'])
    })

    it('replaces the list with the cumulative one of the next event', () => {
      const state = apply(
        start(),
        { type: 'assistant_steps', stream_id: 'a', steps: [step('a')] },
        { type: 'assistant_steps', stream_id: 'a', steps: [step('a', { ended_at: 'x' }), step('b')] },
      )
      expect(state.messages[0].steps).toHaveLength(2)
      expect(currentStep(state.messages[0])).toEqual({ label: 'L b', icon: 'lucide:globe' })
    })

    it('keeps the media a step made through the stream and its final frame', () => {
      const media = [{ id: 'a', kind: 'audio', url: '/api/web/media/a' }]
      const drawn = step('audio_generate', { ended_at: 'x', media })
      const streaming = apply(start(), { type: 'assistant_start', stream_id: 'a', content: '' }, { type: 'assistant_steps', stream_id: 'a', steps: [drawn] }, { type: 'assistant_update', stream_id: 'a', content: 'Here' })
      expect(streaming.messages[0].steps[0].media).toEqual(media)

      const final = apply(streaming, { type: 'assistant_final', stream_id: 'a', content: 'Here it is', steps: [drawn] })
      expect(final.messages[0].steps[0].media).toEqual(media)
    })

    it('ignores a replayed assistant_steps once the stream is final, and keeps the final steps', () => {
      const final = apply(start(), { type: 'assistant_start', stream_id: 'a', content: '' }, { type: 'assistant_final', stream_id: 'a', content: 'done', steps: [step('a', { ended_at: 'x' })] })
      const replay = apply(final, { type: 'assistant_steps', stream_id: 'a', steps: [step('a')] })
      expect(replay.messages[0].steps[0].ended_at).toBe('x')
      expect(replay.messages[0].durationMs).not.toBeNull()
    })

    it('carries model and reasoning mode from the start frame', () => {
      const state = apply(start(), { type: 'assistant_start', stream_id: 'a', content: '', model: 'fast', reasoning_mode: 'deep' })
      expect(state.messages[0]).toMatchObject({ model: 'fast', reasoningMode: 'deep' })
    })

    it('hydrates steps, duration and model from a persisted message', () => {
      const detail = {
        id: CID,
        uuid: 'u',
        awaiting_reply: false,
        pending_approvals: [],
        messages: [{ id: 2, role: 'assistant', content: 'x', error: false, has_reasoning: false, sources: [], steps: [step('a', { ended_at: 'x' })], duration_ms: 6000, model: 'fast', reasoning_mode: null }],
      }
      expect(hydrate(detail as never).messages[0]).toMatchObject({ durationMs: 6000, model: 'fast', steps: [{ tool: 'a' }] })
    })

    it('falls back on the legacy tool slot while no step is open', () => {
      expect(currentStep({ steps: [], tool: { name: 't', label: 'Tool', icon: 'lucide:wrench' } })).toEqual({ label: 'Tool', icon: 'lucide:wrench' })
      expect(currentStep({ steps: [], tool: null })).toBeNull()
    })
  })
})

describe('conversation reducer: attachments', () => {
  const pdf = { id: 'a1', kind: 'file', url: '/api/web/attachments/a1', filename: 'report.pdf', size: 10 }

  it('carries the files of a persisted message', () => {
    const state = hydrate({
      id: CID,
      uuid: 'u',
      messages: [{ id: 1, role: 'user', content: 'read it', error: false, has_reasoning: false, created_at: null, sources: [], attachments: [pdf] }],
      pending_approvals: [],
      awaiting_reply: false,
    } as never)

    expect(state.messages[0].attachments).toEqual([pdf])
  })

  it('has none for a message that carries none', () => {
    expect(apply(start(), { type: 'user_message', message_id: 1, content: 'hi' }).messages[0].attachments).toEqual([])
  })

  it('shows the local previews of an optimistic message, then the echo\'s own files', () => {
    const local = { id: 'o1-0', kind: 'file', url: 'blob:x', filename: 'report.pdf', size: 10 }
    let state = withOptimisticUserMessage(start(), 'read it', [local])
    expect(state.messages[0].attachments).toEqual([local])

    state = apply(state, { type: 'user_message', message_id: 3, content: 'read it', attachments: [pdf] })

    expect(state.messages).toHaveLength(1)
    expect(state.messages[0]).toMatchObject({ id: 3, pending: false, attachments: [pdf] })
  })

  it('matches the echo of a message made of files only', () => {
    let state = withOptimisticUserMessage(start(), '', [{ id: 'o1-0', kind: 'file', url: 'blob:x' }])
    state = apply(state, { type: 'user_message', message_id: 3, content: '', attachments: [pdf] })

    expect(state.messages).toHaveLength(1)
    expect(state.messages[0].attachments).toEqual([pdf])
  })
})

