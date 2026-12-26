import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { refreshStatusBarTint, rememberStatusBarTint } from './statusBarTint'

const reload = vi.fn()
let standalone = true
let ios = true
let visibility: DocumentVisibilityState = 'visible'

function setDark(dark: boolean): void {
  document.documentElement.classList.toggle('dark', dark)
}

async function refresh(): Promise<void> {
  refreshStatusBarTint()
  await vi.runAllTimersAsync()
}

beforeEach(() => {
  vi.useFakeTimers()
  reload.mockReset()
  standalone = true
  ios = true
  visibility = 'visible'
  vi.stubGlobal('matchMedia', () => ({ matches: standalone }))
  vi.stubGlobal('CSS', { supports: () => ios })
  vi.stubGlobal('location', { reload })
  vi.spyOn(document, 'visibilityState', 'get').mockImplementation(() => visibility)
  setDark(false)
  rememberStatusBarTint()
  setDark(true)
})

afterEach(() => {
  document.body.innerHTML = ''
  setDark(false)
  vi.useRealTimers()
  vi.restoreAllMocks()
  vi.unstubAllGlobals()
})

describe('statusBarTint', () => {
  it('reloads once the theme differs from the one the document loaded with', async () => {
    await refresh()
    expect(reload).toHaveBeenCalledTimes(1)
  })

  it('ignores a flip that is undone before it settles', async () => {
    refreshStatusBarTint()
    setDark(false)
    await refresh()
    expect(reload).not.toHaveBeenCalled()
  })

  it.each([
    ['in a browser tab', () => (standalone = false)],
    ['off iOS', () => (ios = false)],
    ['while the page is hidden', () => (visibility = 'hidden')],
    ['over a typed message', () => (document.body.innerHTML = '<textarea>hello</textarea>')],
    ['over a filled field', () => (document.body.innerHTML = '<input value="hello">')],
    ['over an open dialog', () => (document.body.innerHTML = '<dialog open></dialog>')],
    ['over an open editor', () => (document.body.innerHTML = '<div contenteditable="true"></div>')],
    ['over pending attachments', () => (document.body.innerHTML = '<ul data-unsent></ul>')],
  ])('does not reload %s', async (_, arrange) => {
    arrange()
    await refresh()
    expect(reload).not.toHaveBeenCalled()
  })

  it('is not held back by empty fields, switches or what a closed dialog kept', async () => {
    document.body.innerHTML = '<textarea></textarea><input type="checkbox" value="on"><dialog><input value="old name"></dialog>'
    await refresh()
    expect(reload).toHaveBeenCalled()
  })

  it('reloads at the next occasion once the field is empty', async () => {
    document.body.innerHTML = '<textarea>hello</textarea>'
    await refresh()
    document.querySelector('textarea')!.value = ''
    await refresh()
    expect(reload).toHaveBeenCalledTimes(1)
  })
})
