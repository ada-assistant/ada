import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import TraceCollapsible from './TraceCollapsible.vue'
import TraceLine from './TraceLine.vue'

const stubs = { Icon: true }

describe('TraceLine', () => {
  it('shimmers its title only while running', () => {
    const line = (status?: 'running' | 'error' | 'pending') => mount(TraceLine, { props: { status }, slots: { default: 'Searching' }, global: { stubs } })
    expect(line('running').find('.shimmer').text()).toBe('Searching')
    expect(line().find('.shimmer').exists()).toBe(false)
    expect(line('error').classes()).toContain('text-danger-ink')
    expect(line('pending').classes()).toContain('opacity-60')
  })

  it('shows its icon and description when given', () => {
    const w = mount(TraceLine, { props: { icon: 'lucide:globe', description: '12s', spin: true }, slots: { default: 'Ran' }, global: { stubs } })
    expect(w.find('icon-stub').attributes('name')).toBe('lucide:globe')
    expect(w.find('icon-stub').classes()).toContain('animate-spin')
    expect(w.text()).toContain('12s')
  })
})

describe('TraceCollapsible', () => {
  const fold = (props: { open: boolean; collapsible?: boolean }) => mount(TraceCollapsible, { props, slots: { trigger: '<span>Title</span>', default: '<p>Body</p>' }, global: { stubs } })

  it('renders its content only when open and asks to toggle on click', async () => {
    const w = fold({ open: false })
    expect(w.find('p').exists()).toBe(false)
    expect(w.find('button').attributes('aria-expanded')).toBe('false')
    await w.find('button').trigger('click')
    expect(w.emitted('update:open')).toEqual([[true]])

    await w.setProps({ open: true })
    expect(w.find('p').text()).toBe('Body')
    expect(w.find('button').attributes('aria-expanded')).toBe('true')
  })

  it('is a bare line with nothing to unfold when not collapsible', () => {
    const w = fold({ open: true, collapsible: false })
    expect(w.find('button').exists()).toBe(false)
    expect(w.find('p').exists()).toBe(false)
    expect(w.text()).toBe('Title')
  })
})
