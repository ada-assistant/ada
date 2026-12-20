import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import RunStatusBadge from './RunStatusBadge.vue'

const label = (status: string | null | undefined) => mount(RunStatusBadge, { props: { status } }).text()

describe('RunStatusBadge', () => {
  it('says never run for an empty status or "never"', () => {
    const never = label(null)
    expect(never).not.toBe('')
    expect(label(undefined)).toBe(never)
    expect(label('never')).toBe(never)
  })

  it('tells success, failure and a run in progress apart', () => {
    const labels = new Set([label('success'), label('failure'), label('running'), label(null)])
    expect(labels.size).toBe(4)
  })

  it('a silent run says there was nothing to report, in a neutral badge', () => {
    const badge = mount(RunStatusBadge, { props: { status: 'silent' } })
    expect(badge.text()).toContain('scheduled_task.status.silent')
    expect(label('silent')).not.toBe(label('success'))
    expect(label('silent')).not.toBe(label('running'))
    expect(badge.find('.animate-pulse').exists()).toBe(false)
  })

  it('pulses while running and treats any unknown status as running', () => {
    expect(mount(RunStatusBadge, { props: { status: 'running' } }).find('.animate-pulse').exists()).toBe(true)
    expect(label('queued')).toBe(label('running'))
  })

  it('shows an icon for a final outcome', () => {
    expect(mount(RunStatusBadge, { props: { status: 'success' } }).find('svg, span.inline-block').exists()).toBe(true)
  })
})
