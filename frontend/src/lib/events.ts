import { log } from '@/lib/log'
// the Mercure JSON protocol (ConversationEventPublisher + UserEventPublisher)
export interface Source {
  name: string
  reference: string
  snippet: string
  index?: number
  host?: string
}

export interface GeneratedMedia {
  id: string
  kind: string
  url: string
  filename?: string | null
  size?: number | null
}

/** The artifact a tool call wrote, at the version it left it. */
export interface ArtifactRef {
  id: string
  version: number
  type: string
  title: string
}

export interface Step {
  tool: string
  label: string
  icon: string
  detail?: string | null
  started_at: string
  ended_at?: string | null
  ok?: boolean | null
  media?: GeneratedMedia[]
  artifact?: ArtifactRef | null
  /** The calls a sub-task made inside this one (a delegation). */
  children?: Step[]
  /** The sites whose links the call handed to the model. */
  hosts?: string[]
  /** What the model sent the tool; a null value is one never shown (a header, a token). */
  arguments?: { name: string; value?: string | null }[]
}

export interface ToolActivity {
  name: string
  label: string
  icon: string
}

export interface Approval {
  id: number
  tool_name: string
  tool_label: string
  arguments_summary?: string | null
  /** The whole call, where the summary is cut to a length. */
  arguments?: Record<string, unknown> | null
  sticky?: boolean
  created_at?: string | null
  /** Client-only: set once the user decides, so the card folds into a one-line verdict instead of vanishing. */
  decision?: 'approve' | 'deny' | null
  /** Client-only: key of the message the verdict sits after. */
  afterKey?: string | null
}

export interface ConnectorAuth {
  connector_id: number
  label: string
}

interface Base {
  conversation_id: number
}

export type ConversationEvent =
  | (Base & { type: 'user_message'; message_id: number; content: string; created_at?: string; attachments?: GeneratedMedia[]; author_name?: string | null })
  | (Base & { type: 'typing' })
  | (Base & { type: 'typing_cleared' })
  | (Base & {
      type: 'assistant_start'
      stream_id: string
      content: string
      tool?: ToolActivity | null
      has_reasoning?: boolean
      model?: string | null
      reasoning_mode?: string | null
      steps?: Step[] | null
    })
  | (Base & {
      type: 'assistant_update' | 'assistant_final'
      stream_id: string
      content: string
      tool?: ToolActivity | null
      sources?: Source[]
      has_reasoning?: boolean
      reasoning_fallback?: 'length' | null
      steps?: Step[] | null
      /** The final frame only: the turn's totals, and the size of its last request. */
      usage?: { prompt_tokens: number; completion_tokens: number; cached_tokens: number; context_tokens: number } | null
    })
  | (Base & { type: 'assistant_steps'; stream_id: string; steps: Step[] })
  | (Base & { type: 'assistant_removed'; stream_id: string })
  /** A turn that waited for an approval goes on: the bubble of `message_id` becomes this stream's. */
  | (Base & { type: 'assistant_resumed'; stream_id: string; message_id: number; steps?: Step[] | null })
  | (Base & { type: 'error'; message: string; stream_id?: string | null; show_actions?: boolean; tier_name?: string | null })
  | (Base & ({ type: 'approval_request' } & Approval))
  | (Base & { type: 'approval_removed'; id: number })
  | (Base & { type: 'connector_auth_required'; connector_id: number; label: string })
  | (Base & { type: 'turn_complete' })
  | (Base & { type: 'conversation_compacted'; folded: number })

export type UserEvent =
  | { type: 'conversation_updated'; id: number; uuid: string; title: string | null; favorite?: boolean; project_id?: number | null; archived?: boolean }
  | { type: 'conversation_activity'; id: number; unread: boolean; unread_total: number; badge: number }
  | { type: 'conversation_removed'; id: number }
  | { type: 'conversation_turn'; id: number; running: boolean }
  | { type: 'notification'; unread: number; badge: number }
  // a memory theme's note was written again; the page reads it back from the API
  | { type: 'memory_theme'; id: number }
  // a scheduled run started or ended; ids and a status only
  | { type: 'task_run'; task_id: number; run_id: number; status: string; conversation_id: number | null }

export type MercureEvent = ConversationEvent | UserEvent

const KNOWN = new Set([
  'user_message',
  'typing',
  'typing_cleared',
  'assistant_start',
  'assistant_update',
  'assistant_final',
  'assistant_steps',
  'assistant_removed',
  'assistant_resumed',
  'error',
  'approval_request',
  'approval_removed',
  'connector_auth_required',
  'turn_complete',
  'conversation_compacted',
  'conversation_updated',
  'conversation_activity',
  'conversation_removed',
  'conversation_turn',
  'notification',
  'task_run',
  'memory_theme',
])

/** Parses one SSE `data` field; anything that is not JSON, and unknown types, yield null. */
export function parseEvent(data: string): MercureEvent | null {
  let parsed: unknown
  try {
    parsed = JSON.parse(data)
  } catch {
    log.warn('A Mercure frame is not valid JSON', { length: data.length })
    return null
  }
  if (typeof parsed !== 'object' || parsed === null) return null
  const type = (parsed as { type?: unknown }).type
  if (typeof type === 'string' && KNOWN.has(type)) return parsed as MercureEvent
  // the protocol only grows: an unknown type means the SPA is older than the API, once per type is enough
  if (typeof type === 'string') log.warn('A Mercure frame has a type this SPA does not know', { type })
  return null
}

// a task_run names the conversation it ran in, but it is the task page's news, not that conversation's
export const isConversationEvent = (e: MercureEvent): e is ConversationEvent => 'conversation_id' in e && e.type !== 'task_run'
