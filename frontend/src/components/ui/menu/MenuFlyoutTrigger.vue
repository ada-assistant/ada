<script setup lang="ts">
import { inject, onBeforeUnmount, onMounted, ref } from 'vue'
import Icon from '../Icon.vue'
import { MENU_KEY } from './context'
import MenuItem from './MenuItem.vue'

const props = defineProps<{ flyoutId: string; label: string; value?: string | null }>()
const menu = inject(MENU_KEY)!
const item = ref<InstanceType<typeof MenuItem> | null>(null)

onMounted(() => menu.registerSubTrigger(props.flyoutId, (item.value?.$el as HTMLElement) ?? null))
onBeforeUnmount(() => menu.registerSubTrigger(props.flyoutId, null))
</script>

<template>
  <MenuItem
    ref="item"
    :closes="false"
    class="justify-between gap-3"
    aria-haspopup="menu"
    :aria-expanded="menu.openSub.value === flyoutId"
    :aria-controls="flyoutId"
    @click="menu.toggleSub(flyoutId)"
    @mouseenter="menu.openSubOnHover(flyoutId)"
  >
    <span class="truncate">{{ label }}</span>
    <span class="flex shrink-0 items-center gap-1 text-ink-secondary">
      <span v-if="value" class="truncate text-xs">{{ value }}</span>
      <Icon name="lucide:chevron-right" class="h-4 w-4 shrink-0" />
    </span>
  </MenuItem>
</template>
