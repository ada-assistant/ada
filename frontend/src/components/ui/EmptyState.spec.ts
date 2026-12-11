import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import EmptyState from './EmptyState.vue'

describe('EmptyState', () => {
  it('is one sentence and an optional action, with no icon disc', () => {
    const w = mount(EmptyState, { props: { icon: 'lucide:inbox', title: 'Nothing yet' }, slots: { action: '<button>Create</button>' } })
    expect(w.text()).toContain('Nothing yet')
    expect(w.find('button').text()).toBe('Create')
    expect(w.find('.rounded-full').exists()).toBe(false)
  })

  it('shows the description only when given', () => {
    expect(mount(EmptyState, { props: { icon: 'lucide:inbox', title: 'a' } }).findAll('p')).toHaveLength(1)
    expect(mount(EmptyState, { props: { icon: 'lucide:inbox', title: 'a', description: 'b' } }).findAll('p')).toHaveLength(2)
  })
})
