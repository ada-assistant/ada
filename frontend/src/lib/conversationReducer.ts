import type { components } from '@/api/schema'
import type { Approval, ConnectorAuth, ConversationEvent, GeneratedMedia, Source, Step, ToolActivity } from './events'

type Detail = components['schemas']['ConversationDetailResource']
type MessageResource = components['schemas']['MessageResource']

export interface ChatMessage {
  /** Stable v-for key: `m<id>` once persisted, `s<stream_id>` while streaming, `o<n>` while optimistic. */
  key: string
  id: number | null
  role: 'user' | 'assistant'
  content: string
  error: boolean
  createdAt: string | null
  sources: Source[]
  hasReasoning: boolean
  reasoningFallback: 'length' | null
  streamId: string | null
  streaming: boolean
  tool: ToolActivity | null
  showActions: boolean
  tierName: string | null
  /** The turn's tool calls, cumulative: an event that carries none leaves the known ones alone. */
  steps: Step[]
  durationMs: number | null
  model: string | null
  reasoningMode: string | null
  /** Client clock at the first frame of the stream, for the duration of a turn the server has not timed yet. */
  startedAt: number | null
  /** An optimistic user bubble waiting for its `user_message` echo. */
  pending: boolean
  /** What the user attached to this message. */
  attachments: GeneratedMedia[]
  /** Who wrote a user message, in a conversation several people write in. */
  authorName: string | null
  /** The scheduled task's result a user message asks about; `content` is then the question alone. */
  quote: { task: string; date: string; text: string } | null
}

export interface ConversationState {
  conversationId: number | null
  uuid: string | null
  messages: ChatMessage[]
  approvals: Approval[]
  /** Connectors that asked for a sign-in during the turn: the user is the only one who can give it. */
  connectorAuths: ConnectorAuth[]
  /** A turn is running: from the user's message until `turn_complete` (or an error). */
  busy: boolean
  /** The typing indicator: busy, but nothing has streamed yet. */
  typing: boolean
  /** Streams already finalized: a replayed update for one of them must not resurrect its bubble. */
  finished: string[]
  optimistic: number
  /** Prompt + completion of the last request, null until a turn reported it and after a fold. */
  contextTokens: number | null
}

export const emptyState = (): ConversationState => ({
  conversationId: null,
  uuid: null,
  messages: [],
  approvals: [],
  connectorAuths: [],
  busy: false,
  typing: false,
  finished: [],
  contextTokens: null,
  optimistic: 0,
})

const base = (key: string, role: ChatMessage['role']): ChatMessage => ({
  key,
  id: null,
  role,
  content: '',
  error: false,
  createdAt: null,
  sources: [],
  hasReasoning: false,
  reasoningFallback: null,
  streamId: null,
  streaming: false,
  tool: null,
  showActions: false,
  tierName: null,
  steps: [],
  durationMs: null,
  model: null,
  reasoningMode: null,
  startedAt: null,
  pending: false,
  attachments: [],
  authorName: null,
  quote: null,
})

export function fromResource(m: MessageResource): ChatMessage {
  return {
    ...base(`m${m.id}`, m.role === 'user' ? 'user' : 'assistant'),
    id: m.id ?? null,
    content: m.content ?? '',
    error: m.error,
    createdAt: m.created_at ?? null,
    sources: m.sources,
    hasReasoning: m.has_reasoning,
    steps: m.steps ?? [],
    durationMs: m.duration_ms ?? null,
    model: m.model ?? null,
    reasoningMode: m.reasoning_mode ?? null,
    attachments: m.attachments ?? [],
    authorName: m.author_name ?? null,
    quote: m.quote ?? null,
  }
}

/** The step still running: the last one without an end, else the legacy single `tool` slot. */
export function currentStep(m: Pick<ChatMessage, 'steps' | 'tool'>): { label: string; icon: string } | null {
  const open = [...m.steps].reverse().find((s) => !s.ended_at)
  if (open) return { label: open.label, icon: open.icon }
  return m.tool ? { label: m.tool.label, icon: m.tool.icon } : null
}

// the bubble of a turn still running when the conversation was read: its steps are only persisted with the answer
function runningBubble(turn: NonNullable<Detail['running_turn']>): ChatMessage {
  const first = turn.steps[0]?.started_at
  return {
    ...base(`s${turn.stream_id}`, 'assistant'),
    streamId: turn.stream_id,
    streaming: true,
    steps: turn.steps,
    startedAt: first ? Date.parse(first) : Date.now(),
  }
}

export function hydrate(detail: Detail): ConversationState {
  const running = detail.running_turn
  return {
    ...emptyState(),
    conversationId: detail.id ?? null,
    uuid: detail.uuid,
    // the answer a resumed turn goes on from is the running bubble itself, which already holds its steps
    messages: [...detail.messages.filter((m) => !running?.resumes_message_id || m.id !== running.resumes_message_id).map(fromResource), ...(running ? [runningBubble(running)] : [])],
    approvals: detail.pending_approvals.map((a) => ({
      id: a.id as number,
      tool_name: a.tool_name,
      tool_label: a.tool_label,
      arguments_summary: a.arguments_summary,
      arguments: a.arguments,
      sticky: a.sticky,
      created_at: a.created_at,
    })),
    contextTokens: detail.context_tokens ?? null,
    busy: detail.awaiting_reply,
    typing: detail.awaiting_reply && !running,
  }
}

/** The optimistic bubble shown the instant the user hits send, before the server echoes it. */
export function withOptimisticUserMessage(state: ConversationState, content: string, attachments: GeneratedMedia[] = []): ConversationState {
  const n = state.optimistic + 1
  return {
    ...state,
    optimistic: n,
    // a new turn: what the last one asked for is either done or no longer worth showing
    connectorAuths: [],
    busy: true,
    typing: true,
    messages: [...state.messages, { ...base(`o${n}`, 'user'), content, attachments, pending: true, createdAt: new Date().toISOString() }],
  }
}

export function withoutOptimistic(state: ConversationState): ConversationState {
  return { ...state, busy: false, typing: false, messages: state.messages.filter((m) => !m.pending) }
}

function upsertStream(state: ConversationState, streamId: string, patch: Partial<ChatMessage>): ChatMessage[] {
  const index = state.messages.findIndex((m) => m.streamId === streamId)
  if (index === -1) {
    return [...state.messages, { ...base(`s${streamId}`, 'assistant'), streamId, startedAt: Date.now(), ...patch }]
  }
  return state.messages.map((m, i) => (i === index ? { ...m, ...patch } : m))
}

// an event without steps (null or absent) must not erase the ones already known
const withSteps = (steps: Step[] | null | undefined): Partial<ChatMessage> => (steps ? { steps } : {})

// a persisted answer that a late `assistant_final` would duplicate (reload racing the stream)
function duplicatesPersisted(state: ConversationState, content: string): boolean {
  const last = state.messages[state.messages.length - 1]
  return !!last && last.role === 'assistant' && last.streamId === null && !last.error && last.content === content && content !== ''
}

// the answer a turn left while it waited for an approval: by its id once loaded, else the one that ends the conversation
function waitingBubble(state: ConversationState, messageId: number): number {
  const byId = state.messages.findIndex((m) => m.id === messageId && m.role === 'assistant')
  if (byId !== -1) return byId
  const last = state.messages.length - 1
  const m = state.messages[last]
  return m && m.role === 'assistant' && m.id === null && !m.error && !m.streaming ? last : -1
}

/** Pure: (state, event) → state. Events of another conversation are ignored. */
export function reduce(state: ConversationState, event: ConversationEvent): ConversationState {
  if (state.conversationId === null || event.conversation_id !== state.conversationId) return state

  switch (event.type) {
    case 'user_message': {
      if (state.messages.some((m) => m.id === event.message_id)) return state
      const echo: ChatMessage = {
        ...base(`m${event.message_id}`, 'user'),
        id: event.message_id,
        content: event.content,
        createdAt: event.created_at ?? null,
        attachments: event.attachments ?? [],
        authorName: event.author_name ?? null,
      }
      // the optimistic bubble this echo confirms is replaced in place, not appended after
      // matched on the text modulo line endings (multipart turns LF into CRLF), else the oldest one waiting
      const same = (m: ChatMessage) => m.content.replace(/\r\n?/g, '\n').trim() === event.content.replace(/\r\n?/g, '\n').trim()
      const found = state.messages.findIndex((m) => m.pending && same(m))
      const pending = found !== -1 ? found : state.messages.findIndex((m) => m.pending)
      const messages = pending === -1 ? [...state.messages, echo] : state.messages.map((m, i) => (i === pending ? echo : m))
      return { ...state, messages, connectorAuths: [], busy: true, typing: state.typing || !state.messages.some((m) => m.streaming) }
    }
    case 'typing':
      return { ...state, busy: true, typing: true }
    case 'typing_cleared':
      return { ...state, typing: false }
    case 'assistant_start':
      if (state.finished.includes(event.stream_id)) return state
      return {
        ...state,
        busy: true,
        typing: false,
        messages: upsertStream(state, event.stream_id, {
          streaming: true,
          content: event.content,
          tool: event.tool ?? null,
          hasReasoning: event.has_reasoning ?? false,
          model: event.model ?? null,
          reasoningMode: event.reasoning_mode ?? null,
          ...withSteps(event.steps),
        }),
      }
    case 'assistant_update':
      if (state.finished.includes(event.stream_id)) return state
      return {
        ...state,
        busy: true,
        typing: false,
        messages: upsertStream(state, event.stream_id, {
          streaming: true,
          content: event.content,
          tool: event.tool ?? null,
          sources: event.sources ?? [],
          hasReasoning: event.has_reasoning ?? false,
          ...withSteps(event.steps),
        }),
      }
    case 'assistant_steps':
      if (state.finished.includes(event.stream_id)) return state
      return { ...state, busy: true, typing: false, messages: upsertStream(state, event.stream_id, { streaming: true, steps: event.steps }) }
    case 'assistant_final': {
      if (state.finished.includes(event.stream_id)) return state
      // a backend that reports no usage sends 0: the last known size stays
      const contextTokens = event.usage?.context_tokens || state.contextTokens
      if (duplicatesPersisted(state, event.content) && !state.messages.some((m) => m.streamId === event.stream_id)) {
        return { ...state, finished: [...state.finished, event.stream_id], typing: false, contextTokens }
      }
      const known = state.messages.find((m) => m.streamId === event.stream_id)
      return {
        ...state,
        typing: false,
        contextTokens,
        finished: [...state.finished, event.stream_id],
        messages: upsertStream(state, event.stream_id, {
          streaming: false,
          showActions: true,
          content: event.content,
          tool: null,
          sources: event.sources ?? [],
          hasReasoning: event.has_reasoning ?? false,
          reasoningFallback: event.reasoning_fallback ?? null,
          createdAt: new Date().toISOString(),
          // the server times the turn only in the persisted row: until the next load, the client clock stands in
          durationMs: known?.startedAt ? Date.now() - known.startedAt : null,
          ...withSteps(event.steps),
        }),
      }
    }
    case 'assistant_resumed': {
      if (state.finished.includes(event.stream_id) || state.messages.some((m) => m.streamId === event.stream_id)) return state
      const waiting = waitingBubble(state, event.message_id)
      if (waiting === -1) return state
      const resumed: Partial<ChatMessage> = { id: null, streamId: event.stream_id, streaming: true, showActions: false, content: '', tool: null, sources: [], startedAt: Date.now(), ...withSteps(event.steps) }
      return { ...state, busy: true, typing: false, messages: state.messages.map((m, i) => (i === waiting ? { ...m, ...resumed } : m)) }
    }
    case 'assistant_removed':
      return { ...state, messages: state.messages.filter((m) => m.streamId !== event.stream_id) }
    case 'error': {
      const failed: Partial<ChatMessage> = {
        error: true,
        streaming: false,
        content: event.message,
        showActions: event.show_actions ?? false,
        tierName: event.tier_name ?? null,
        tool: null,
        createdAt: new Date().toISOString(),
      }
      const streamId = event.stream_id ?? `error-${state.messages.length}`
      return {
        ...state,
        busy: false,
        typing: false,
        finished: [...state.finished, streamId],
        messages: upsertStream({ ...state, messages: state.messages.filter((m) => !m.pending || m.id !== null) }, streamId, failed),
      }
    }
    case 'approval_request':
      if (state.approvals.some((a) => a.id === event.id)) return state
      return {
        ...state,
        approvals: [
          ...state.approvals,
          { id: event.id, tool_name: event.tool_name, tool_label: event.tool_label, arguments_summary: event.arguments_summary, arguments: event.arguments, sticky: event.sticky, created_at: event.created_at },
        ],
      }
    case 'connector_auth_required':
      if (state.connectorAuths.some((c) => c.connector_id === event.connector_id)) return state
      return { ...state, connectorAuths: [...state.connectorAuths, { connector_id: event.connector_id, label: event.label }] }
    case 'approval_removed':
      return { ...state, approvals: state.approvals.filter((a) => a.id !== event.id || a.decision) }
    // folded into the summary on the server: the next request's size is unknown until it is made
    case 'conversation_compacted':
      return { ...state, contextTokens: null }
    case 'turn_complete':
      return { ...state, busy: false, typing: false, messages: state.messages.map((m) => (m.streaming ? { ...m, streaming: false, showActions: true, tool: null } : m)) }
  }
}
