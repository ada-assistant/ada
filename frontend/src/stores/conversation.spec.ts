import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { ApiError, api } from '@/api/client'
import { useConversationStore } from './conversation'

vi.mock('@/api/client', () => ({
  ApiError: class extends Error {
    constructor(
      readonly status: number,
      readonly code: string | null,
    ) {
      super(String(code))
    }
  },
  api: { GET: vi.fn(), POST: vi.fn() },
  call: (request: Promise<unknown>) => request,
}))
vi.mock('./sidebar', () => ({ useSidebarStore: () => ({ load: vi.fn() }) }))

const listeners = vi.hoisted(() => [] as Array<(event: unknown) => void>)
vi.mock('@/composables/useMercure', () => ({ mercure: { subscribe: (listener: (event: unknown) => void) => listeners.push(listener), onReopen: vi.fn() } }))

const post = vi.mocked(api.POST) as unknown as ReturnType<typeof vi.fn>

const file = (name: string, type = 'text/plain') => new File(['hello'], name, { type })
const open = (store: ReturnType<typeof useConversationStore>) => {
  store.detail = { id: 5, uuid: 'u5' } as never
  store.state = { ...store.state, conversationId: 5, uuid: 'u5' }
}

describe('conversation store: sending files', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    post.mockReset()
    post.mockResolvedValue(undefined)
    vi.stubGlobal('URL', Object.assign(URL, { createObjectURL: () => 'blob:preview', revokeObjectURL: () => undefined }))
  })

  it('keeps a message without files as JSON', async () => {
    const store = useConversationStore()
    open(store)

    await store.send({ message: 'hi', tier: 'fast', reasoning: null })

    const options = post.mock.calls[0][1]
    expect(options.body).toEqual({ message: 'hi', tier: 'fast', reasoning: null, project_id: null, temporary: false, task_run_id: null })
    expect(options.bodySerializer).toBeUndefined()
  })

  it('names the scheduled run whose result the first message asks about', async () => {
    const store = useConversationStore()
    open(store)

    await store.send({ message: 'why?', tier: null, reasoning: null, taskRunId: 12 })

    expect(post.mock.calls[0][1].body).toMatchObject({ message: 'why?', task_run_id: 12 })
  })

  it('sends a message with files as a multipart form and leaves out the empty fields', async () => {
    const store = useConversationStore()
    open(store)

    await store.send({ message: 'see these', tier: 'fast', reasoning: null, files: [file('a.txt'), file('b.pdf', 'application/pdf')] })

    const form = post.mock.calls[0][1].bodySerializer() as FormData
    expect(form).toBeInstanceOf(FormData)
    expect(form.get('message')).toBe('see these')
    expect(form.get('tier')).toBe('fast')
    expect(form.has('reasoning')).toBe(false)
    expect(form.has('project_id')).toBe(false)
    expect(form.getAll('attachments[]').map((f) => (f as File).name)).toEqual(['a.txt', 'b.pdf'])
  })

  it('shows the files in the optimistic bubble until the server echoes them', async () => {
    const store = useConversationStore()
    open(store)

    const pending = store.send({ message: '', tier: 'fast', reasoning: null, files: [file('chart.png', 'image/png'), file('notes.md')] })

    expect(store.state.messages[0].attachments).toEqual([
      { id: 'o1-0', kind: 'image', url: 'blob:preview', filename: 'chart.png', size: 5 },
      { id: 'o1-1', kind: 'file', url: 'blob:preview', filename: 'notes.md', size: 5 },
    ])
    await pending
  })

  it('drops the optimistic bubble when the server refuses the files', async () => {
    const store = useConversationStore()
    open(store)
    post.mockRejectedValue(new Error('422'))

    await expect(store.send({ message: 'x', tier: 'fast', reasoning: null, files: [file('a.txt')] })).rejects.toThrow('422')

    expect(store.state.messages).toEqual([])
  })

  it('says a conversation is temporary only when it starts one, in JSON and in a form', async () => {
    const created = { id: 9, uuid: 'u9', messages: [], pending_approvals: [], awaiting_reply: true, has_more_messages: false }
    post.mockResolvedValue(created)

    await useConversationStore().send({ message: 'hello', tier: 'fast', reasoning: null, temporary: true })
    expect(post.mock.calls[0][1].body).toMatchObject({ message: 'hello', temporary: true })

    setActivePinia(createPinia())
    await useConversationStore().send({ message: 'hello', tier: 'fast', reasoning: null, temporary: true, files: [file('a.txt')] })
    expect((post.mock.calls[1][1].bodySerializer() as FormData).get('temporary')).toBe('1')

    setActivePinia(createPinia())
    await useConversationStore().send({ message: 'hello', tier: 'fast', reasoning: null, temporary: false })
    expect(post.mock.calls[2][1].body).toMatchObject({ temporary: false })

    const store = useConversationStore()
    open(store)
    await store.send({ message: 'again', tier: 'fast', reasoning: null, temporary: true })
    expect(post.mock.calls[3][1].body).toMatchObject({ temporary: false })
  })

  it('starts a conversation with files through the same form', async () => {
    const store = useConversationStore()
    post.mockResolvedValue({ id: 9, uuid: 'u9', messages: [], pending_approvals: [], awaiting_reply: true, has_more_messages: false })

    const uuid = await store.send({ message: 'hello', tier: 'fast', reasoning: null, projectId: 3, files: [file('a.txt')] })

    expect(uuid).toBe('u9')
    expect(post.mock.calls[0][0]).toBe('/api/web/conversations')
    expect((post.mock.calls[0][1].bodySerializer() as FormData).get('project_id')).toBe('3')
  })
})

describe('conversation store: what changed elsewhere', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    listeners.length = 0
  })

  it('follows the favourite, the project and the title of the open conversation', () => {
    const store = useConversationStore()
    store.detail = { id: 5, uuid: 'u5', title: 'Old', favorite: false, project_id: null, archived: false } as never

    listeners.forEach((listener) => listener({ type: 'conversation_updated', id: 5, uuid: 'u5', title: 'New', favorite: true, project_id: 3, archived: false }))
    expect(store.detail).toMatchObject({ title: 'New', favorite: true, project_id: 3 })

    listeners.forEach((listener) => listener({ type: 'conversation_updated', id: 5, uuid: 'u5', title: 'New', favorite: true, project_id: null }))
    expect(store.detail).toMatchObject({ project_id: null })

    listeners.forEach((listener) => listener({ type: 'conversation_updated', id: 6, uuid: 'u6', title: 'Another', favorite: false }))
    expect(store.detail).toMatchObject({ title: 'New', favorite: true })
  })
})

describe('conversation store: deciding an approval', () => {
  const refusal = (code: string) => new (ApiError as unknown as new (status: number, code: string) => Error)(409, code)
  const pending = (store: ReturnType<typeof useConversationStore>) => {
    open(store)
    store.state = { ...store.state, approvals: [{ id: 7, tool_name: 'web_fetch', tool_label: 'Fetch', arguments_summary: '' }] } as never
  }

  beforeEach(() => {
    setActivePinia(createPinia())
    post.mockReset()
  })

  it('shows the verdict of an approval somebody else already decided', async () => {
    const store = useConversationStore()
    pending(store)
    post.mockRejectedValue(refusal('already_resolved'))

    await store.decide(7, 'approve')

    expect(store.state.approvals[0].decision).toBe('approve')
  })

  it('shows no verdict when the server refused to decide', async () => {
    const store = useConversationStore()
    pending(store)
    post.mockRejectedValue(refusal('read_only'))

    await expect(store.decide(7, 'approve')).rejects.toThrow()

    expect(store.state.approvals[0].decision).toBeUndefined()
  })
})
