// the administration's pages, in the order of the list: the route is `/admin/<id>`
export const adminSections = [
  { id: 'users', icon: 'lucide:users', label: 'admin.tab.users' },
  { id: 'platforms', icon: 'lucide:server', label: 'admin.tab.platforms' },
  { id: 'models', icon: 'lucide:cpu', label: 'admin.tab.models' },
  { id: 'tiers', icon: 'lucide:layers', label: 'admin.tab.tiers' },
  { id: 'web-search', icon: 'lucide:globe', label: 'admin.tab.web-search' },
  { id: 'sso', icon: 'lucide:key-round', label: 'admin.tab.sso' },
  { id: 'channels', icon: 'lucide:messages-square', label: 'admin.tab.channels' },
  { id: 'usage', icon: 'lucide:chart-column', label: 'admin.tab.usage' },
  { id: 'status', icon: 'lucide:activity', label: 'admin.tab.status' },
  { id: 'diagnostics', icon: 'lucide:stethoscope', label: 'admin.tab.diagnostics' },
  { id: 'audit', icon: 'lucide:scroll-text', label: 'admin.tab.audit' },
  { id: 'advanced', icon: 'lucide:sliders-horizontal', label: 'admin.tab.advanced' },
] as const

export type AdminSectionId = (typeof adminSections)[number]['id']
