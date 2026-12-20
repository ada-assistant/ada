import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import Icon from './Icon.vue'

describe('Icon', () => {
  it.each(['lucide:loader', 'lucide:loader-circle'])('spins %s', (name) => {
    expect(mount(Icon, { props: { name } }).classes()).toContain('animate-spin')
  })

  it.each(['lucide:play', 'lucide:loader-pinwheel'])('leaves %s still', (name) => {
    expect(mount(Icon, { props: { name } }).classes()).not.toContain('animate-spin')
  })
})
