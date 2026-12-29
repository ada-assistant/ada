import { ask, composer, send, turnEnded } from '../support/chat'
import { authFile, conversations } from '../support/data'
import { expect, writing as test } from '../support/test'

const main = (page: import('@playwright/test').Page) => page.getByRole('main')

test('a message is answered as it streams, with its Markdown rendered', async ({ page }) => {
  await page.goto('/')
  await send(page, 'Show me some Markdown e2e:markdown')

  await expect(page.getByRole('heading', { name: 'Scripted answer' })).toBeVisible()
  await expect(page.locator('pre code')).toContainText("echo 'Hello from the mock';")
  await expect(page.getByRole('cell', { name: 'alpha' })).toBeVisible()
  await turnEnded(page)
  await expect(page).toHaveURL(/\/chat\/[0-9a-f-]{36}$/)
})

test('a new conversation is titled and listed in the sidebar', async ({ page }) => {
  await page.goto('/')
  await ask(page, 'Give me a name for my boat')

  await expect(main(page)).toContainText('Scripted answer to: Give me a name for my boat')
  await expect(page.getByRole('complementary').getByRole('link', { name: 'Scripted title' }).first()).toBeVisible()
})

test('a conversation goes on, turn after turn, and survives a reload', async ({ page }) => {
  await page.goto('/')
  await ask(page, 'First question')
  await ask(page, 'Second question')

  await expect(main(page)).toContainText('Scripted answer to: First question')
  await expect(main(page)).toContainText('Scripted answer to: Second question')

  await page.reload()
  await expect(main(page)).toContainText('Scripted answer to: First question')
  await expect(main(page)).toContainText('Scripted answer to: Second question')
})

test('Enter sends, Shift+Enter breaks the line', async ({ page }) => {
  await page.goto('/')
  await composer(page).fill('line one')
  await composer(page).press('Shift+Enter')
  await composer(page).pressSequentially('line two')
  await expect(composer(page)).toHaveValue('line one\nline two')

  await composer(page).press('Enter')
  await expect(main(page)).toContainText('Scripted answer to: line one', { timeout: 45_000 })
})

test('an answer that is still coming can be stopped, and what came stays', async ({ page }) => {
  await page.goto('/')
  await send(page, 'Take your time e2e:slow')

  await expect(main(page)).toContainText('word3')
  await page.getByRole('button', { name: 'Stop' }).click()
  await turnEnded(page)

  await expect(main(page)).toContainText('word1')
  await expect(main(page)).not.toContainText('word60')
  await expect(page.getByRole('button', { name: 'Send', exact: true })).toBeVisible()
})

test('the thinking of a model is not shown, only its answer', async ({ page }) => {
  await page.goto('/')
  await ask(page, 'Think first e2e:think')

  await expect(main(page)).toContainText('After thinking, the answer is 42.')

  await page.getByRole('button', { name: /1 step/ }).click()
  const steps = page.getByRole('dialog', { name: 'Steps' })
  await expect(steps.getByRole('listitem')).toContainText('Thinking')
  await expect(page.locator('body')).not.toContainText('Let me think about this')
})

test('a tool that needs no approval runs and its step is listed', async ({ page }) => {
  await page.goto('/')
  await ask(page, 'What day is it? e2e:datetime')

  await expect(main(page)).toContainText('The tool answered, and this is the conclusion.')
  await expect(page.getByRole('button', { name: /1 step/ })).toBeVisible()
})

test('an artifact written by the assistant shows as a card and opens in the panel', async ({ page }) => {
  await page.goto('/')
  await ask(page, 'Plan my trip e2e:artifact')

  await expect(main(page)).toContainText('I wrote the trip plan as a document.')
  await page.getByRole('button', { name: 'Open Trip plan' }).click()

  const panel = page.getByRole('region', { name: 'Trip plan' })
  await expect(panel.getByRole('heading', { name: 'Trip plan', level: 1 })).toBeVisible()
  await expect(panel.getByRole('listitem').filter({ hasText: 'Book the train' })).toBeVisible()
})

test('a script written by the assistant opens in the panel as its source', async ({ page }) => {
  await page.goto('/')
  await ask(page, 'Back up my data e2e:script')

  await expect(main(page)).toContainText('I wrote the backup script.')
  await page.getByRole('button', { name: 'Open backup.sh' }).click()

  const panel = page.getByRole('region', { name: 'backup.sh' })
  await expect(panel).toContainText('echo "backing up"')
  await expect(panel.getByRole('button', { name: 'Source' })).toHaveCount(0)
})

test('a tool that changes something waits for an approval, then runs', async ({ page }) => {
  await page.goto('/')
  await send(page, 'Schedule it e2e:approval')

  await expect(page.getByText('Approval required')).toBeVisible()
  await expect(page.getByRole('definition').filter({ hasText: 'Scripted task' })).toBeVisible()
  await page.getByRole('button', { name: 'Allow', exact: true }).click()

  await expect(main(page)).toContainText('The task is scheduled.', { timeout: 45_000 })
  // the bubble that waited went on: its sentence gave way to the answer, no second bubble under it
  await expect(main(page)).not.toContainText('I need your approval before I schedule this.')
  await page.goto('/scheduled-tasks')
  await expect(page.getByRole('link', { name: 'Scripted task' }).first()).toBeVisible()
})

test('a denied tool does not run, and the conversation says it was denied', async ({ page }) => {
  await page.goto('/')
  await send(page, 'Schedule this one e2e:approval-denied')

  await page.getByRole('button', { name: 'Deny' }).click()

  await expect(main(page).getByText('Denied')).toBeVisible()
  await expect(page.getByText('Approval required')).toHaveCount(0)
  await expect(main(page)).not.toContainText('The task is scheduled.')
  await page.goto('/scheduled-tasks')
  await expect(page.getByRole('heading', { name: 'Scheduled tasks' })).toBeVisible()
  await expect(page.getByRole('link', { name: 'Refused task' })).toHaveCount(0)
})

test('a provider that fails leaves an error that can be retried, again after a reload and a failed retry', async ({ page }) => {
  await page.goto('/')
  await send(page, 'Break e2e:error')

  await expect(main(page).getByText('Error', { exact: true })).toBeVisible({ timeout: 45_000 })
  await expect(page.getByRole('button', { name: 'Retry' })).toBeVisible()

  await page.reload()
  await page.getByRole('button', { name: 'Retry' }).click()
  await expect(page.getByRole('button', { name: 'Retry' })).toBeHidden()

  await expect(page.getByRole('button', { name: 'Retry' })).toBeVisible({ timeout: 45_000 })
  await expect(main(page).getByText('Error', { exact: true })).toHaveCount(1)
})

test('the model and the reasoning are picked in the composer and kept by the conversation', async ({ page }) => {
  await page.goto('/')
  await page.getByRole('button', { name: 'Model and reasoning' }).click()
  await page.getByRole('menuitem', { name: /^Smart/ }).click()
  await expect(page.getByRole('button', { name: 'Model and reasoning' })).toContainText('Smart')

  await ask(page, 'Which model answers?')
  await expect(main(page)).toContainText('Smart')

  await page.reload()
  await expect(page.getByRole('button', { name: 'Model and reasoning' })).toContainText('Smart')
})

test('a text file is attached and sent with the message', async ({ page }) => {
  await page.goto('/')
  await page.locator('input[type="file"]').setInputFiles({ name: 'notes.txt', mimeType: 'text/plain', buffer: Buffer.from('The meeting is on Tuesday.') })
  await expect(page.getByText('notes.txt')).toBeVisible()

  await ask(page, 'Read the attached notes')
  await expect(main(page).getByRole('link', { name: 'Download notes.txt' })).toBeVisible()
  await expect(main(page)).toContainText('Scripted answer to:')
})

test('a temporary conversation answers and is listed nowhere', async ({ page }) => {
  await page.goto('/temporary')
  await ask(page, 'Keep this between us, off the record')

  await expect(main(page)).toContainText('Scripted answer to: Keep this between us')
  await page.goto('/conversations')
  await expect(page.getByRole('heading', { name: 'Conversations' })).toBeVisible()
  await expect(page.getByRole('link', { name: /off the record/ })).toHaveCount(0)
})

test('a user message is edited and answered again', async ({ page }) => {
  await page.goto('/')
  await ask(page, 'The first wording')

  await page.getByRole('button', { name: 'Edit message' }).click()
  const editor = main(page).getByRole('textbox').first()
  await editor.fill('The second wording')
  await main(page).getByRole('button', { name: 'Send', exact: true }).click()
  await turnEnded(page)

  await expect(main(page)).toContainText('Scripted answer to: The second wording')
  await expect(main(page)).not.toContainText('Scripted answer to: The first wording')
})

test('an answer is regenerated in place', async ({ page }) => {
  await page.goto('/')
  await ask(page, 'Say it again')

  await page.getByRole('button', { name: 'Regenerate response' }).click()
  await turnEnded(page)

  await expect(main(page).getByText('Scripted answer to: Say it again')).toHaveCount(1)
})

test('what another tab sends shows up here without a reload', async ({ page, context }) => {
  await page.goto('/')
  await ask(page, 'Opened in two tabs')
  const url = page.url()

  const other = await context.newPage()
  await other.goto(url)
  await ask(other, 'Written in the other tab')

  await expect(main(page)).toContainText('Scripted answer to: Written in the other tab')
})

test.describe('in the conversations of the fixtures', () => {
  test.use({ storageState: authFile('user') })

  test('a conversation from the terminal is read-only', async ({ page }) => {
    await page.goto(`/chat/${conversations.cli}`)

    await expect(page.getByText('Conversation from the terminal. Read-only here')).toBeVisible()
    await expect(page.getByRole('textbox', { name: /Reply to Ada/ })).toHaveCount(0)
  })

  test('opening an unread conversation marks it read', async ({ page }) => {
    const sidebar = page.getByRole('complementary')
    await page.goto('/')
    // nothing else in the suite opens this conversation
    await sidebar.getByRole('link', { name: 'Train to Lyon' }).click()

    await expect(main(page)).toContainText('The first direct train leaves at 06:04')
    await page.goto('/conversations')
    await expect(page.getByRole('link', { name: /Train to Lyon/ }).first()).toBeVisible()
  })
})
