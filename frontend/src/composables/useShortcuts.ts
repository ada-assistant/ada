import { onBeforeUnmount, onMounted, ref, shallowRef } from 'vue'

/**
 * The one registry of keyboard shortcuts, and the one `keydown` listener (AppShell installs it).
 * `keys` is written "mod+shift+o", "shift+escape", "/": `mod` is Cmd or Ctrl, whichever the keyboard
 * has — nothing here looks at the platform.
 */
export interface Shortcut {
  id: string
  keys: string | string[]
  /** Evaluated at each keystroke: a shortcut that does not apply leaves the key to the next one. */
  when?: () => boolean
  run: (event: KeyboardEvent) => void
  /** Also answers while a dialog, a menu or the drawer is open (the palette toggles itself). */
  overOverlays?: boolean
  /** Left out of the help sheet. */
  hidden?: boolean
}

const STORAGE_KEY = 'ada.single_key_shortcuts'
const registry = shallowRef<Shortcut[]>([])
// WCAG 2.1.4: a shortcut made of one character key can be turned off
const singleKeyEnabled = ref(globalThis.localStorage?.getItem(STORAGE_KEY) !== 'off')

interface Combo {
  key: string
  mod: boolean
  shift: boolean
  alt: boolean
}

function parse(keys: string): Combo {
  const parts = keys.toLowerCase().split('+')
  return { key: parts[parts.length - 1], mod: parts.includes('mod'), shift: parts.slice(0, -1).includes('shift'), alt: parts.includes('alt') }
}

// one printable character and no modifier: what a text field would otherwise receive
const isSingleKey = (combo: Combo) => !combo.mod && !combo.alt && combo.key.length === 1

function matches(combo: Combo, event: KeyboardEvent): boolean {
  if (event.key.toLowerCase() !== combo.key) return false
  if ((event.metaKey || event.ctrlKey) !== combo.mod || event.altKey !== combo.alt) return false
  // "?" needs Shift on some layouts and not on others: the character is what counts
  return isSingleKey(combo) || event.shiftKey === combo.shift
}

function inField(target: EventTarget | null): boolean {
  const el = target as HTMLElement | null
  return !!el && (el.isContentEditable || ['INPUT', 'TEXTAREA', 'SELECT'].includes(el.tagName))
}

const overlayOpen = () => document.querySelector('dialog[open], .menu-dismiss.is-open, .drawer-panel.drawer-open') !== null

/** Runs the first shortcut the keystroke matches; exported for the tests. */
export function handleShortcut(event: KeyboardEvent): boolean {
  // a handler closer to the key already took it (an edit cancelled by Escape): never two effects for one keystroke
  if (event.isComposing || event.defaultPrevented) return false
  const overlay = overlayOpen()

  for (const shortcut of registry.value) {
    const combo = [shortcut.keys].flat().map(parse).find((c) => matches(c, event))
    if (!combo) continue
    if (isSingleKey(combo) && (!singleKeyEnabled.value || inField(event.target))) continue
    if (overlay && !shortcut.overOverlays) continue
    if (shortcut.when && !shortcut.when()) continue
    event.preventDefault()
    shortcut.run(event)
    return true
  }
  return false
}

/** Registers a shortcut for the life of the component; the last one mounted is asked first. */
export function useShortcut(shortcut: Shortcut): void {
  onMounted(() => (registry.value = [shortcut, ...registry.value]))
  onBeforeUnmount(() => (registry.value = registry.value.filter((s) => s !== shortcut)))
}

export function useShortcuts() {
  return {
    shortcuts: registry,
    singleKeyEnabled,
    setSingleKeyEnabled(enabled: boolean): void {
      singleKeyEnabled.value = enabled
      localStorage.setItem(STORAGE_KEY, enabled ? 'on' : 'off')
    },
    install(): () => void {
      window.addEventListener('keydown', handleShortcut)
      return () => window.removeEventListener('keydown', handleShortcut)
    },
  }
}

/** "mod+shift+o" as the keys to press: ["⌘ / Ctrl", "⇧", "O"]. */
export function keyLabels(keys: string): string[] {
  const names: Record<string, string> = { mod: '⌘ / Ctrl', shift: '⇧', alt: 'Alt', escape: 'Esc', arrowup: '↑' }
  return keys.split('+').map((part) => names[part.toLowerCase()] ?? part.toUpperCase())
}
