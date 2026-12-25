import { type Locator, type Page } from '@playwright/test'
import { NOW } from './data'
import { expect, test } from './test'

export const THEMES = ['light', 'dark'] as const

// the browser lives at the instant the fixtures are dated from: "20 minutes ago" stays true on any day
export async function freezeClock(page: Page): Promise<void> {
  await page.clock.setFixedTime(new Date(NOW))
}

export async function settled(page: Page): Promise<void> {
  await page.waitForLoadState('networkidle')
  await expect(page.locator('[aria-busy="true"]:visible')).toHaveCount(0)
  await page.evaluate(() => document.fonts.ready)
}

export type Shot = {
  name: string
  path: string
  // what to do or wait for before the picture is taken (open a menu, wait for a heading)
  ready?: (page: Page) => Promise<unknown>
  // what the server dates from the real day (a sign-in, the month of a quota): hidden from the comparison
  mask?: (page: Page) => Locator[]
  // a layout made for one screen only
  only?: 'desktop' | 'mobile'
  // what a change of theme draws again (the frame of a diagram): waited for before each picture
  drawn?: (page: Page) => Promise<unknown>
  // a panel placed from the position of its trigger lands a pixel higher or lower from one run to the next
  floating?: boolean
}

const FLOATING_TOLERANCE = 0.01

export async function snap(page: Page, name: string, options: { mask?: Locator[]; drawn?: (page: Page) => Promise<unknown>; floating?: boolean } = {}): Promise<void> {
  await settled(page)
  // one visit, two pictures: the theme is the system's, which the page follows at once
  for (const theme of THEMES) {
    await page.emulateMedia({ colorScheme: theme })
    await options.drawn?.(page)
    await expect(page).toHaveScreenshot(`${name}-${theme}.png`, { mask: options.mask, ...(options.floating ? { maxDiffPixelRatio: FLOATING_TOLERANCE } : {}) })
  }
}

export function shoot(shots: Shot[]): void {
  for (const shot of shots) {
    test(shot.name, async ({ page }, testInfo) => {
      const mobile = testInfo.project.name.endsWith('mobile')
      test.skip(shot.only !== undefined && (shot.only === 'mobile') !== mobile, `a ${shot.only} layout`)

      await freezeClock(page)
      await page.goto(shot.path)
      await shot.ready?.(page)
      await snap(page, shot.name, { mask: shot.mask?.(page), drawn: shot.drawn, floating: shot.floating })
    })
  }
}

/** A conversation opens on its last message, a moment after it is drawn: a click made before would be pictured mid-way. */
export async function atLastMessage(page: Page, text: string | RegExp): Promise<void> {
  await expect(page.getByRole('main').getByText(text).last()).toBeInViewport()
}
