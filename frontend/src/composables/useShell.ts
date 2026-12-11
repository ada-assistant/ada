import { ref } from 'vue'
import type { RouteLocationRaw } from 'vue-router'

// shared by the page headers (hamburger) and the drawer
const drawerOpen = ref(false)
// set by the page header: a page with a back link swipes back instead of opening the drawer
const backTo = ref<RouteLocationRaw | null>(null)
const paletteOpen = ref(false)
const shortcutsOpen = ref(false)
// the scroll offset of the page body, read by the header to draw its edge
const scrollTop = ref(0)

export function useShell() {
  return {
    drawerOpen,
    backTo,
    openDrawer: () => (drawerOpen.value = true),
    closeDrawer: () => (drawerOpen.value = false),
    paletteOpen,
    scrollTop,
    openPalette: () => (paletteOpen.value = true),
    shortcutsOpen,
    openShortcuts: () => (shortcutsOpen.value = true),
  }
}
