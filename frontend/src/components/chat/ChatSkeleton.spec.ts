import { mount } from '@vue/test-utils'
import { createPinia } from 'pinia'
import { describe, expect, it } from 'vitest'
import ChatSkeleton from './ChatSkeleton.vue'

describe('ChatSkeleton', () => {
  it('keeps the static parts of the thread real: the Ada signature, the composer chrome and the disclaimer', () => {
    const w = mount(ChatSkeleton, { global: { plugins: [createPinia()], stubs: { Icon: true } } })
    expect(w.findAll('.ada-logo__mark')).toHaveLength(3)
    expect(w.text()).toContain('Ada')
    expect(w.text()).toContain('chat.composer.disclaimer')
    expect(w.find('textarea').attributes('placeholder')).toBe('chat.composer.placeholder_reply')
    expect(w.find('textarea').attributes('disabled')).toBeDefined()
    expect(w.find('[data-skeleton-signature]').exists()).toBe(true)
  })
})
