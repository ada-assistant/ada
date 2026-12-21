// the administration's pages, in the order of the list: the route is `admin-<id>`
export const adminSections = [
  { id: 'users', icon: 'lucide:users', label: 'admin.tab.users' },
] as const

export type AdminSectionId = (typeof adminSections)[number]['id']
