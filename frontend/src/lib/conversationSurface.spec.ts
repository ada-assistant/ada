import { describe, expect, it } from 'vitest'
import { appName, isMessaging, surfaceIcon } from './conversationSurface'

describe('conversation surfaces', () => {
  it('tells a messaging app conversation from the web and the terminal', () => {
    expect(['web', 'cli', 'direct', 'shared'].map(isMessaging)).toEqual([false, false, true, true])
    expect(['web', 'cli', 'direct', 'shared', 'later'].map(surfaceIcon)).toEqual([
      'lucide:message-circle',
      'lucide:terminal',
      'lucide:messages-square',
      'lucide:messages-square',
      'lucide:message-circle',
    ])
  })

  it('shows the platform key of the configuration as a name', () => {
    expect(appName('mattermost')).toBe('Mattermost')
    expect(appName('rocket-chat')).toBe('Rocket chat')
    expect(appName(null)).toBe('')
  })
})
