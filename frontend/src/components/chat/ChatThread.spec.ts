import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { handleShortcut } from '@/composables/useShortcuts'
import { emptyState, reduce } from '@/lib/conversationReducer'
import { useConversationStore } from '@/stores/conversation'
import type { ConversationDetail } from '@/stores/conversation'
import { useTiersStore } from '@/stores/tiers'
import ChatThread from './ChatThread.vue'

const push = vi.fn()
const replace = vi.fn()
let routeQuery: Record<string, string> = {}
let routeName = 'chat'
vi.mock('vue-router', () => ({ useRoute: () => ({ hash: '', name: routeName, query: routeQuery }), useRouter: () => ({ push, replace }), RouterLink: { template: '<a><slot /></a>' } }))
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
    routeQuery = {}
    replace.mockClear()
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

  it('keeps both scheduled-task actions on one row, with the explanation for wide screens only', () => {
    const w = mountThread({ read_only: true, surface: 'web', scheduled_task: { id: 7, title: 'Veille', schedule_label: 'Weekly' } } as Partial<ConversationDetail>)
    const actions = w.find('[data-scheduled-ask]').element.parentElement

    expect(actions?.querySelectorAll('button-stub')).toHaveLength(2)
    expect(actions?.classList.contains('flex-wrap')).toBe(false)
    expect(w.find('p.hidden.sm\\:block').text()).toContain('chat.scheduled.footer')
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

  it('says so when the instance has no model yet, and only then', () => {
    const tiers = useTiersStore()
    expect(mountThread({}).text()).not.toContain('chat.unconfigured.banner')

    // an empty list that was really read, not one still loading
    tiers.loaded = true
    expect(mountThread({}).text()).toContain('chat.unconfigured.banner')

    tiers.tiers = [{ name: 'fast' }] as never
    expect(mountThread({}).text()).not.toContain('chat.unconfigured.banner')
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

  describe('artifact panel', () => {
    const ID = '019b2f6e-1d2c-7abc-8def-0123456789ab'
    const stubs = { MessageList: true, Composer: true, Icon: true, Button: true, ArtifactPanel: { name: 'ArtifactPanel', props: ['id', 'revision', 'expandable', 'expanded'], emits: ['expand'], template: '<div />' } }
    const wide = (matches: boolean) => vi.stubGlobal('matchMedia', () => ({ matches, addEventListener: () => undefined, removeEventListener: () => undefined }))
    const wrote = (version: number) => ({
      type: 'assistant_steps' as const,
      conversation_id: 1,
      stream_id: 's2',
      steps: [{ tool: 'artifact_create', label: 'Creating', icon: 'lucide:panel-right', started_at: 'a', artifact: { id: ID, version, type: 'document', title: 'Plan' } }],
    })

    function threadWriting(version: number | null) {
      const store = useConversationStore()
      store.set(detail({}))
      let state = reduce({ ...emptyState(), conversationId: 1 }, { type: 'assistant_start', conversation_id: 1, stream_id: 's2', content: '' })
      if (version) state = reduce(state, wrote(version))
      store.state = state
      return { store, w: mount(ChatThread, { global: { stubs } }) }
    }

    it('shows the artifact the URL names, at the newest version the thread knows', async () => {
      wide(true)
      routeQuery = { artifact: ID }
      const { w } = threadWriting(3)
      await flushPromises()

      expect(w.find('.artifact-dock').exists()).toBe(true)
      expect(w.findComponent({ name: 'ArtifactPanel' }).props()).toMatchObject({ id: ID, revision: 3 })

      w.unmount()
      vi.unstubAllGlobals()
    })

    it('lets the docked panel take the whole window and gives the row back', async () => {
      wide(true)
      routeQuery = { artifact: ID }
      const { w } = threadWriting(1)
      await flushPromises()
      const panel = w.findComponent({ name: 'ArtifactPanel' })

      expect(panel.props()).toMatchObject({ expandable: true, expanded: false })
      expect(w.find('.artifact-dock').attributes('style')).toContain('width: 50%')
      expect(w.find('.artifact-dock__handle').exists()).toBe(true)

      panel.vm.$emit('expand', true)
      await flushPromises()
      expect(w.find('.artifact-dock').classes()).toContain('artifact-dock--expanded')
      expect(w.find('.artifact-dock').attributes('style')).toBeUndefined()
      expect(w.find('.artifact-dock__handle').exists()).toBe(false)

      panel.vm.$emit('expand', false)
      await flushPromises()
      expect(w.find('.artifact-dock').classes()).not.toContain('artifact-dock--expanded')

      w.unmount()
      vi.unstubAllGlobals()
    })

    it('has no panel when the URL names none', () => {
      wide(true)
      const { w } = threadWriting(1)

      expect(w.find('.artifact-dock').exists()).toBe(false)

      w.unmount()
      vi.unstubAllGlobals()
    })

    it('opens what the running turn writes where there is room beside the thread', async () => {
      wide(true)
      const { store, w } = threadWriting(null)

      store.state = reduce(store.state, wrote(1))
      await flushPromises()

      expect(replace).toHaveBeenCalledWith({ query: { artifact: ID } })

      w.unmount()
      vi.unstubAllGlobals()
    })

    it('leaves a phone with the card: nothing covers the conversation by itself', async () => {
      wide(false)
      const { store, w } = threadWriting(null)

      store.state = reduce(store.state, wrote(1))
      await flushPromises()

      expect(replace).not.toHaveBeenCalled()

      w.unmount()
      vi.unstubAllGlobals()
    })
  })
})
