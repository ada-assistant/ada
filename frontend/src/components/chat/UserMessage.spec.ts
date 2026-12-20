import { mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it } from 'vitest'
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

describe('UserMessage schedule action', () => {
  const mountWith = (schedulable: boolean) =>
    mount(UserMessage, {
      props: { message: message({ id: 7 }), editable: false, schedulable },
      global: { stubs: { Icon: true, RouterLink: { props: ['to'], template: '<a :href="JSON.stringify(to)"><slot /></a>' } } },
    })

  it('offers to schedule the request, towards the form that drafts it', () => {
    const link = mountWith(true).find('[data-schedule]')
    expect(JSON.parse(link.attributes('href') as string)).toEqual({ name: 'scheduled-task-new', query: { from_message: 7 } })
  })

  it('offers nothing where a task cannot come from', () => {
    expect(mountWith(false).find('[data-schedule]').exists()).toBe(false)
  })
})

describe('UserMessage quoted task result', () => {
  beforeEach(() => setActivePinia(createPinia()))

  const quoted = () => message({ content: 'Why did it drop?', quote: { task: 'Price watch', date: '2026-12-20T08:00:12+01:00', text: '<b>399 €</b> **now**' } })

  it('shows the question as the bubble and the result as a folded, plain-text block', () => {
    const w = render(quoted())
    expect(w.text()).toContain('Why did it drop?')
    const quote = w.find('[data-quote]')
    expect(quote.element.tagName).toBe('DETAILS')
    expect(quote.attributes('open')).toBeUndefined()
    expect(quote.find('summary').text()).toBe('chat.user.quote')
    // third-party content: text, never markup or Markdown
    expect(quote.find('pre').text()).toBe('<b>399 €</b> **now**')
    expect(quote.find('b').exists()).toBe(false)
    expect(quote.find('strong').exists()).toBe(false)
  })

  it('has no quote block on an ordinary message', () => {
    expect(render(message()).find('[data-quote]').exists()).toBe(false)
  })
})
