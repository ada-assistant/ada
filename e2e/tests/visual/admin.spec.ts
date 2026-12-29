import { authFile } from '../../support/data'
import { test } from '../../support/test'
import { shoot } from '../../support/visual'

test.use({ storageState: authFile('admin') })

shoot([
  { name: 'admin', path: '/admin', only: 'mobile' },
  { name: 'admin-users', path: '/admin/users' },
  // the sign-in and the month of the usage are the real day's
  { name: 'admin-user', path: '/admin/users/2', mask: (page) => [page.getByText(/^Last seen/), page.getByRole('listitem').filter({ hasText: / in · / })] },
  { name: 'admin-user-new', path: '/admin/users/new' },
  { name: 'admin-platforms', path: '/admin/platforms' },
  { name: 'admin-models', path: '/admin/models' },
  { name: 'admin-model-edit', path: '/admin/models', ready: (page) => page.getByRole('button', { name: 'Edit' }).first().click() },
  { name: 'admin-tiers', path: '/admin/tiers' },
  { name: 'admin-web-search', path: '/admin/web-search' },
  { name: 'admin-sso', path: '/admin/sso' },
  { name: 'admin-channels', path: '/admin/channels' },
  { name: 'admin-usage', path: '/admin/usage', mask: (page) => [page.getByRole('textbox', { name: 'From' }), page.getByRole('textbox', { name: 'To' })] },
  // no picture of the status page: heartbeats, queues and their number of lines are live
  { name: 'admin-diagnostics', path: '/admin/diagnostics' },
  { name: 'admin-audit', path: '/admin/audit', mask: (page) => [page.getByRole('listitem').filter({ has: page.getByRole('button', { name: /^Signed in/ }) })] },
  { name: 'admin-advanced', path: '/admin/advanced' },
])
