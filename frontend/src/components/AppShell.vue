<script setup lang="ts">
import { computed, defineAsyncComponent, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import OfflineBanner from '@/components/OfflineBanner.vue'
import Sidebar from '@/components/sidebar/Sidebar.vue'
import { useMediaQuery } from '@/composables/useMediaQuery'
import { useMercure, mercure } from '@/composables/useMercure'
import { usePush } from '@/composables/usePush'
import { log } from '@/lib/log'
import { useShell } from '@/composables/useShell'
import { useShortcut, useShortcuts } from '@/composables/useShortcuts'
import { useTrans } from '@/composables/useTrans'
import { useViewport } from '@/composables/useViewport'
import { useZoomLock } from '@/composables/useZoomLock'
import { haptic } from '@/lib/haptics'
import { DISMISS_OVERLAYS } from '@/lib/overlays'
import { goUp } from '@/lib/pageScroll'
import { useAuthStore } from '@/stores/auth'
import { useInboxStore } from '@/stores/inbox'
import { useSidebarStore } from '@/stores/sidebar'

// outside the entry bundle but mounted with the shell: ios only opens the keyboard on a palette that is already there
const CommandPalette = defineAsyncComponent(() => import('@/components/CommandPalette.vue'))
const PasskeyPrompt = defineAsyncComponent(() => import('@/components/prompts/PasskeyPrompt.vue'))
const NotificationPrompt = defineAsyncComponent(() => import('@/components/prompts/NotificationPrompt.vue'))

const EDGE_ZONE = 24
const VELOCITY_THRESHOLD = 0.3
const MOBILE = '(max-width: 767px)'

const { t } = useTrans()
const auth = useAuthStore()
const sidebar = useSidebarStore()
const inbox = useInboxStore()
const shell = useShell()
const router = useRouter()
const { subscribe, onReopen } = useMercure()
const { resync: resyncPush } = usePush()

useViewport()
useZoomLock()

const panel = ref<HTMLElement | null>(null)
const dragging = ref(false)
let previouslyFocused: Element | null = null

// ---- realtime ----
function connect(): void {
  const mercureInfo = auth.session?.mercure
  if (mercureInfo) mercure.connect(mercureInfo.hub_url, mercureInfo.topics, mercureInfo.patterns, () => auth.load())
}

// iOS kills SSE connections in the background: on return, renew the cookie and resync
function resync(): void {
  void auth.load().then(connect)
  void sidebar.load()
  window.dispatchEvent(new CustomEvent('ada:resync'))
}
const onVisibility = () => document.visibilityState === 'visible' && resync()

// ---- keyboard ----
// loaded with the first "?": the sheet is nothing a phone ever opens
const ShortcutsHelp = defineAsyncComponent(() => import('@/components/ShortcutsHelp.vue'))
useShortcut({ id: 'new', keys: 'mod+shift+o', run: () => void router.push({ name: 'new' }) })
useShortcut({ id: 'help', keys: '?', run: shell.openShortcuts })
let removeShortcuts = () => {}

let unsubscribe: Array<() => void> = []
onMounted(() => {
  removeShortcuts = useShortcuts().install()
  connect()
  void sidebar.load()
  const vapidKey = auth.session?.vapid_public_key
  if (vapidKey) void resyncPush(vapidKey).catch((error: unknown) => log.warn('Bringing the push subscription back in step failed', {}, error))
  unsubscribe = [subscribe((event) => sidebar.apply(event)), subscribe((event) => inbox.apply(event)), onReopen(resync)]
  document.addEventListener('visibilitychange', onVisibility)
})
onBeforeUnmount(() => {
  unsubscribe.forEach((fn) => fn())
  removeShortcuts()
  document.removeEventListener('visibilitychange', onVisibility)
  mercure.close()
})

// every /me (the first, and each resync) brings the count a missed event would have carried
watch(
  () => auth.session?.notifications_unread,
  (count) => inbox.set(count ?? 0),
  { immediate: true },
)
watch(
  () => auth.session?.badge_count,
  (count) => inbox.setBadge(count ?? 0),
  { immediate: true },
)

// the icon badge counts the subjects waiting, like the push does
watch(
  () => inbox.badge,
  (count) => {
    if (!('setAppBadge' in navigator)) return
    void (count > 0 ? navigator.setAppBadge(count) : navigator.clearAppBadge()).catch(() => undefined)
  },
  { immediate: true },
)

// ---- drawer ----
// closed, the panel is only moved off the screen: without this the keyboard and a screen reader still walk through it
const narrow = useMediaQuery('(max-width: 767px)', false)
const drawerAway = computed(() => narrow.value && !shell.drawerOpen.value && !dragging.value)
const focusables = () =>
  Array.from(panel.value?.querySelectorAll<HTMLElement>('a[href], button:not([disabled]), input:not([disabled]), textarea:not([disabled]), select:not([disabled]), [tabindex]:not([tabindex="-1"])') ?? []).filter(
    (el) => el.offsetParent !== null,
  )

function onKeydown(event: KeyboardEvent): void {
  if (!shell.drawerOpen.value) return
  if (event.key === 'Escape') {
    shell.closeDrawer()
    return
  }
  if (event.key !== 'Tab') return
  const items = focusables()
  if (items.length === 0) return
  const first = items[0]
  const last = items[items.length - 1]
  if (event.shiftKey && document.activeElement === first) {
    event.preventDefault()
    last.focus()
  } else if (!event.shiftKey && document.activeElement === last) {
    event.preventDefault()
    first.focus()
  }
}

watch(shell.drawerOpen, async (open) => {
  if (open) {
    previouslyFocused = document.activeElement
    document.addEventListener('keydown', onKeydown)
    await nextTick()
    focusables()[0]?.focus()
  } else {
    document.removeEventListener('keydown', onKeydown)
    ;(previouslyFocused as HTMLElement | null)?.focus?.()
  }
})
// afterEach also fires for a duplicated navigation: a link to the current page closes the drawer too
const removeAfterEach = router.afterEach(() => shell.closeDrawer())
onBeforeUnmount(removeAfterEach)

interface Drag {
  startX: number
  startY: number
  startTime: number
  width: number
  mode: 'open' | 'close' | 'back'
  decided: boolean
}
let drag: Drag | null = null

const main = () => document.getElementById('main-content')

// the page that followed the finger glides back into place
function settleMain(): void {
  const el = main()
  if (!el?.classList.contains('page-swiping')) return
  el.classList.remove('page-swiping')
  el.classList.add('page-settling')
  el.style.transform = ''
  setTimeout(() => el.classList.remove('page-settling'), 240)
}

function cancelDrag(): void {
  drag = null
  dragging.value = false
  if (panel.value) panel.value.style.transform = ''
  settleMain()
}

function onTouchStart(event: TouchEvent): void {
  if (!matchMedia(MOBILE).matches || !panel.value) return

  const touch = event.touches[0]
  const base = { startX: touch.clientX, startY: touch.clientY, startTime: Date.now(), width: panel.value.offsetWidth, decided: false }
  if (shell.drawerOpen.value) {
    drag = { ...base, mode: 'close' }
    return
  }
  if (touch.clientX > EDGE_ZONE) return
  drag = { ...base, mode: shell.backTo.value ? 'back' : 'open' }
}

function onTouchMove(event: TouchEvent): void {
  if (!drag || !panel.value) return
  const touch = event.touches[0]
  const dx = touch.clientX - drag.startX
  const dy = touch.clientY - drag.startY
  if (!drag.decided) {
    if (Math.abs(dx) < 5 && Math.abs(dy) < 5) return
    if (Math.abs(dy) > Math.abs(dx)) {
      drag = null
      return
    }
    drag.decided = true
    if (drag.mode !== 'back') dragging.value = true
  }
  // blocks the native back-navigation and scroll for this horizontal swipe
  event.preventDefault()
  if (drag.mode === 'back') {
    const el = main()
    el?.classList.add('page-swiping')
    if (el) el.style.transform = `translateX(${Math.max(0, dx)}px)`
    return
  }
  const tx = drag.mode === 'open' ? Math.min(0, Math.max(-drag.width, -drag.width + dx)) : Math.min(0, Math.max(-drag.width, dx))
  panel.value.style.transform = `translateX(${tx}px)`
}

async function onTouchEnd(event: TouchEvent): Promise<void> {
  const d = drag
  if (!d?.decided) {
    cancelDrag()
    return
  }
  const dx = event.changedTouches[0].clientX - d.startX
  const velocity = Math.abs(dx) / (Date.now() - d.startTime)

  if (d.mode === 'back') {
    drag = null
    if (shell.backTo.value && (dx > window.innerWidth / 3 || (velocity > VELOCITY_THRESHOLD && dx > 0))) {
      haptic('light')
      void goUp(router, shell.backTo.value, { swipe: dx })
    } else settleMain()
    return
  }

  const open =
    d.mode === 'open' ? dx > d.width / 3 || (velocity > VELOCITY_THRESHOLD && dx > 0) : !(dx < -d.width / 3 || (velocity > VELOCITY_THRESHOLD && dx < 0))
  // the inline transform holds the panel under the finger until the classes of its final state are
  // applied: clearing it first lets the panel snap to the closed position, then animate open again
  drag = null
  shell.drawerOpen.value = open
  dragging.value = false
  await nextTick()
  if (panel.value) panel.value.style.transform = ''
  haptic('medium')
}

const onDismiss = () => shell.closeDrawer()
onMounted(() => {
  window.addEventListener(DISMISS_OVERLAYS, onDismiss)
  document.addEventListener('touchstart', onTouchStart, { passive: true })
  document.addEventListener('touchmove', onTouchMove, { passive: false })
  document.addEventListener('touchend', onTouchEnd, { passive: true })
  // ios sends touchcancel when it takes the finger over: a drag left armed would hit the next finger
  document.addEventListener('touchcancel', cancelDrag, { passive: true })
})
onBeforeUnmount(() => {
  window.removeEventListener(DISMISS_OVERLAYS, onDismiss)
  document.removeEventListener('touchstart', onTouchStart)
  document.removeEventListener('touchmove', onTouchMove)
  document.removeEventListener('touchend', onTouchEnd)
  document.removeEventListener('touchcancel', cancelDrag)
  document.removeEventListener('keydown', onKeydown)
})
</script>

<template>
  <a href="#main-content" class="skip-link">{{ t('accessibility.skip_to_main') }}</a>
  <div class="app-shell flex overflow-hidden h-app">
    <div id="sidebar-nav" ref="panel" :inert="drawerAway" :class="['drawer-panel', { 'drawer-open': shell.drawerOpen.value, 'drawer-dragging': dragging }]">
      <Sidebar />
    </div>
    <div id="main-content" class="relative flex flex-1 overflow-hidden min-h-0 flex-col">
      <slot />
    </div>
  </div>
  <CommandPalette />
  <ShortcutsHelp v-model:open="shell.shortcutsOpen.value" />
  <PasskeyPrompt />
  <NotificationPrompt />
  <OfflineBanner />
</template>
