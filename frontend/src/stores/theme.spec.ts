import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { refreshStatusBarTint, rememberStatusBarTint } from '@/lib/statusBarTint'
import { useThemeStore } from './theme'

vi.mock('@/lib/statusBarTint', () => ({ refreshStatusBarTint: vi.fn(), rememberStatusBarTint: vi.fn() }))

let systemDark = false
let onSystemChange = () => {}

beforeEach(() => {
  setActivePinia(createPinia())
  localStorage.clear()
  vi.clearAllMocks()
  systemDark = false
  vi.stubGlobal('matchMedia', () => ({
    get matches() {
      return systemDark
    },
    addEventListener: (_: string, listener: () => void) => (onSystemChange = listener),
  }))
})

afterEach(() => {
  document.documentElement.classList.remove('dark')
  vi.unstubAllGlobals()
})

describe('theme store', () => {
  it('records the theme the document loaded with, then follows the system', () => {
    useThemeStore().init()
    expect(rememberStatusBarTint).toHaveBeenCalled()

    systemDark = true
    onSystemChange()

    expect(document.documentElement.classList.contains('dark')).toBe(true)
    expect(refreshStatusBarTint).toHaveBeenCalled()
  })

  it('ignores the system once a theme was chosen', () => {
    const theme = useThemeStore()
    theme.init()
    theme.set('light')

    systemDark = true
    onSystemChange()

    expect(document.documentElement.classList.contains('dark')).toBe(false)
    expect(refreshStatusBarTint).not.toHaveBeenCalled()
  })

  it('checks the status bar again when the app comes back', () => {
    useThemeStore().init()
    document.dispatchEvent(new Event('visibilitychange'))
    expect(refreshStatusBarTint).toHaveBeenCalled()
  })
})
