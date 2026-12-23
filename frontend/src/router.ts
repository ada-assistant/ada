import { createRouter, createWebHistory, type RouteRecordRaw } from 'vue-router'
import { ApiError } from '@/api/client'
import { leaveEdit } from '@/composables/useArtifactPanel'
import { log } from '@/lib/log'
import { useAuthStore } from '@/stores/auth'
import { profileSections } from '@/views/profile/sections'

declare module 'vue-router' {
  interface RouteMeta {
    // rendered outside the app shell (login, reset, offline)
    public?: boolean
    // translation key of the page name shown in the tab title
    titleKey?: string
    // level in a branch (listing 0, detail and creation 1, edition 2): the page slides when it changes
    depth?: number
    // an administrator's page: anyone else is sent home (comfort only, the API is what refuses)
    admin?: boolean
  }
}

export const routes: RouteRecordRaw[] = [
  { path: '/login', name: 'login', component: () => import('@/views/auth/LoginView.vue'), meta: { public: true, titleKey: 'login.heading' } },
  { path: '/setup', name: 'setup', component: () => import('@/views/auth/SetupView.vue'), meta: { public: true, titleKey: 'setup.heading' } },
  { path: '/reset-password', name: 'reset-request', component: () => import('@/views/auth/ResetRequestView.vue'), meta: { public: true, titleKey: 'reset_password.forgot_password.heading' } },
  { path: '/reset-password/check-email', name: 'reset-check-email', component: () => import('@/views/auth/ResetCheckEmailView.vue'), meta: { public: true, titleKey: 'reset_password.check_email.heading' } },
  { path: '/reset-password/reset/:token?', name: 'reset-password', component: () => import('@/views/auth/ResetPasswordView.vue'), meta: { public: true, titleKey: 'reset_password.new_password.heading' } },
  { path: '/offline', name: 'offline', component: () => import('@/views/auth/OfflineView.vue'), meta: { public: true, titleKey: 'pwa.offline.heading' } },
  { path: '/channels/link', name: 'channel-link', component: () => import('@/views/auth/ChannelLinkView.vue'), meta: { titleKey: 'channel_link.title' } },
  { path: '/devices/verify', name: 'device-verify', component: () => import('@/views/auth/DeviceVerifyView.vue'), meta: { titleKey: 'device_verify.form.title' } },
  { path: '/', name: 'new', component: () => import('@/views/chat/ChatView.vue'), meta: { titleKey: 'sidebar.new_conversation' } },
  { path: '/temporary', name: 'temporary', component: () => import('@/views/chat/ChatView.vue'), meta: { titleKey: 'chat.temporary.toggle' } },
  { path: '/chat/:uuid', name: 'chat', component: () => import('@/views/chat/ChatView.vue'), meta: { titleKey: 'sidebar.conversation.default_title' } },
  { path: '/conversations', name: 'conversations', component: () => import('@/views/conversations/ConversationsView.vue'), meta: { titleKey: 'conversation.listing.heading' } },
  { path: '/projects', name: 'projects', component: () => import('@/views/projects/ProjectsView.vue'), meta: { titleKey: 'project.heading' } },
  { path: '/projects/new', name: 'project-new', component: () => import('@/views/projects/ProjectFormView.vue'), meta: { depth: 1, titleKey: 'project.heading' } },
  { path: '/projects/:id', name: 'project', component: () => import('@/views/projects/ProjectView.vue'), meta: { depth: 1, titleKey: 'project.heading' } },
  { path: '/projects/:id/edit', name: 'project-edit', component: () => import('@/views/projects/ProjectFormView.vue'), meta: { depth: 2, titleKey: 'project.heading' } },
  { path: '/library', name: 'library', component: () => import('@/views/library/LibraryView.vue'), meta: { titleKey: 'library.heading' } },
  { path: '/library/:uuid', name: 'library-artifact', component: () => import('@/views/library/LibraryArtifactView.vue'), meta: { depth: 1, titleKey: 'library.heading' } },
  { path: '/scheduled-tasks', name: 'scheduled-tasks', component: () => import('@/views/scheduled-tasks/TasksView.vue'), meta: { titleKey: 'scheduled_task.heading' } },
  { path: '/scheduled-tasks/new', name: 'scheduled-task-new', component: () => import('@/views/scheduled-tasks/TaskFormView.vue'), meta: { depth: 1, titleKey: 'scheduled_task.heading' } },
  { path: '/scheduled-tasks/:id', name: 'scheduled-task', component: () => import('@/views/scheduled-tasks/TaskView.vue'), meta: { depth: 1, titleKey: 'scheduled_task.heading' } },
  { path: '/scheduled-tasks/:id/runs/:runId', name: 'scheduled-task-run', component: () => import('@/views/scheduled-tasks/RunView.vue'), meta: { depth: 2, titleKey: 'scheduled_task.heading' } },
  { path: '/scheduled-tasks/:id/edit', name: 'scheduled-task-edit', component: () => import('@/views/scheduled-tasks/TaskFormView.vue'), meta: { depth: 2, titleKey: 'scheduled_task.heading' } },
  { path: '/inbox', redirect: { name: 'notifications' } },
  { path: '/notifications', name: 'notifications', component: () => import('@/views/inbox/InboxView.vue'), meta: { titleKey: 'inbox.heading' } },
  { path: '/memory', name: 'memory', component: () => import('@/views/memory/MemoryView.vue'), meta: { titleKey: 'memory.heading' } },
  {
    path: '/profile',
    component: () => import('@/views/profile/ProfileLayout.vue'),
    meta: { titleKey: 'profile.heading' },
    children: [
      {
        path: '',
        name: 'profile',
        component: () => import('@/views/profile/ProfileIndex.vue'),
        meta: { titleKey: 'profile.heading' },
        // the former single page: `?tab=` and `#section` anchors land on the page of that section, the rest of the query is kept
        beforeEnter: (to) => {
          const wanted = [to.query.tab, to.hash.slice(1)]
          const section = profileSections.find((s) => wanted.includes(s.id))
          if (!section) return
          const query = { ...to.query }
          delete query.tab
          return { name: `profile-${section.id}`, query, replace: true }
        },
      },
      { path: 'account', name: 'profile-account', component: () => import('@/views/profile/sections/AccountSection.vue'), meta: { depth: 1, titleKey: 'profile.tab.account' } },
      { path: 'preferences', name: 'profile-preferences', component: () => import('@/views/profile/sections/PreferencesSection.vue'), meta: { depth: 1, titleKey: 'profile.tab.preferences' } },
      { path: 'notifications', name: 'profile-notifications', component: () => import('@/views/profile/sections/NotificationsSection.vue'), meta: { depth: 1, titleKey: 'profile.tab.notifications' } },
      { path: 'assistant', name: 'profile-assistant', component: () => import('@/views/profile/sections/AssistantSection.vue'), meta: { depth: 1, titleKey: 'profile.tab.assistant' } },
      { path: 'security', name: 'profile-security', component: () => import('@/views/profile/sections/SecuritySection.vue'), meta: { depth: 1, titleKey: 'profile.tab.security' } },
      { path: 'devices', name: 'profile-devices', component: () => import('@/views/profile/sections/DevicesSection.vue'), meta: { depth: 1, titleKey: 'profile.tab.devices' } },
      { path: 'channels', name: 'profile-channels', component: () => import('@/views/profile/sections/ChannelsSection.vue'), meta: { depth: 1, titleKey: 'profile.tab.channels' } },
      { path: 'usage', name: 'profile-usage', component: () => import('@/views/profile/sections/UsageSection.vue'), meta: { depth: 1, titleKey: 'profile.tab.usage' } },
    ],
  },
  {
    path: '/admin',
    component: () => import('@/views/admin/AdminLayout.vue'),
    meta: { admin: true, titleKey: 'admin.heading' },
    children: [
      { path: '', name: 'admin', component: () => import('@/views/admin/AdminIndex.vue'), meta: { titleKey: 'admin.heading' } },
      { path: ':section', name: 'admin-section', component: () => import('@/views/admin/AdminSection.vue'), meta: { depth: 1 } },
    ],
  },
  { path: '/admin/users/new', name: 'admin-user-new', component: () => import('@/views/admin/users/UserFormView.vue'), meta: { admin: true, depth: 2, titleKey: 'admin.tab.users' } },
  { path: '/admin/users/:id(\\d+)', name: 'admin-user', component: () => import('@/views/admin/users/UserView.vue'), meta: { admin: true, depth: 2, titleKey: 'admin.tab.users' } },
  { path: '/settings/customize', name: 'customize', component: () => import('@/views/settings/CustomizeView.vue'), meta: { titleKey: 'sidebar.section.customize' } },
  // the former listings: kept so a bookmark, a push or a palette entry still lands on the right tab
  { path: '/settings/calendars', name: 'calendars', redirect: { name: 'customize', query: { tab: 'calendars' } } },
  { path: '/settings/calendars/new', name: 'calendar-new', component: () => import('@/views/settings/CalendarFormView.vue'), meta: { depth: 1, titleKey: 'sidebar.menu.calendars' } },
  { path: '/settings/calendars/:id', name: 'calendar', component: () => import('@/views/settings/SourceView.vue'), meta: { depth: 1, titleKey: 'sidebar.menu.calendars' } },
  { path: '/settings/calendars/:id/edit', name: 'calendar-edit', component: () => import('@/views/settings/CalendarFormView.vue'), meta: { depth: 2, titleKey: 'sidebar.menu.calendars' } },
  { path: '/settings/feeds', name: 'feeds', redirect: { name: 'customize', query: { tab: 'feeds' } } },
  { path: '/settings/feeds/new', name: 'feed-new', component: () => import('@/views/settings/FeedFormView.vue'), meta: { depth: 1, titleKey: 'sidebar.menu.feeds' } },
  { path: '/settings/feeds/:id', name: 'feed', component: () => import('@/views/settings/SourceView.vue'), meta: { depth: 1, titleKey: 'sidebar.menu.feeds' } },
  { path: '/settings/feeds/:id/edit', name: 'feed-edit', component: () => import('@/views/settings/FeedFormView.vue'), meta: { depth: 2, titleKey: 'sidebar.menu.feeds' } },
  // the query is kept: an OAuth sign-in that failed comes back here with `?oauth_error=`
  { path: '/settings/connectors', name: 'connectors', redirect: (to) => ({ name: 'customize', query: { ...to.query, tab: 'connectors' } }) },
  { path: '/settings/connectors/new', name: 'connector-new', component: () => import('@/views/settings/ConnectorFormView.vue'), meta: { depth: 1, titleKey: 'sidebar.menu.connectors' } },
  { path: '/settings/connectors/:id', name: 'connector', component: () => import('@/views/settings/ConnectorView.vue'), meta: { depth: 1, titleKey: 'sidebar.menu.connectors' } },
  { path: '/settings/connectors/:id/edit', name: 'connector-edit', component: () => import('@/views/settings/ConnectorFormView.vue'), meta: { depth: 2, titleKey: 'sidebar.menu.connectors' } },
]

export const router = createRouter({
  history: createWebHistory(import.meta.env.BASE_URL),
  routes,
})

// an artifact edited by hand goes with its page; a change of query alone is the panel's own business
router.beforeEach((to, from) => to.path === from.path || to.name === 'login' || leaveEdit())

router.beforeEach(async (to) => {
  if (to.name === 'offline') return
  const auth = useAuthStore()
  // the guard probes /me itself; the fetch middleware ignores that 401 to avoid looping back here
  if (auth.session === null) {
    try {
      await auth.load()
    } catch (e) {
      // no answer at all (not an HTTP error): the shell came from the service worker cache
      if (e instanceof ApiError) throw e
      log.info('The session probe got no answer; showing the offline page', { to: to.path })
      return { name: 'offline', query: { redirect: to.fullPath } }
    }
  }
  const signedIn = auth.session !== null

  if (!signedIn && !to.meta.public) return { name: 'login', query: { redirect: to.fullPath } }
  // reauth is the one reason a signed-in user may see the login form
  if (signedIn && to.name === 'login' && to.query.reauth !== '1') return { name: 'new' }
  if (to.meta.admin && !auth.session?.user.is_admin) return { name: 'new' }
})
