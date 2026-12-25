import { authFile } from '../../support/data'
import { test } from '../../support/test'
import { shoot } from '../../support/visual'

// an account that holds nothing: what each listing says before its first entry
test.use({ storageState: authFile('empty') })

shoot([
  { name: 'empty-chat', path: '/' },
  { name: 'empty-conversations', path: '/conversations' },
  { name: 'empty-projects', path: '/projects' },
  { name: 'empty-library', path: '/library' },
  { name: 'empty-tasks', path: '/scheduled-tasks' },
  { name: 'empty-notifications', path: '/notifications' },
  { name: 'empty-memory', path: '/memory' },
  { name: 'empty-customize', path: '/settings/customize' },
  { name: 'empty-devices', path: '/profile/devices' },
])
