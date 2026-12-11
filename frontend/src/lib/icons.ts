import { addCollection } from '@iconify/vue/offline'
import { ref } from 'vue'

export const iconsReady = ref(false)

// the whole Lucide set is its own chunk: icon names also come from PHP (tool metadata, presets,
// connectors), so a static subset could never cover them
export function loadIcons(): void {
  void import('@iconify-json/lucide/icons.json').then((collection) => {
    addCollection(collection.default as Parameters<typeof addCollection>[0])
    iconsReady.value = true
  })
}
