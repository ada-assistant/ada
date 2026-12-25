import { type Page } from '@playwright/test'
import { expect } from './test'

// the composer, on a new conversation ("How can I help you?") or inside one ("Reply to Ada…")
export const composer = (page: Page) => page.getByRole('textbox', { name: /How can I help you\?|Reply to Ada/ })

export async function send(page: Page, text: string): Promise<void> {
  await composer(page).fill(text)
  await page.getByRole('button', { name: 'Send', exact: true }).click()
}

// the turn is over once the composer offers to send again instead of to stop
export async function turnEnded(page: Page): Promise<void> {
  await expect(page.getByRole('button', { name: 'Stop' })).toHaveCount(0, { timeout: 45_000 })
}

// A whole turn. A message carries its time once it is final, the question as soon as it is sent and the answer
// when the turn ends: two more of them is a turn, however fast it went.
export async function ask(page: Page, text: string): Promise<void> {
  const final = page.getByRole('main').locator('time')
  const before = await final.count()
  await send(page, text)
  await expect(final).toHaveCount(before + 2, { timeout: 45_000 })
  await turnEnded(page)
}
