import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import ToolApproval from './ToolApproval.vue'

const approval = { id: 4, tool_name: 'shell_run', tool_label: 'Run a command', arguments_summary: 'ls' }
const render = (over: Record<string, unknown> = {}) => mount(ToolApproval, { props: { approval: { ...approval, ...over } }, global: { stubs: { Icon: true } } })

describe('ToolApproval', () => {
  it('asks, and remembers the choice only when approving', async () => {
    const w = render()
    expect(w.text()).toContain('tool_approval.title')
    await w.find('input[type="checkbox"]').setValue(true)
    await w.findAll('button')[0].trigger('click')
    expect(w.emitted('decide')![0]).toEqual(['approve', true])
  })

  it('never remembers a denial', async () => {
    const w = render()
    await w.find('input[type="checkbox"]').setValue(true)
    await w.findAll('button')[1].trigger('click')
    expect(w.emitted('decide')![0]).toEqual(['deny', false])
  })

  it.each([
    ['approve', 'tool_approval.approved'],
    ['deny', 'tool_approval.denied'],
  ])('folds a decided approval (%s) into one line', (decision, label) => {
    const w = render({ decision })
    expect(w.find('button').exists()).toBe(false)
    expect(w.text()).toContain(label)
  })

  it('names the tool by its label and its technical name', () => {
    const w = render()
    expect(w.text()).toContain('Run a command')
    expect(w.find('code').text()).toBe('shell_run')
  })

  it('lays a JSON object out as key / value lines, and keeps any other summary verbatim', () => {
    const rows = render({ arguments_summary: '{"command":"ls -la","depth":2}' })
    expect(rows.findAll('dt').map((n) => n.text())).toEqual(['command', 'depth'])
    expect(rows.findAll('dd').map((n) => n.text())).toEqual(['ls -la', '2'])
    expect(rows.find('pre').exists()).toBe(false)

    const plain = render({ arguments_summary: 'ls -la' })
    expect(plain.find('dl').exists()).toBe(false)
    expect(plain.find('pre').text()).toBe('ls -la')
  })

  it('reads the whole arguments rather than a summary cut mid-JSON', () => {
    const w = render({ arguments_summary: '{"command":"ls -la","pa…', arguments: { command: 'ls -la', path: '/srv' } })
    expect(w.findAll('dt').map((dt) => dt.text())).toEqual(['command', 'path'])
    expect(w.find('pre').exists()).toBe(false)
  })
})
