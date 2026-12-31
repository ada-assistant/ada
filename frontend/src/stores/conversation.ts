import { defineStore } from 'pinia'
import { computed, ref } from 'vue'
import { ApiError, api, call } from '@/api/client'
import type { components } from '@/api/schema'
import { mercure } from '@/composables/useMercure'
import {
  type ConversationState,
  emptyState,
  fromResource,
  hydrate,
  reduce,
  withOptimisticUserMessage,
  withoutOptimistic,
} from '@/lib/conversationReducer'
import { localPreviews, toFormData } from '@/lib/attachments'
import { isConversationEvent } from '@/lib/events'
import { log } from '@/lib/log'
import { useSidebarStore } from './sidebar'

export type ConversationDetail = components['schemas']['ConversationDetailResource']

export interface Outgoing {
  message: string
  tier: string | null
  reasoning: string | null
  projectId?: number | null
  files?: File[]
  temporary?: boolean
  // the run of a scheduled task whose result the first message asks about
  taskRunId?: number
}

export const useConversationStore = defineStore('conversation', () => {
  const state = ref<ConversationState>(emptyState())
  const detail = ref<ConversationDetail | null>(null)
  const hasMoreMessages = ref(false)
  const loadingOlder = ref(false)

  const uuid = computed(() => detail.value?.uuid ?? null)
  const lastUserMessageId = computed(() => {
    const users = state.value.messages.filter((m) => m.role === 'user' && m.id !== null)
    return users.length > 0 ? (users[users.length - 1].id as number) : null
  })

  // nothing to show yet: the welcome screen, with no thread and no panel
  const isEmpty = computed(
    () => state.value.messages.length === 0 && !state.value.busy && state.value.approvals.length === 0 && !(detail.value?.read_only ?? false),
  )

  function set(next: ConversationDetail | null): void {
    detail.value = next
    state.value = next ? hydrate(next) : emptyState()
    hasMoreMessages.value = next?.has_more_messages ?? false
  }

  async function load(target: string): Promise<void> {
    set(await call(api.GET('/api/web/conversations/{uuid}', { params: { path: { uuid: target } } })))
  }

  /** A re-fetch that keeps what is on screen if the request fails (a flaky mobile connection). */
  async function resync(): Promise<void> {
    if (!uuid.value) return
    try {
      await load(uuid.value)
    } catch (e) {
      if (!(e instanceof ApiError) || e.status === 404) throw e
      log.warn('Re-reading the open conversation failed; keeping what is on screen', { status: e.status })
    }
  }

  function reset(): void {
    set(null)
  }

  mercure.subscribe((event) => {
    if (isConversationEvent(event)) {
      state.value = reduce(state.value, event)
    } else if (event.type === 'conversation_updated' && detail.value?.id === event.id) {
      detail.value = {
        ...detail.value,
        title: event.title,
        title_pending: false,
        archived: event.archived ?? detail.value.archived,
        // the menu of the page reads these: what it offers follows what was just chosen
        favorite: event.favorite ?? detail.value.favorite,
        project_id: event.project_id === undefined ? detail.value.project_id : event.project_id,
      }
    }
  })

  async function loadOlder(): Promise<void> {
    const first = state.value.messages.find((m) => m.id !== null)
    if (!uuid.value || !first || loadingOlder.value) return
    loadingOlder.value = true
    try {
      const page = await call(
        api.GET('/api/web/conversations/{uuid}/messages', { params: { path: { uuid: uuid.value }, query: { before: first.id as number } } }),
      )
      state.value = { ...state.value, messages: [...page.messages.map(fromResource), ...state.value.messages] }
      hasMoreMessages.value = page.has_more
    } finally {
      loadingOlder.value = false
    }
  }

  /** Sends a message; resolves with the new conversation's uuid when this created one. */
  async function send(outgoing: Outgoing): Promise<string | null> {
    // temporary is decided by the message that starts the conversation, never by a later one
    const temporary = !detail.value && outgoing.temporary === true
    const body = { message: outgoing.message, tier: outgoing.tier, reasoning: outgoing.reasoning, project_id: outgoing.projectId ?? null, temporary, task_run_id: outgoing.taskRunId ?? null }
    const files = outgoing.files ?? []
    // files make it a multipart form; without any the body stays JSON
    const options = files.length > 0 ? { bodySerializer: () => toFormData(body, files) } : {}
    if (!detail.value) {
      const created = await call(api.POST('/api/web/conversations', { body, ...options }))
      set(created)
      void useSidebarStore().load()
      return created.uuid
    }

    state.value = withOptimisticUserMessage(state.value, outgoing.message, localPreviews(files, `o${state.value.optimistic + 1}`))
    try {
      await call(api.POST('/api/web/conversations/{uuid}/messages', { params: { path: { uuid: detail.value.uuid } }, body, ...options }))
    } catch (e) {
      state.value = withoutOptimistic(state.value)
      throw e
    }
    return null
  }

  async function stop(): Promise<void> {
    if (uuid.value) await call(api.POST('/api/web/conversations/{uuid}/stop', { params: { path: { uuid: uuid.value } } }))
  }

  async function regenerate(tier?: string): Promise<void> {
    if (!uuid.value) return
    await call(api.POST('/api/web/conversations/{uuid}/regenerate', { params: { path: { uuid: uuid.value } }, body: (tier ? { tier } : {}) as never }))
    // the answer being replaced is dropped server-side: re-read, then wait for the new turn's events
    await load(uuid.value)
    state.value = { ...state.value, busy: true, typing: true }
  }

  async function edit(id: number, content: string): Promise<void> {
    if (!uuid.value) return
    await call(api.PUT('/api/web/conversations/{uuid}/messages/{id}', { params: { path: { uuid: uuid.value, id: String(id) } }, body: { content } }))
    await load(uuid.value)
    state.value = { ...state.value, busy: true, typing: true }
  }

  async function decide(id: number, decision: 'approve' | 'deny', remember = false): Promise<void> {
    if (!uuid.value) return
    try {
      await call(api.POST('/api/web/conversations/{uuid}/approvals/{id}', { params: { path: { uuid: uuid.value, id: String(id) } }, body: { decision, remember, resubmit: false } }))
    } catch (e) {
      // already decided (another tab, a messaging app): the card is stale either way; any other refusal decided nothing
      if (!(e instanceof ApiError) || e.code !== 'already_resolved') throw e
    }
    const afterKey = state.value.messages[state.value.messages.length - 1]?.key ?? null
    state.value = { ...state.value, approvals: state.value.approvals.map((a) => (a.id === id ? { ...a, decision, afterKey } : a)) }
  }

  return { state, detail, uuid, hasMoreMessages, loadingOlder, lastUserMessageId, isEmpty, set, load, resync, reset, loadOlder, send, stop, regenerate, edit, decide }
})
