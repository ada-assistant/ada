import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import ContextGauge from './ContextGauge.vue'

const gauge = (used: number, budget = 100_000) => mount(ContextGauge, { props: { used, budget } })

describe('ContextGauge', () => {
  it('is a quiet ring while there is room, described for a screen reader', () => {
    const w = gauge(34_000)
    expect(w.attributes('aria-label')).toBe('chat.composer.context')
    expect(w.text()).toBe('')
    expect(w.classes()).toContain('text-ink-secondary')
    expect(Number(w.findAll('circle')[1].attributes('stroke-dashoffset'))).toBeCloseTo(2 * Math.PI * 6 * 0.66)
  })

  it('prints the figure and warns from 80%, then turns red when full', () => {
    expect(gauge(85_000).text()).toBe('85%')
    expect(gauge(85_000).classes()).toContain('text-warning-ink')
    const over = gauge(120_000)
    expect(over.classes()).toContain('text-danger-ink')
    expect(over.findAll('circle')[1].attributes('stroke-dashoffset')).toBe('0')
  })
})
