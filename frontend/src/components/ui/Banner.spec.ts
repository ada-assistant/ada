import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import Banner from './Banner.vue'

describe('Banner', () => {
  it('renders its message as a status with the neutral tone by default', () => {
    const w = mount(Banner, { slots: { default: 'Heads up' } })
    expect(w.attributes('role')).toBe('status')
    expect(w.text()).toBe('Heads up')
    expect(w.classes()).toContain('bg-fill')
  })

  it('switches tone and lets the caller class win', () => {
    const w = mount(Banner, { props: { tone: 'danger' }, attrs: { class: 'rounded-xl' } })
    expect(w.classes()).toEqual(expect.arrayContaining(['bg-danger-soft', 'rounded-xl']))
    expect(w.classes()).not.toContain('rounded-lg')
  })

  it('renders an action only when one is given', () => {
    expect(mount(Banner).find('button').exists()).toBe(false)
    expect(mount(Banner, { slots: { action: '<button>Retry</button>' } }).find('button').text()).toBe('Retry')
  })

  it('lets a long message and its action wrap instead of crushing the text', () => {
    const w = mount(Banner, { slots: { default: 'Message', action: '<button>Go</button>' } })
    expect(w.classes()).toContain('flex-wrap')
    expect(w.find('button').element.parentElement?.classList.contains('shrink-0')).toBe(false)
  })
})
