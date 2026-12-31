import { mount } from '@vue/test-utils'
import { nextTick } from 'vue'
import { afterEach, describe, expect, it, vi } from 'vitest'
import ToolApproval from './ToolApproval.vue'

const approval = { id: 4, tool_name: 'shell_run', tool_label: 'Run a command', arguments_summary: 'ls' }
const render = (over: Record<string, unknown> = {}) => mount(ToolApproval, { props: { approval: { ...approval, ...over } }, global: { stubs: { Icon: true } } })

describe('ToolApproval', () => {
  const button = (w: ReturnType<typeof render>, label: string) => w.findAll('button').find((b) => b.text().includes(label))!

  it('offers three decisions, and remembers the choice only through its own button', async () => {
    const w = render()
    expect(w.text()).toContain('tool_approval.title')
    expect(w.find('input[type="checkbox"]').exists()).toBe(false)
    await button(w, 'tool_approval.approve').trigger('click')
    expect(w.emitted('decide')![0]).toEqual(['approve', false])
    expect(w.findAll('button').every((b) => b.attributes('disabled') !== undefined)).toBe(true)
  })

  it('shows what a terminal waits for without any way to decide it', () => {
    const w = mount(ToolApproval, { props: { approval, terminal: true }, global: { stubs: { Icon: true } } })
    expect(w.text()).toContain('Run a command')
    expect(w.text()).toContain('tool_approval.terminal_only')
    expect(w.findAll('button')).toHaveLength(0)
  })

  it('approves and remembers in one click', async () => {
    const w = render()
    await button(w, 'tool_approval.remember').trigger('click')
    expect(w.emitted('decide')![0]).toEqual(['approve', true])
  })

  it('never remembers a denial', async () => {
    const w = render()
    await button(w, 'tool_approval.deny').trigger('click')
    expect(w.emitted('decide')![0]).toEqual(['deny', false])
  })

  describe('folded details', () => {
    const size = (scroll: number, client: number) => {
      // happy-dom declares these on different prototypes, and measures nothing
      for (const [name, value] of [['scrollHeight', scroll], ['clientHeight', client]] as const) {
        let owner: object | null = document.createElement('div')
        while (owner && !Object.getOwnPropertyDescriptor(owner, name)) owner = Object.getPrototypeOf(owner)
        vi.spyOn(owner as HTMLElement, name, 'get').mockReturnValue(value)
      }
    }
    afterEach(() => vi.restoreAllMocks())

    it('folds a long detail behind a toggle', async () => {
      size(400, 160)
      const w = render()
      await nextTick()
      const toggle = button(w, 'tool_approval.show_more')
      expect(toggle.attributes('aria-expanded')).toBe('false')
      expect(w.find(`#${toggle.attributes('aria-controls')}`).classes()).toContain('max-h-40')
      await toggle.trigger('click')
      expect(toggle.attributes('aria-expanded')).toBe('true')
      expect(toggle.text()).toContain('tool_approval.show_less')
      expect(w.find(`#${toggle.attributes('aria-controls')}`).classes()).not.toContain('max-h-40')
    })

    it('shows no toggle when the detail fits', async () => {
      size(100, 100)
      const w = render()
      await nextTick()
      expect(w.findAll('button').map((b) => b.text())).toEqual(['tool_approval.approve', 'tool_approval.remember', 'tool_approval.deny'])
    })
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
