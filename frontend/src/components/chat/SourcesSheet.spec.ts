import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import SourcesSheet from './SourcesSheet.vue'

const source = (index: number, reference = `https://s${index}.test/page`) => ({ name: `Title ${index}`, reference, snippet: '', index, host: `s${index}.test` })

const render = (props: Record<string, unknown> = {}) =>
  mount(SourcesSheet, { props: { open: true, sources: [source(1), source(2)], highlight: [], ...props }, attachTo: document.body })

describe('SourcesSheet', () => {
  it('lists each source with its title and domain, as a link that opens a new tab', () => {
    const w = render()
    const rows = w.findAll('li')
    expect(rows).toHaveLength(2)
    expect(rows[0].text()).toContain('Title 1')
    expect(rows[0].text()).toContain('s1.test')
    expect(rows[0].find('a').attributes()).toMatchObject({ href: 'https://s1.test/page', target: '_blank', rel: 'noopener noreferrer' })
    w.unmount()
  })

  it('shows a source with an unsafe address without making it a link', () => {
    const w = render({ sources: [source(1, 'javascript:alert(1)')] })
    expect(w.find('li a').exists()).toBe(false)
    expect(w.find('li').text()).toContain('Title 1')
    w.unmount()
  })

  it('flags the sources a chip stood for', async () => {
    const w = render({ open: false, highlight: [2] })
    await w.setProps({ open: true })
    await w.vm.$nextTick()
    await w.vm.$nextTick()
    const rows = w.findAll('li')
    expect(rows[0].classes()).not.toContain('bg-fill')
    expect(rows[1].classes()).toContain('bg-fill')
    w.unmount()
  })

  it('asks to close with the sheet', async () => {
    const w = render()
    await w.find('.sheet-close').trigger('click')
    expect(w.emitted('update:open')?.[0]).toEqual([false])
    w.unmount()
  })
})
