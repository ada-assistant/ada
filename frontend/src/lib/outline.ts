import type { ChatMessage } from './conversationReducer'

/** One question and what answered it; a scheduled conversation has no question, one exchange per run. */
export interface Exchange {
  /** v-for key: the first message's, so the section survives its question being confirmed or its answer arriving. */
  key: string
  /** DOM anchor (`a-…`) of the section, stable while the answer streams. */
  id: string
  question: ChatMessage | null
  answer: ChatMessage | null
  messages: ChatMessage[]
  /** When the answer landed (the question when there is none yet). */
  at: string | null
}

export function buildExchanges(messages: ChatMessage[]): Exchange[] {
  const groups: ChatMessage[][] = []
  for (const message of messages) {
    const current = groups[groups.length - 1]
    // a question opens an exchange; so does a second answer with no question between (scheduled runs)
    if (!current || message.role === 'user' || current.some((m) => m.role !== 'user')) groups.push([message])
    else current.push(message)
  }

  return groups.map((group) => {
    const question = group.find((m) => m.role === 'user') ?? null
    const answer = group.find((m) => m.role !== 'user') ?? null

    return {
      key: group[0].key,
      id: `a-${(answer ?? question)!.key}`,
      question,
      answer,
      messages: group,
      at: answer?.createdAt ?? question?.createdAt ?? null,
    }
  })
}
