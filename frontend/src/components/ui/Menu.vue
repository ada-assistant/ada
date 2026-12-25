<script setup lang="ts">
import { twMerge } from 'tailwind-merge'
import { nextTick, onBeforeUnmount, provide, ref, shallowRef, watch } from 'vue'
import { KEYBOARD_CHANGE } from '@/composables/useViewport'
import { MENU_KEY } from './menu/context'

const props = withDefaults(defineProps<{ panelWidth?: string; panelId?: string; label?: string; placement?: 'bottom' | 'top'; align?: 'start' | 'end' }>(), { panelWidth: 'w-[220px]', placement: 'bottom', align: 'end' })

const VIEWPORT_MARGIN = 8
const TRIGGER_GAP = 4
const FLYOUT_GAP = 6
const DETACHED = { position: 'fixed', top: 'auto', bottom: 'auto', left: 'auto', right: 'auto' }

const root = ref<HTMLElement | null>(null)
const panel = ref<HTMLElement | null>(null)
const trigger = shallowRef<HTMLElement | null>(null)
const subTriggers = new Map<string, HTMLElement>()
const subPanels = new Map<string, HTMLElement>()

const open = ref(false)
const openSub = ref<string | null>(null)
const panelStyle = ref<Record<string, string>>({})
const subStyle = ref<Record<string, string>>({})

const activePanel = () => (openSub.value ? subPanels.get(openSub.value) : null) ?? panel.value
const hover = () => matchMedia('(hover: hover)').matches

function viewport() {
  const vv = window.visualViewport
  return vv ? { width: vv.width, height: vv.height } : { width: window.innerWidth, height: window.innerHeight }
}

// offsetWidth/Height rather than the rect: measured on the first frame of the scale(.94) entrance
const size = (el: HTMLElement) => ({ width: el.offsetWidth, height: el.offsetHeight })

function anchorToTrigger(el: HTMLElement, anchor: HTMLElement): Record<string, string> {
  const rect = anchor.getBoundingClientRect()
  const { width, height } = size(el)
  const view = viewport()

  const edge = props.align === 'start' ? rect.left : rect.right - width
  const left = Math.max(Math.min(edge, view.width - width - VIEWPORT_MARGIN), VIEWPORT_MARGIN)

  // opening upwards pins the panel's bottom edge to the trigger, so a panel that changes height while
  // open (a section appears or disappears) keeps growing away from it
  if (props.placement === 'top' && rect.top - TRIGGER_GAP - height >= VIEWPORT_MARGIN) {
    return { ...DETACHED, bottom: `${view.height - rect.top + TRIGGER_GAP}px`, left: `${left}px` }
  }

  let top = rect.bottom + TRIGGER_GAP
  if (top + height + VIEWPORT_MARGIN > view.height) top = rect.top - height - TRIGGER_GAP
  top = Math.max(Math.min(top, view.height - height - VIEWPORT_MARGIN), VIEWPORT_MARGIN)

  return { ...DETACHED, top: `${top}px`, left: `${left}px` }
}

// a flyout hangs off the panel: right of it, else left, else stacked over it like a pushed page
function anchorBesidePanel(el: HTMLElement, row: HTMLElement): Record<string, string> {
  const host = panel.value!.getBoundingClientRect()
  const rowRect = row.getBoundingClientRect()
  const { width, height } = size(el)
  const view = viewport()

  let left = host.right + FLYOUT_GAP
  if (left + width + VIEWPORT_MARGIN > view.width) left = host.left - FLYOUT_GAP - width

  if (left < VIEWPORT_MARGIN) {
    return { ...DETACHED, left: `${host.left}px`, top: `${host.top}px`, width: `${host.width}px`, minHeight: `${host.height}px` }
  }

  const top = Math.max(VIEWPORT_MARGIN, Math.min(rowRect.top, view.height - height - VIEWPORT_MARGIN))
  return { ...DETACHED, left: `${left}px`, top: `${top}px` }
}

// idempotent: also re-run on resize
async function place(): Promise<void> {
  if (!open.value) return

  // out of flow first, or measuring a just-unhidden panel reads a trigger its own layout moved
  panelStyle.value = { ...DETACHED }
  await nextTick()
  if (!panel.value || !open.value) return
  panelStyle.value = anchorToTrigger(panel.value, trigger.value ?? root.value!)
  await placeSub()
}

// never re-anchors the main panel: an open flyout can move the trigger (it sits in a row it may stretch)
async function placeSub(): Promise<void> {
  const id = openSub.value
  const sub = id ? subPanels.get(id) : null
  const row = id ? subTriggers.get(id) : null
  if (!sub || !row) return
  subStyle.value = { ...DETACHED }
  await nextTick()
  if (openSub.value !== id) return
  subStyle.value = anchorBesidePanel(sub, row)
}

function focusFirstItem(el: HTMLElement | null | undefined): void {
  if (!el || el.getAttribute('role') !== 'menu') return
  // a panel may nominate its own entry point, honoured only where a pointer hovers: on touch it
  // would throw the on-screen keyboard over the list
  const autofocus = hover() ? el.querySelector<HTMLElement>('[data-menu-autofocus]') : null
  ;(autofocus ?? el.querySelector<HTMLElement>('[role="menuitem"], [role="menuitemradio"]'))?.focus()
}

async function openMenu(): Promise<void> {
  open.value = true
  await nextTick()
  await place()
  focusFirstItem(panel.value)
}

function close(): void {
  hideSub(false)
  open.value = false
  panelStyle.value = {}
  trigger.value?.focus()
}

function toggle(): void {
  if (open.value) close()
  else void openMenu()
}

async function showSub(id: string): Promise<void> {
  hideSub(false)
  // detached before it is shown, or the flyout renders in flow for a frame and stretches its row
  subStyle.value = { ...DETACHED }
  openSub.value = id
  await nextTick()
  await placeSub()
  focusFirstItem(subPanels.get(id))
}

function hideSub(restoreFocus: boolean): void {
  const id = openSub.value
  if (!id) return
  openSub.value = null
  subStyle.value = {}
  if (restoreFocus) subTriggers.get(id)?.focus()
}

function toggleSub(id: string): void {
  if (openSub.value !== id) void showSub(id)
  // with a mouse the pointer opened it on its way to the row: the click that follows must not put it away
  else if (!hover()) hideSub(true)
}

function openSubOnHover(id: string): void {
  // a tap fires a synthetic mouseenter, which would open the flyout under the finger
  if (!hover() || openSub.value === id) return
  void showSub(id)
}

function closeSubOnHover(row: HTMLElement): void {
  const id = openSub.value
  if (!id || !hover()) return
  const sub = subPanels.get(id)
  if (subTriggers.get(id) === row || sub?.contains(row)) return
  hideSub(false)
}

// ---- outside click / keyboard / viewport ----
function onOutsideClick(event: MouseEvent): void {
  // a synthetic click (the iOS haptic shim) is not a dismissal
  if (!event.isTrusted) return
  const target = event.target as Node
  if (!root.value?.contains(target)) {
    close()
    return
  }
  const id = openSub.value
  if (id && !subPanels.get(id)?.contains(target) && !subTriggers.get(id)?.contains(target)) hideSub(false)
}

function navigate(key: string): void {
  const items = Array.from(activePanel()?.querySelectorAll<HTMLElement>('[role="menuitem"]:not([disabled]), [role="menuitemradio"]:not([disabled])') ?? []).filter(
    // a filtered-out row is display:none, where focus() is a silent no-op
    (item) => item.offsetParent !== null,
  )
  const current = items.indexOf(document.activeElement as HTMLElement)
  const next = key === 'ArrowDown' ? (current < items.length - 1 ? current + 1 : 0) : current > 0 ? current - 1 : items.length - 1
  items[next]?.focus()
}

function onKeydown(event: KeyboardEvent): void {
  if (event.key === 'Escape') {
    // one level at a time, like every native nested menu
    if (openSub.value) hideSub(true)
    else close()
    return
  }
  if (activePanel()?.getAttribute('role') !== 'menu') return
  if (event.key === 'Tab') {
    close()
  } else if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
    event.preventDefault()
    navigate(event.key)
  } else if (event.key === 'ArrowRight') {
    const active = document.activeElement as HTMLElement | null
    const id = [...subTriggers].find(([, el]) => el === active)?.[0]
    if (id && openSub.value !== id) {
      event.preventDefault()
      active!.click()
    }
  } else if (event.key === 'ArrowLeft' && openSub.value) {
    event.preventDefault()
    hideSub(true)
  }
}

// a scroll only matters when it moves the trigger we anchored to; a resize never closes (iOS fires
// one for the keyboard and the address bar constantly), it re-places instead
function onViewportChange(event: Event): void {
  if (event.type === 'resize') {
    void place()
    return
  }
  const anchor = trigger.value ?? root.value
  if (event.target instanceof Element && anchor && event.target.contains(anchor)) close()
}

// the viewport events fire before the layout settles around a keyboard: this one comes after
const onKeyboardChange = () => void place()

function listen(on: boolean): void {
  const method = on ? 'addEventListener' : 'removeEventListener'
  document[method]('click', onOutsideClick as EventListener)
  document[method]('keydown', onKeydown as EventListener)
  window[method]('scroll', onViewportChange, { capture: true, passive: true })
  window[method]('resize', onViewportChange)
  window.visualViewport?.[method]('resize', onViewportChange)
  window[method](KEYBOARD_CHANGE, onKeyboardChange)
}

watch(open, (value) => listen(value))
onBeforeUnmount(() => {
  if (open.value) listen(false)
})

provide(MENU_KEY, {
  open,
  openSub,
  subStyle,
  toggle,
  close,
  closeSub: () => hideSub(true),
  toggleSub,
  openSubOnHover,
  closeSubOnHover,
  registerTrigger: (el) => (trigger.value = el),
  registerSubTrigger: (id, el) => (el ? subTriggers.set(id, el) : subTriggers.delete(id)),
  registerSubPanel: (id, el) => {
    if (el) {
      subPanels.set(id, el)
    } else {
      subPanels.delete(id)
      // a re-render can drop the flyout while it is open: forget it rather than stay "open" on nothing
      if (openSub.value === id) hideSub(false)
    }
  },
})

defineExpose({ open: openMenu, close, toggle })
</script>

<template>
  <div ref="root" class="relative">
    <slot name="trigger" />
    <!-- Rendered for every menu: without something to catch it, the click that dismisses a menu
         carries on to whatever sits under it. The explicit close is required because the scrim
         lives inside the root, which the outside-click handler reads as "inside the menu". -->
    <div
      class="menu-dismiss"
      :class="{ 'is-open': open }"
      aria-hidden="true"
      @click="close"
      @wheel="close"
    />
    <div
      :id="panelId"
      ref="panel"
      role="menu"
      :aria-label="label"
      :class="[twMerge('native-menu z-50', panelWidth), { hidden: !open }]"
      :style="panelStyle"
    >
      <slot />
    </div>
    <slot name="flyout" />
  </div>
</template>
