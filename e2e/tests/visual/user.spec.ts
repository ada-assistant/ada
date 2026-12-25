import { artifacts, authFile, conversations } from '../../support/data'
import { test } from '../../support/test'
import { atLastMessage, shoot } from '../../support/visual'

test.use({ storageState: authFile('user') })

shoot([
  { name: 'chat-new', path: '/' },
  { name: 'chat-temporary', path: '/temporary' },
  { name: 'chat-rich', path: `/chat/${conversations.rich}`, ready: (page) => atLastMessage(page, /judge by volume rather than by the clock/) },
  { name: 'chat-artifacts', path: `/chat/${conversations.artifacts}` },
  { name: 'chat-approval', path: `/chat/${conversations.approval}` },
  { name: 'chat-error', path: `/chat/${conversations.error}` },
  { name: 'chat-cli', path: `/chat/${conversations.cli}` },
  { name: 'conversations', path: '/conversations' },
  { name: 'conversations-archived', path: '/conversations?tab=archived', ready: (page) => page.getByRole('link', { name: /Old tax questions/ }).waitFor() },
  { name: 'projects', path: '/projects' },
  { name: 'project', path: '/projects/1' },
  { name: 'project-new', path: '/projects/new' },
  { name: 'project-edit', path: '/projects/1/edit' },
  { name: 'library', path: '/library' },
  { name: 'library-document', path: `/library/${artifacts.document}` },
  { name: 'library-slides', path: `/library/${artifacts.slides}` },
  { name: 'library-page', path: `/library/${artifacts.page}`, ready: (page) => page.frameLocator('iframe').getByRole('heading', { name: 'Monthly budget' }).waitFor() },
  { name: 'library-image', path: `/library/${artifacts.image}` },
  // the frame is loaded again for each theme, and shown once its diagram is drawn
  { name: 'library-diagram', path: `/library/${artifacts.diagram}`, drawn: (page) => page.locator('.canvas-artboard:not(.opacity-0) iframe').waitFor() },
  { name: 'tasks', path: '/scheduled-tasks' },
  { name: 'tasks-upcoming', path: '/scheduled-tasks?view=upcoming' },
  // the next occurrences are counted by the server from the real day
  { name: 'task', path: '/scheduled-tasks/1', mask: (page) => [page.getByText(/^Upcoming:/)] },
  { name: 'task-run', path: '/scheduled-tasks/1/runs/3' },
  { name: 'task-run-failed', path: '/scheduled-tasks/1/runs/1' },
  { name: 'task-new', path: '/scheduled-tasks/new', mask: (page) => [page.getByRole('status').filter({ hasText: 'Upcoming' })] },
  { name: 'task-edit', path: '/scheduled-tasks/1/edit', mask: (page) => [page.getByRole('status').filter({ hasText: 'Upcoming' })] },
  { name: 'notifications', path: '/notifications' },
  { name: 'notifications-all', path: '/notifications?filter=all', ready: (page) => page.getByText('Your monthly quota is at 80%').waitFor() },
  { name: 'memory', path: '/memory' },
  { name: 'memory-theme', path: '/memory?theme=2', ready: (page) => page.getByRole('heading', { name: 'Work', level: 2 }).waitFor() },
  { name: 'customize-calendars', path: '/settings/customize?tab=calendars' },
  { name: 'customize-feeds', path: '/settings/customize?tab=feeds' },
  { name: 'customize-connectors', path: '/settings/customize?tab=connectors' },
  // no picture of the page of a calendar or a feed: opening it reads the address again and writes what it found,
  // which the listings above would then show
  { name: 'calendar-new', path: '/settings/calendars/new' },
  { name: 'feed-new', path: '/settings/feeds/new' },
  { name: 'connector', path: '/settings/connectors/1' },
  { name: 'connector-new', path: '/settings/connectors/new' },
  { name: 'profile', path: '/profile', only: 'mobile' },
  { name: 'profile-account', path: '/profile/account' },
  { name: 'profile-preferences', path: '/profile/preferences' },
  { name: 'profile-notifications', path: '/profile/notifications' },
  { name: 'profile-assistant', path: '/profile/assistant' },
  // this very sign-in, with its date and address
  { name: 'profile-security', path: '/profile/security', mask: (page) => [page.getByRole('listitem').filter({ hasText: /This session|Signed in/ })] },
  { name: 'profile-devices', path: '/profile/devices' },
  { name: 'profile-channels', path: '/profile/channels' },
  { name: 'profile-usage', path: '/profile/usage', mask: (page) => [page.getByText(/resets/)] },
  { name: 'device-verify', path: '/devices/verify' },
])
