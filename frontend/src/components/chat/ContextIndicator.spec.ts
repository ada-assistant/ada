import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import ContextIndicator from './ContextIndicator.vue'
import ContextGauge from './ContextGauge.vue'

describe('ContextIndicator', () => {
  it('shows the gauge as a button that opens the figures', async () => {
    const w = mount(ContextIndicator, { props: { used: 34_000, budget: 100_000 }, attachTo: document.body })
    const button = w.find('button')
    expect(button.attributes('aria-label')).toBe('chat.composer.context')
    expect(w.findComponent(ContextGauge).props()).toEqual({ used: 34_000, budget: 100_000 })
    await button.trigger('click')
    expect(document.body.textContent).toContain('chat.composer.context')
    w.unmount()
  })
})
