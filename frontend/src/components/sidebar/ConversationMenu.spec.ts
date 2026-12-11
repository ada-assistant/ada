import { mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import ConversationMenu from './ConversationMenu.vue'

const slots = { template: '<div><slot /></div>' }

function render(conversation: Record<string, unknown>) {
  const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/', name: 'new', component: { template: '<i />' } }] })
  return mount(ConversationMenu, {
    props: { conversation: { id: 1, uuid: 'u-1', favorite: false, scheduled: false, ...conversation }, triggerClass: '', flyoutPrefix: 'test' },
    global: { plugins: [router], stubs: { Menu: slots, MenuItem: slots, MenuTrigger: true, MenuSeparator: true, MenuFlyout: true, MenuFlyoutTrigger: true, Icon: true } },
  })
}

describe('ConversationMenu', () => {
  beforeEach(() => setActivePinia(createPinia()))

  it('offers to archive a chat and a scheduled channel', () => {
    expect(render({}).find('[data-archive]').exists()).toBe(true)
    expect(render({ scheduled: true }).find('[data-archive]').exists()).toBe(true)
  })

  it('leaves a temporary conversation with nothing but its deletion', () => {
    const w = render({ temporary: true })

    expect(w.find('[data-archive]').exists()).toBe(false)
    expect(w.text()).toBe('sidebar.conversation.delete')
  })
})
