<script setup lang="ts">
import { twMerge } from 'tailwind-merge'
import { type Component, type ComponentPublicInstance, inject, onBeforeUnmount, onMounted, useAttrs, useTemplateRef } from 'vue'
import { MENU_KEY } from './context'

const props = withDefaults(defineProps<{ as?: string | Component }>(), { as: 'button' })
const menu = inject(MENU_KEY)!
const attrs = useAttrs()
const el = useTemplateRef<HTMLElement | ComponentPublicInstance>('el')

// with a component for `as` the ref is its instance, not the element the menu measures
const element = () => (el.value instanceof HTMLElement ? el.value : ((el.value?.$el as HTMLElement | undefined) ?? null))

onMounted(() => menu.registerTrigger(element()))
onBeforeUnmount(() => menu.registerTrigger(null))
</script>

<template>
  <component
    :is="props.as"
    ref="el"
    :type="props.as === 'button' ? 'button' : undefined"
    aria-haspopup="menu"
    :aria-expanded="menu.open.value"
    :class="twMerge('press', attrs.class as string)"
    v-bind="{ ...attrs, class: undefined }"
    @click="menu.toggle()"
  >
    <slot />
  </component>
</template>
