import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import type { ConnectorTool } from '@/lib/connectors'
import ToolPermissions from './ToolPermissions.vue'

const tool = (name: string, read_only: boolean, permission: ConnectorTool['permission'] = 'allow'): ConnectorTool => ({ name, title: null, description: null, read_only, permission })
const tools = [tool('search', true), tool('get', true), tool('add', false, 'ask_user')]
const render = (list = tools) => mount(ToolPermissions, { props: { tools: list }, global: { stubs: { Icon: true } } })

describe('ToolPermissions', () => {
  it('lists read-only tools and writing tools apart, each with its count', () => {
    const w = render()
    const sections = w.findAll('section')
    expect(sections).toHaveLength(2)
    expect(sections[0].text()).toContain('connector.permissions.read_only')
    expect(sections[0].findAll('li')).toHaveLength(2)
    expect(sections[1].findAll('li')).toHaveLength(1)
  })

  it('leaves out a group with no tool', () => {
    expect(render([tool('search', true)]).findAll('section')).toHaveLength(1)
  })

  it('marks the permission a tool has, and only that one', () => {
    const row = render().findAll('li')[2]
    expect(row.findAll('[role="radio"]').map((radio) => radio.attributes('aria-checked'))).toEqual(['false', 'true', 'false'])
  })

  it('reports a change for one tool', async () => {
    const w = render()
    await w.findAll('li')[2].findAll('[role="radio"]')[2].trigger('click')
    expect(w.emitted('change')![0]).toEqual([{ tools: { add: 'deny' } }])
  })

  it('says nothing when the permission picked is the current one', async () => {
    const w = render()
    await w.findAll('li')[0].findAll('[role="radio"]')[0].trigger('click')
    expect(w.emitted('change')).toBeUndefined()
  })

  it('applies a group choice to every tool of the group and to the default of that group', async () => {
    const w = render()
    await w.findAll('select')[0].setValue('deny')
    expect(w.emitted('change')![0]).toEqual([{ tools: { search: 'deny', get: 'deny' }, readOnlyDefault: 'deny' }])

    await w.findAll('select')[1].setValue('allow')
    expect(w.emitted('change')![1]).toEqual([{ tools: { add: 'allow' }, writeDefault: 'allow' }])
  })

  it('offers a placeholder for a group whose tools disagree', () => {
    const w = render([tool('a', true, 'allow'), tool('b', true, 'deny')])
    expect((w.find('select').element as HTMLSelectElement).value).toBe('mixed')
    expect(w.find('option[value="mixed"]').attributes('disabled')).toBeDefined()
  })

  it('folds a group away without forgetting its tools', async () => {
    const w = render()
    const toggle = w.findAll('section')[0].find('button[aria-expanded]')
    await toggle.trigger('click')
    expect(toggle.attributes('aria-expanded')).toBe('false')
    expect(w.findAll('section')[0].find('ul').attributes('style')).toContain('display: none')
  })
})
