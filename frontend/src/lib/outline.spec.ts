import { describe, expect, it } from 'vitest'
import { type ChatMessage, emptyState, reduce } from './conversationReducer'
import { buildExchanges } from './outline'

let n = 0
const msg = (role: 'user' | 'assistant', over: Partial<ChatMessage> = {}): ChatMessage => {
  const base = reduce({ ...emptyState(), conversationId: 1 }, { type: 'assistant_final', conversation_id: 1, stream_id: `x${n++}`, content: '' }).messages[0]
  return { ...base, key: `m${n}`, id: n, role, content: `${role} ${n}`, streamId: null, streaming: false, ...over }
}

describe('buildExchanges', () => {
  it('pairs each question with its answer', () => {
    const q1 = msg('user')
    const a1 = msg('assistant')
    const q2 = msg('user')
    const a2 = msg('assistant')
    const exchanges = buildExchanges([q1, a1, q2, a2])
    expect(exchanges.map((e) => [e.question?.key, e.answer?.key])).toEqual([[q1.key, a1.key], [q2.key, a2.key]])
    expect(exchanges[0].id).toBe(`a-${a1.key}`)
  })

  it('anchors a question still waiting for its answer on the question', () => {
    const q = msg('user')
    const [exchange] = buildExchanges([q])
    expect(exchange).toMatchObject({ id: `a-${q.key}`, answer: null })
  })

  it('makes one exchange per run in a conversation without questions', () => {
    const exchanges = buildExchanges([msg('assistant'), msg('assistant'), msg('assistant')])
    expect(exchanges).toHaveLength(3)
    expect(exchanges.every((e) => e.question === null)).toBe(true)
  })

  it('returns nothing for an empty thread', () => {
    expect(buildExchanges([])).toEqual([])
  })
})
