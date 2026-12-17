import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { handleShortcut } from '@/composables/useShortcuts'
import { emptyState, reduce } from '@/lib/conversationReducer'
import { useConversationStore } from '@/stores/conversation'
import type { ConversationDetail } from '@/stores/conversation'
import ChatThread from './ChatThread.vue'

const push = vi.fn()
let routeName = 'chat'
vi.mock('vue-router', () => ({ useRoute: () => ({ hash: '', name: routeName }), useRouter: () => ({ push }), RouterLink: { template: '<a><slot /></a>' } }))
const confirmed = vi.fn()
vi.mock('@/composables/useConfirm', () => ({ confirm: () => confirmed() }))
const sidebar: { remove: (uuid: string) => Promise<void> } = { remove: vi.fn() }
vi.mock('@/stores/sidebar', () => ({ useSidebarStore: () => sidebar }))
vi.mock('@/composables/useTrans', () => ({ useTrans: () => ({ t: (key: string, params?: Record<string, string>) => (params ? `${key} ${JSON.stringify(params)}` : key) }) }))

const detail = (extra: Partial<ConversationDetail>): ConversationDetail =>
  ({
    id: 1,
    uuid: 'u-1',
    title: 'List the files',
    read_only: false,
    scheduled: false,
    surface: 'web',
    messages: [],
    has_more_messages: false,
    pending_approvals: [],
    awaiting_reply: false,
    withheld_private_fact_count: 0,
    ...extra,
  }) as ConversationDetail

function mountThread(extra: Partial<ConversationDetail>) {
  const store = useConversationStore()
  store.set(detail(extra))
  store.state = reduce({ ...emptyState(), conversationId: 1 }, { type: 'assistant_final', conversation_id: 1, stream_id: 's1', content: 'Here are the files.' })
  return mount(ChatThread, { global: { stubs: { MessageList: true, Composer: true, Icon: true, Button: true } } })
}

describe('ChatThread', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    routeName = 'chat'
  })

  it('explains a temporary conversation on its own welcome page, and sends the first message as one', async () => {
    routeName = 'temporary'
    const store = useConversationStore()
    store.reset()
    const send = vi.spyOn(store, 'send').mockResolvedValue('u-2')
    const w = mount(ChatThread, { global: { stubs: { MessageList: true, Composer: true, Icon: true, Button: true } } })

    expect(w.text()).toContain('chat.temporary.title')
    expect(w.text()).toContain('chat.temporary.intro')
    w.findComponent({ name: 'Composer' }).vm.$emit('send', { message: 'hi', files: [] })
    await flushPromises()

    expect(send).toHaveBeenCalledWith(expect.objectContaining({ temporary: true }))
    expect(w.emitted('created')).toEqual([['u-2']])
  })

  it('welcomes an ordinary new conversation with the greeting only', () => {
    const store = useConversationStore()
    store.reset()
    const w = mount(ChatThread, { global: { stubs: { MessageList: true, Composer: true, Icon: true, Button: true } } })

    expect(w.text()).not.toContain('chat.temporary.title')
  })

  it.each(['direct', 'shared'])('says a %s messaging conversation continues in its app and shows no composer', (surface) => {
    const w = mountThread({ read_only: true, surface })

    expect(w.text()).toContain('chat.messaging.footer')
    expect(w.findComponent({ name: 'Composer' }).exists()).toBe(false)
  })

  it('says a terminal conversation is read-only here and shows no composer', () => {
    const w = mountThread({ read_only: true, surface: 'cli' })

    expect(w.text()).toContain('chat.cli.footer')
    expect(w.findComponent({ name: 'Composer' }).exists()).toBe(false)
  })

  it('says a temporary conversation is one and deletes it on request', async () => {
    const remove = vi.fn().mockResolvedValue(undefined)
    confirmed.mockResolvedValue(true)
    sidebar.remove = remove
    const w = mountThread({ temporary: true })

    expect(w.text()).toContain('chat.temporary.banner')
    await w.findComponent({ name: 'Banner' }).findComponent({ name: 'Button' }).trigger('click')
    await flushPromises()

    expect(remove).toHaveBeenCalledWith('u-1')
    expect(push).toHaveBeenCalledWith({ name: 'new' })
  })

  it('shows no temporary notice on an ordinary conversation', () => {
    expect(mountThread({}).text()).not.toContain('chat.temporary.banner')
  })

  it('keeps the composer on a web conversation', () => {
    const w = mountThread({})

    expect(w.text()).not.toContain('chat.cli.footer')
    expect(w.findComponent({ name: 'Composer' }).exists()).toBe(true)
  })

  it('stops the answer on Escape, only while one is being generated', () => {
    const w = mountThread({})
    const store = useConversationStore()
    const stop = vi.spyOn(store, 'stop').mockResolvedValue()
    const escape = () => handleShortcut(new KeyboardEvent('keydown', { key: 'Escape', cancelable: true }))

    expect(escape()).toBe(false)
    store.state = { ...store.state, busy: true }
    expect(escape()).toBe(true)

    expect(stop).toHaveBeenCalledOnce()
    w.unmount()
  })

  it('copies the last answer', () => {
    const writeText = vi.fn().mockResolvedValue(undefined)
    vi.stubGlobal('navigator', { clipboard: { writeText } })
    const w = mountThread({})
    const copy = () => handleShortcut(new KeyboardEvent('keydown', { key: 'c', metaKey: true, shiftKey: true, cancelable: true }))

    expect(copy()).toBe(true)
    expect(writeText).toHaveBeenCalledWith('Here are the files.')

    w.unmount()
    vi.unstubAllGlobals()
  })
})
