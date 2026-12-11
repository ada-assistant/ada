import { describe, expect, it, vi } from 'vitest'
import { isConversationEvent, parseEvent } from './events'

describe('parseEvent reporting', () => {
  it('reports invalid JSON and an unknown type, never the frame itself', async () => {
    vi.resetModules()
    const { log } = await import('./log')
    const warn = vi.spyOn(log, 'warn').mockImplementation(() => undefined)
    const { parseEvent: parse } = await import('./events')

    parse('{"type":"made_up","secret":"hunter2"}')
    parse('not json at all')

    expect(warn).toHaveBeenCalledWith('A Mercure frame has a type this SPA does not know', { type: 'made_up' })
    expect(warn).toHaveBeenCalledWith('A Mercure frame is not valid JSON', { length: 15 })
    expect(JSON.stringify(warn.mock.calls)).not.toContain('hunter2')
  })
})

describe('parseEvent', () => {
  it('reads a connector sign-in request as a conversation event', () => {
    const event = parseEvent('{"type":"connector_auth_required","conversation_id":4,"connector_id":3,"label":"Cookbook"}')
    expect(event).toEqual({ type: 'connector_auth_required', conversation_id: 4, connector_id: 3, label: 'Cookbook' })
    expect(isConversationEvent(event!)).toBe(true)
  })

  it('reads the inbox counter as a user event', () => {
    const event = parseEvent('{"type":"notification","unread":3}')
    expect(event).toEqual({ type: 'notification', unread: 3 })
    expect(isConversationEvent(event!)).toBe(false)
  })

  it('ignores what is not JSON, not an object, or of an unknown type', () => {
    expect(parseEvent('nope')).toBeNull()
    expect(parseEvent('"text"')).toBeNull()
    expect(parseEvent('{"type":"made_up","conversation_id":1}')).toBeNull()
  })
})
