type HapticType = 'light' | 'medium' | 'heavy' | 'selection' | 'success' | 'warning' | 'error'

const PATTERNS: Record<HapticType, number | number[]> = {
  light: 10,
  medium: 20,
  heavy: 30,
  selection: 8,
  success: [15, 40, 15],
  warning: [20, 60, 20],
  error: [30, 40, 30, 40, 30],
}

let iosLabel: HTMLLabelElement | null = null

// iOS never exposes navigator.vibrate: ticking a hidden <input switch> inside a user gesture is
// the only way to reach the Taptic engine (Safari 17.4+).
function iosTick(): void {
  if (!iosLabel?.isConnected) {
    // bottom, not top: iOS 26+ samples the top-left pixels to tint the standalone status bar
    const hidden = { position: 'fixed', bottom: '0', left: '0', width: '1px', height: '1px', opacity: '0', pointerEvents: 'none', margin: '0' }

    const input = document.createElement('input')
    input.type = 'checkbox'
    input.setAttribute('switch', '')
    input.id = 'ada-haptic-switch'
    input.tabIndex = -1
    input.setAttribute('aria-hidden', 'true')
    Object.assign(input.style, hidden)

    const label = document.createElement('label')
    label.setAttribute('for', input.id)
    label.setAttribute('aria-hidden', 'true')
    Object.assign(label.style, hidden)

    // both clicks bubble from a <body> child, i.e. "outside" any open menu: contain them
    const contain = (event: Event) => event.stopPropagation()
    input.addEventListener('click', contain)
    label.addEventListener('click', contain)

    document.body.append(input, label)
    iosLabel = label
  }

  // clicking the label focuses the hidden input, which would dismiss the soft keyboard
  const active = document.activeElement as HTMLElement | null
  iosLabel.click()
  if (active && active !== document.activeElement) active.focus({ preventScroll: true })
}

export function haptic(type: HapticType = 'light'): void {
  if ('vibrate' in navigator) {
    navigator.vibrate(PATTERNS[type] ?? PATTERNS.light)
    return
  }
  // feature, not platform: the `switch` IDL property ships with the release that made the trick work
  if ('switch' in HTMLInputElement.prototype) iosTick()
}

/** Delegated `[data-haptic]` clicks: any element opts in with data-haptic="<type>". */
export function installHaptics(): () => void {
  const onClick = (event: MouseEvent) => {
    const target = (event.target as Element | null)?.closest('[data-haptic]')
    if (!target || target.hasAttribute('disabled')) return
    haptic((target.getAttribute('data-haptic') || 'light') as HapticType)
  }
  document.addEventListener('click', onClick)
  return () => document.removeEventListener('click', onClick)
}
