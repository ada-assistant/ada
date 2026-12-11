import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import PrivacyBadge from './PrivacyBadge.vue'

describe('PrivacyBadge', () => {
  it('is a static badge by default, with a label for either level', () => {
    const pub = mount(PrivacyBadge, { props: { level: 'public' } })
    const priv = mount(PrivacyBadge, { props: { level: 'private' } })
    expect(pub.element.tagName).toBe('SPAN')
    expect(pub.text()).not.toBe('')
    expect(priv.text()).not.toBe(pub.text())
  })

  it('tints only the private level', () => {
    expect(mount(PrivacyBadge, { props: { level: 'private' } }).classes()).toContain('bg-warning-soft')
    expect(mount(PrivacyBadge, { props: { level: 'public' } }).classes()).not.toContain('bg-warning-soft')
  })

  it('becomes a button that emits toggle, named for what it does', async () => {
    const w = mount(PrivacyBadge, { props: { level: 'private', toggle: true, toggleLabel: 'Make public' } })
    expect(w.element.tagName).toBe('BUTTON')
    expect(w.attributes('aria-label')).toBe('Make public')
    await w.trigger('click')
    expect(w.emitted('toggle')).toHaveLength(1)
  })

  it('accepts a custom label', () => {
    expect(mount(PrivacyBadge, { props: { level: 'public', label: 'Shared' } }).text()).toBe('Shared')
  })
})
