// a conversation held in a messaging app, with the owner alone or in a thread several people write in
export const isMessaging = (surface: string): boolean => surface === 'direct' || surface === 'shared'

export const surfaceIcon = (surface: string): string =>
  surface === 'cli' ? 'lucide:terminal' : isMessaging(surface) ? 'lucide:messages-square' : 'lucide:message-circle'
