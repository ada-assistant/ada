import { defineStore } from 'pinia'
import { ref } from 'vue'
import { refreshStatusBarTint, rememberStatusBarTint } from '@/lib/statusBarTint'

export type ThemeMode = 'light' | 'dark' | 'system'

const COLORS = { light: '#fcfcfc', dark: '#121212' }

function stored(): ThemeMode {
  try {
    const value = localStorage.getItem('theme')
    if (value === 'light' || value === 'dark') return value
  } catch {
    // storage blocked: fall through to the system theme
  }
  return 'system'
}

export function applyTheme(mode: ThemeMode): void {
  const dark = mode === 'dark' || (mode === 'system' && matchMedia('(prefers-color-scheme: dark)').matches)
  document.documentElement.classList.toggle('dark', dark)
  // media-less on purpose: it wins over any media-pinned theme-color for Android/desktop chrome
  let meta = document.querySelector<HTMLMetaElement>('meta[name="theme-color"]:not([media])')
  if (!meta) {
    meta = document.createElement('meta')
    meta.name = 'theme-color'
    document.head.appendChild(meta)
  }
  meta.content = dark ? COLORS.dark : COLORS.light
}

export const useThemeStore = defineStore('theme', () => {
  const mode = ref<ThemeMode>(stored())

  function set(next: ThemeMode): void {
    mode.value = next
    try {
      if (next === 'system') localStorage.removeItem('theme')
      else localStorage.setItem('theme', next)
    } catch {
      // storage blocked: the choice only lasts for this page
    }
    applyTheme(next)
  }

  function init(): void {
    applyTheme(mode.value)
    rememberStatusBarTint()
    matchMedia('(prefers-color-scheme: dark)').addEventListener('change', () => {
      if (mode.value !== 'system') return
      applyTheme('system')
      refreshStatusBarTint()
    })
    // what was skipped while hidden or typing is caught up here
    document.addEventListener('visibilitychange', () => {
      if (document.visibilityState === 'visible') refreshStatusBarTint()
    })
  }

  return { mode, set, init }
})
