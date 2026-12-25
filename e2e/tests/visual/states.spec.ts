import { artifacts, authFile, conversations } from '../../support/data'
import { test } from '../../support/test'
import { atLastMessage, shoot } from '../../support/visual'

const LAST_OF_RICH = /judge by volume rather than by the clock/

// what a click opens over a page: menus, dialogs, panels and the drawer
test.use({ storageState: authFile('user') })

shoot([
  { name: 'state-drawer', path: `/chat/${conversations.rich}`, only: 'mobile', ready: async (page) => {
    await atLastMessage(page, LAST_OF_RICH)
    await page.getByRole('button', { name: 'Open navigation' }).click()
  } },
  { name: 'state-command-palette', path: '/', ready: (page) => page.getByRole('button', { name: 'Open the command palette' }).first().click(), only: 'desktop' },
  { name: 'state-account-menu', floating: true, path: '/', only: 'desktop', ready: (page) => page.getByRole('button', { name: 'Account menu' }).click() },
  { name: 'state-model-picker', floating: true, path: '/', ready: (page) => page.getByRole('button', { name: 'Model and reasoning' }).click() },
  { name: 'state-conversation-menu', floating: true, path: `/chat/${conversations.rich}`, ready: async (page) => {
    await atLastMessage(page, LAST_OF_RICH)
    await page.getByRole('banner').getByRole('button', { name: 'Conversation options' }).click()
  } },
  { name: 'state-steps', path: `/chat/${conversations.rich}`, ready: async (page) => {
    await atLastMessage(page, LAST_OF_RICH)
    await page.getByRole('button', { name: /2 steps/ }).click()
  } },
  { name: 'state-sources', path: `/chat/${conversations.rich}`, ready: async (page) => {
    await atLastMessage(page, LAST_OF_RICH)
    await page.getByRole('button', { name: '2 sources' }).click()
  } },
  { name: 'state-artifact-panel', path: `/chat/${conversations.artifacts}`, ready: (page) => page.getByRole('button', { name: 'Open Launch plan' }).click() },
  { name: 'state-artifact-versions', path: `/library/${artifacts.document}`, only: 'desktop', ready: (page) => page.getByRole('button', { name: 'Version 2' }).click() },
  { name: 'state-artifact-source', path: `/library/${artifacts.document}`, ready: (page) => page.getByRole('button', { name: 'Source' }).click() },
  { name: 'state-task-menu', floating: true, path: '/scheduled-tasks', ready: (page) => page.getByRole('button', { name: 'Task options' }).first().click() },
  { name: 'state-memory-add', path: '/memory', ready: (page) => page.getByRole('button', { name: 'New memory' }).click() },
  { name: 'state-conversations-select', path: '/conversations', ready: (page) => page.getByRole('button', { name: 'Select' }).click() },
  { name: 'state-form-errors', path: '/projects/new', ready: async (page) => {
    await page.getByRole('textbox', { name: 'Name' }).fill(' ')
    await page.getByRole('button', { name: 'Create project' }).click()
  } },
])
