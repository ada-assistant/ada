import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import SourceStack from './SourceStack.vue'

const source = (host: string, index?: number) => ({ name: 'n', reference: `https://${host}/p`, snippet: '', index, host })

describe('SourceStack', () => {
  const marks = (w: ReturnType<typeof mount>) => w.findAll('span[class*="rounded-full"]').map((p) => p.text())

  it('shows at most three marks, one per site', () => {
    const w = mount(SourceStack, { props: { sources: [source('huggingface.co', 1), source('www.huggingface.co', 2), source('github.com', 3), source('dev.to', 4), source('lemonde.fr', 5)] } })
    expect(marks(w)).toEqual(['H', 'G', 'D'])
  })

  it('counts every source, not only the marks', () => {
    const w = mount(SourceStack, { props: { sources: [source('a.test', 1), source('a.test', 2)] } })
    expect(w.text()).toContain('chat.assistant.sources_count')
    expect(marks(w)).toEqual(['A'])
  })

  it('opens the sources on click', async () => {
    const w = mount(SourceStack, { props: { sources: [source('a.test', 1)] } })
    await w.find('button').trigger('click')
    expect(w.emitted('open')).toHaveLength(1)
  })
})
