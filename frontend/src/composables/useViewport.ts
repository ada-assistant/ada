import { onBeforeUnmount, onMounted } from 'vue'

// below this inset the "keyboard" is only the address bar collapsing
const KEYBOARD_THRESHOLD = 80
const SETTLE_INTERVAL = 90
const SETTLE_CAP = 700

// the menus anchored to a composer re-place themselves on this: the layout only settles after the keyboard
export const KEYBOARD_CHANGE = 'ada:keyboard-change'

const isEditable = (el: Element | null): boolean =>
  !!el && !el.closest('[aria-hidden="true"]') && (el.matches('textarea, select') || (el.matches('input') && !/^(checkbox|radio|button|submit|range|file)$/.test((el as HTMLInputElement).type)) || (el as HTMLElement).isContentEditable)

/**
 * Drives `--app-height`, `--keyboard-inset` and `html.keyboard-open` from the visual viewport on
 * touch devices: the iOS soft keyboard shrinks the visual viewport without touching the layout one.
 */
export function useViewport(onResize?: () => void) {
  const vv = window.visualViewport
  const root = document.documentElement
  let baseHeight = 0
  let frame = 0
  let settleTimer: ReturnType<typeof setTimeout> | undefined
  let keyboard = false

  function update(): void {
    if (!vv) return
    const editing = isEditable(document.activeElement)
    // the tallest viewport seen with no field focused: innerHeight alone is unreliable in an iOS PWA
    if (!editing) baseHeight = Math.max(baseHeight, Math.min(vv.height, window.innerHeight))
    if (baseHeight === 0) baseHeight = Math.min(vv.height, window.innerHeight)

    // the height alone: iOS also pans the visual viewport down to keep the field visible, and counting
    // that offset cancelled the keyboard out for a composer at the bottom of the screen
    const inset = Math.max(0, baseHeight - vv.height)
    // a pinch zoom shrinks the visual viewport too
    const open = inset > KEYBOARD_THRESHOLD && editing && vv.scale <= 1.01

    if (open) {
      root.style.setProperty('--app-height', `${vv.height}px`)
      root.style.setProperty('--keyboard-inset', `${inset}px`)
      if (window.scrollY !== 0 || vv.offsetTop !== 0) window.scrollTo(0, 0)
    } else {
      root.style.removeProperty('--app-height')
      root.style.removeProperty('--keyboard-inset')
    }
    root.classList.toggle('keyboard-open', open)
    if (open !== keyboard) {
      keyboard = open
      window.dispatchEvent(new Event(KEYBOARD_CHANGE))
      onResize?.()
    }
  }

  const schedule = () => {
    cancelAnimationFrame(frame)
    frame = requestAnimationFrame(update)
  }

  // iOS only fires vv.resize at the END of the keyboard animation: poll until two readings agree
  function watchSettle(): void {
    clearTimeout(settleTimer)
    const started = Date.now()
    let last = -1
    const tick = () => {
      const height = vv?.height ?? 0
      update()
      if (height !== last && Date.now() - started < SETTLE_CAP) {
        last = height
        settleTimer = setTimeout(tick, SETTLE_INTERVAL)
      }
    }
    // one frame first, so a focusout does not move the composer under the finger
    requestAnimationFrame(() => (settleTimer = setTimeout(tick, SETTLE_INTERVAL)))
  }

  const onFocus = (event: FocusEvent) => {
    if (isEditable(event.target as Element)) watchSettle()
  }
  const reset = () => {
    baseHeight = 0
    update()
  }

  onMounted(() => {
    if (!matchMedia('(pointer: coarse)').matches || !vv) return
    vv.addEventListener('resize', schedule)
    vv.addEventListener('scroll', schedule)
    document.addEventListener('focusin', onFocus)
    document.addEventListener('focusout', onFocus)
    window.addEventListener('orientationchange', reset)
    update()
  })

  onBeforeUnmount(() => {
    vv?.removeEventListener('resize', schedule)
    vv?.removeEventListener('scroll', schedule)
    document.removeEventListener('focusin', onFocus)
    document.removeEventListener('focusout', onFocus)
    window.removeEventListener('orientationchange', reset)
    clearTimeout(settleTimer)
    cancelAnimationFrame(frame)
  })
}
