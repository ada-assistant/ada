<script setup lang="ts">
import { twMerge } from 'tailwind-merge'
import { inject, onBeforeUnmount, onMounted, ref } from 'vue'
import { MENU_KEY } from './context'

const props = withDefaults(defineProps<{ id: string; panelWidth?: string; label?: string }>(), { panelWidth: 'w-[220px]' })
const menu = inject(MENU_KEY)!
const el = ref<HTMLElement | null>(null)

onMounted(() => menu.registerSubPanel(props.id, el.value))
onBeforeUnmount(() => menu.registerSubPanel(props.id, null))
</script>

<template>
  <div
    :id="id"
    ref="el"
    role="menu"
    :aria-label="label"
    :class="[twMerge('native-menu z-50', panelWidth), { hidden: menu.openSub.value !== id }]"
    :style="menu.openSub.value === id ? menu.subStyle.value : {}"
  >
    <slot />
  </div>
</template>
