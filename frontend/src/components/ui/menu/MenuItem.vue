<script setup lang="ts">
import { cva } from 'class-variance-authority'
import { type Component, inject, useAttrs } from 'vue'
import { twMerge } from 'tailwind-merge'
import { MENU_KEY } from './context'

defineOptions({ inheritAttrs: false })
const props = withDefaults(defineProps<{ as?: string | Component; destructive?: boolean; closes?: boolean }>(), {
  as: 'button',
  destructive: false,
  closes: true,
})
const menu = inject(MENU_KEY)!
const attrs = useAttrs()

const style = cva('press flex min-h-8 w-full items-center gap-2 rounded-md px-2 py-1.5 text-sm', {
  variants: {
    destructive: {
      true: 'text-danger-ink hover:bg-danger-soft',
      false: 'text-ink hover:bg-hover',
    },
  },
})

function onClick(): void {
  if (props.closes) menu.close()
}
</script>

<template>
  <component
    :is="as"
    :type="as === 'button' ? 'button' : undefined"
    role="menuitem"
    data-haptic="selection"
    :class="twMerge(style({ destructive }), attrs.class as string)"
    v-bind="{ ...attrs, class: undefined }"
    @click="onClick"
    @mouseenter="(e: MouseEvent) => menu.closeSubOnHover(e.currentTarget as HTMLElement)"
  >
    <slot />
  </component>
</template>
