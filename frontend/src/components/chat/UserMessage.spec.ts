import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import { type ChatMessage, fromResource } from '@/lib/conversationReducer'
import UserMessage from './UserMessage.vue'

const message = (over: Partial<ChatMessage> = {}): ChatMessage => ({
  ...fromResource({ id: 1, role: 'user', content: 'Look', error: false, has_reasoning: false, created_at: '2026-10-15T10:00:00+00:00', sources: [] } as never),
  ...over,
})
const render = (m: ChatMessage) => mount(UserMessage, { props: { message: m, editable: false }, global: { stubs: { Icon: true } } })

describe('UserMessage author', () => {
  it('names who wrote a message of a conversation several people write in', () => {
    expect(render(message({ authorName: 'Léa Martin' })).find('[data-author]').text()).toBe('Léa Martin')
  })

  it('shows no name on a message of the owner alone', () => {
    expect(render(message()).find('[data-author]').exists()).toBe(false)
  })
})

describe('UserMessage attachments', () => {
  it('shows the files the user attached, an image as a picture and a document as a download', () => {
    const w = render(
      message({
        attachments: [
          { id: 'i', kind: 'image', url: '/api/web/attachments/i', filename: 'chart.png', size: 10 },
          { id: 'f', kind: 'file', url: '/api/web/attachments/f', filename: 'report.pdf', size: 2048 },
        ],
      }),
    )

    expect(w.find('img').attributes('src')).toBe('/api/web/attachments/i')
    expect(w.find('img').attributes('alt')).toBe('chart.png')
    expect(w.find('a[download]').attributes('href')).toBe('/api/web/attachments/f')
    expect(w.text()).toContain('report.pdf')
  })

  it('shows no gallery when nothing is attached', () => {
    expect(render(message()).find('img').exists()).toBe(false)
  })

  it('shows a message made of files only without an empty bubble', () => {
    const w = render(message({ content: '', attachments: [{ id: 'f', kind: 'file', url: '/x', filename: 'a.txt', size: 1 }] }))

    expect(w.find('.whitespace-pre-wrap').exists()).toBe(false)
    expect(w.text()).toContain('a.txt')
  })
})
