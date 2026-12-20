// the profile's pages, in the order of the list: the route is `profile-<id>`
export const profileSections = [
  { id: 'account', icon: 'lucide:user', label: 'profile.tab.account' },
  { id: 'preferences', icon: 'lucide:sliders-horizontal', label: 'profile.tab.preferences' },
  { id: 'notifications', icon: 'lucide:bell', label: 'profile.tab.notifications' },
  { id: 'assistant', icon: 'lucide:sparkles', label: 'profile.tab.assistant' },
  { id: 'security', icon: 'lucide:shield-check', label: 'profile.tab.security' },
  { id: 'devices', icon: 'lucide:laptop', label: 'profile.tab.devices' },
  { id: 'channels', icon: 'lucide:messages-square', label: 'profile.tab.channels' },
  { id: 'usage', icon: 'lucide:gauge', label: 'profile.tab.usage' },
] as const

export type ProfileSectionId = (typeof profileSections)[number]['id']
