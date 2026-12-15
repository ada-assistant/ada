import { mount } from '@vue/test-utils'
import { createPinia } from 'pinia'
import { describe, expect, it } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import ConversationItem from './ConversationItem.vue'

const conversation = { id: 1, uuid: 'u1', title: 'Trip plan', title_pending: false, favorite: false, unread: false, scheduled: false }

function render(props: Record<string, unknown> = {}) {
  const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/chat/:uuid', name: 'chat', component: { template: '<i />' } }] })
  return mount(ConversationItem, { props: { conversation, ...props } as never, global: { plugins: [createPinia(), router], stubs: { Icon: true, ConversationMenu: true } } })
}

describe('ConversationItem', () => {
  it('is not responding by default, and a classic conversation carries a chat bubble', () => {
    const w = render()
    expect(w.find('a').text()).toContain('Trip plan')
    expect(w.find('.sr-only').exists()).toBe(false)
    expect(w.find('icon-stub[name="lucide:sparkles"]').exists()).toBe(false)
    expect(w.find('icon-stub[name="lucide:message-circle"]').exists()).toBe(true)
  })

  it.each([
    [{ scheduled: true }, 'lucide:calendar-clock', 'sidebar.conversation.scheduled_label'],
    [{ surface: 'cli' }, 'lucide:terminal', 'sidebar.conversation.device_label'],
    [{ surface: 'direct' }, 'lucide:messages-square', 'sidebar.conversation.messaging_label'],
    [{ surface: 'shared' }, 'lucide:messages-square', 'sidebar.conversation.messaging_label'],
  ])('tells %o apart by its icon, announced to screen readers', (flags, icon, label) => {
    const w = render({ conversation: { ...conversation, ...flags } })
    expect(w.find(`icon-stub[name="${icon}"]`).exists()).toBe(true)
    expect(w.find('icon-stub[name="lucide:message-circle"]').exists()).toBe(false)
    expect(w.find('.sr-only').text()).toBe(label)
  })

  it('pulses a sparkles icon, announced to screen readers, while responding', () => {
    const w = render({ responding: true })
    const icon = w.find('icon-stub[name="lucide:sparkles"]')
    expect(icon.exists()).toBe(true)
    expect(icon.classes()).toContain('animate-pulse')
    expect(w.find('.sr-only').text()).toBe('sidebar.conversation.responding')
    expect(w.findAll('icon-stub')).toHaveLength(1)
  })

  it('shows the unread dot', () => {
    expect(render({ conversation: { ...conversation, unread: true } }).find('.unread-dot').exists()).toBe(true)
  })
})
