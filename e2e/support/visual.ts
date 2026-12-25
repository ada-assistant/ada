import { type Page } from '@playwright/test'
import { NOW } from './data'
import { expect, test } from './test'

export const THEMES = ['light', 'dark'] as const

// the browser lives at the instant the fixtures are dated from: "20 minutes ago" stays true on any day
export async function freezeClock(page: Page): Promise<void> {
  await page.clock.setFixedTime(new Date(NOW))
}

export async function settled(page: Page): Promise<void> {
  await page.waitForLoadState('networkidle')
  await expect(page.locator('[aria-busy="true"], .skeleton')).toHaveCount(0)
  await page.evaluate(() => document.fonts.ready)
}

export type Shot = {
  name: string
  path: string
  // what must be on screen before the picture is taken
  ready?: (page: Page) => Promise<unknown>
  // regions whose content the server dates from the real day
  mask?: (page: Page) => ReturnType<Page['locator']>[]
}

export function shoot(shots: Shot[]): void {
  for (const shot of shots) {
    test(shot.name, async ({ page }) => {
      await freezeClock(page)
      await page.goto(shot.path)
      await shot.ready?.(page)
      await settled(page)
      // one visit, two pictures: the theme is the system's, which the page follows at once
      for (const theme of THEMES) {
        await page.emulateMedia({ colorScheme: theme })
        await expect(page).toHaveScreenshot(`${shot.name}-${theme}.png`, { mask: shot.mask?.(page) })
      }
    })
  }
}
