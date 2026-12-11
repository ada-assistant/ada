import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import FileAttachment from './FileAttachment.vue'

const render = (file: { filename?: string | null; size?: number | null }) =>
  mount(FileAttachment, { props: { file: { id: 'f', kind: 'file', url: '/api/web/media/f', ...file } }, global: { stubs: { Icon: true } } })

describe('FileAttachment', () => {
  it('links the download with its name and size', () => {
    const w = render({ filename: 'cities.csv', size: 2048 })

    expect(w.attributes('href')).toBe('/api/web/media/f')
    expect(w.attributes('download')).toBe('cities.csv')
    expect(w.text()).toContain('cities.csv')
    expect(w.text()).toContain('2.0 kB')
  })

  it('shows a table icon for a csv and a code icon otherwise', () => {
    expect(render({ filename: 'a.csv' }).findComponent({ name: 'Icon' }).props('name')).toBe('lucide:table')
    expect(render({ filename: 'a.py' }).findComponent({ name: 'Icon' }).props('name')).toBe('lucide:file-code')
  })

  it('shows a document icon for a pdf', () => {
    expect(render({ filename: 'report.PDF' }).findComponent({ name: 'Icon' }).props('name')).toBe('lucide:file-text')
  })

  it('shows a table icon for a workbook and a document icon for a Word file', () => {
    expect(render({ filename: 'budget.xlsx' }).findComponent({ name: 'Icon' }).props('name')).toBe('lucide:table')
    expect(render({ filename: 'letter.docx' }).findComponent({ name: 'Icon' }).props('name')).toBe('lucide:file-text')
  })

  it('falls back to a generic name and hides an unknown size', () => {
    const w = render({})

    expect(w.text()).toContain('file')
    expect(w.text()).not.toContain('kB')
  })
})
