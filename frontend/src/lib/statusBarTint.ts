// webkit samples the status bar colour of an installed ios app once per document: only a reload changes it
const SETTLE_MS = 300
const BUSY = 'dialog[open], [aria-modal="true"], [contenteditable="true"], [data-unsent]'
const NOT_TYPED = /^(checkbox|radio|button|submit|reset|range|color|file|hidden)$/

let sampled: boolean | null = null
let timer: ReturnType<typeof setTimeout> | undefined

const isDark = () => document.documentElement.classList.contains('dark')

function hasUnsentInput(): boolean {
  if (document.querySelector(BUSY)) return true
  return [...document.querySelectorAll<HTMLInputElement>('input, textarea')].some((field) => field.value && !NOT_TYPED.test(field.type) && !field.closest('dialog'))
}

export function rememberStatusBarTint(): void {
  sampled = isDark()
}

/** Reloads once the settled theme no longer matches the status bar, unless something typed would be lost. */
export function refreshStatusBarTint(): void {
  clearTimeout(timer)
  // ios flips the theme back and forth in the background to take its app switcher snapshots
  timer = setTimeout(() => {
    if (sampled === null || sampled === isDark() || document.visibilityState !== 'visible') return
    const installedIos = matchMedia('(display-mode: standalone)').matches && CSS.supports('-webkit-touch-callout', 'none')
    if (installedIos && !hasUnsentInput()) location.reload()
  }, SETTLE_MS)
}
