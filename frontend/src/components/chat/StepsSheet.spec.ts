import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import StepsSheet from './StepsSheet.vue'

const step = (over: Record<string, unknown> = {}) => ({ tool: 'web_search', label: 'Searching', icon: 'lucide:globe', detail: 'trains', started_at: 'a', ended_at: 'b', ok: true, ...over })

const render = (props: Record<string, unknown> = {}) =>
  mount(StepsSheet, { props: { open: true, steps: [step(), step()], streaming: false, ...props }, global: { stubs: { Icon: true } }, attachTo: document.body })

describe('StepsSheet', () => {
  it('lists the steps under its title', () => {
    const w = render()
    expect(w.find('h2').text()).toBe('chat.steps.title')
    expect(w.findAll('li')).toHaveLength(2)
    w.unmount()
  })

  it('draws nothing until it is opened, and keeps the list while it closes', async () => {
    const w = render({ open: false })
    expect(w.find('ol').exists()).toBe(false)
    await w.setProps({ open: true })
    await w.setProps({ open: false })
    expect(w.findAll('li')).toHaveLength(2)
    w.unmount()
  })

  it('follows the steps of a turn that is running', async () => {
    const w = render({ streaming: true, steps: [step()] })
    await w.setProps({ steps: [step(), step({ label: 'Thinking', ended_at: null })] })
    expect(w.findAll('li')).toHaveLength(2)
    expect(w.find('[data-status="running"]').text()).toContain('Thinking')
    w.unmount()
  })

  it('asks to close with the sheet', async () => {
    const w = render()
    await w.find('.sheet-close').trigger('click')
    expect(w.emitted('update:open')?.[0]).toEqual([false])
    w.unmount()
  })
})
