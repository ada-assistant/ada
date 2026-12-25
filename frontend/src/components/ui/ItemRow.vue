<script setup lang="ts">
import { type Component } from 'vue'
import { cn } from '@/lib/cn'
import Icon from './Icon.vue'

defineOptions({ inheritAttrs: false })
// `as` is the interactive element (a RouterLink, a button); the <li> stays the list item and carries the actions
withDefaults(defineProps<{ title: string; meta?: string | null; icon?: string | null; muted?: boolean; as?: string | Component }>(), { as: 'div', muted: false })
// the separator is inset 12px, so it is a pseudo-element on the <li> rather than a divide-y border
</script>

<template>
  <li class="relative flex min-h-[52px] items-center not-first:before:absolute not-first:before:inset-x-3 not-first:before:top-0 not-first:before:h-px not-first:before:bg-line">
    <!-- a sibling too: a checkbox must not live inside a link -->
    <span v-if="$slots.leading" class="flex shrink-0 items-center pl-3"><slot name="leading" /></span>
    <component :is="as" v-bind="{ ...$attrs, class: undefined }" :class="cn('flex min-h-[52px] min-w-0 flex-1 items-center gap-3 rounded-lg py-2 pr-2 pl-3 text-ink', as !== 'div' && 'transition-colors hover:bg-hover', $attrs.class as string)">
      <Icon v-if="icon" :name="icon" class="h-[18px] w-[18px] shrink-0 text-ink-secondary" />
      <span class="min-w-0 flex-1">
        <span :class="['block truncate text-sm font-medium', muted && 'text-ink-secondary']">{{ title }}</span>
        <span v-if="meta || $slots.meta" class="text-xs text-ink-secondary max-sm:line-clamp-2 sm:block sm:truncate"><slot name="meta">{{ meta }}</slot></span>
      </span>
    </component>
    <!-- a sibling of the interactive element: a menu button must not live inside a link -->
    <span v-if="$slots.actions" class="flex shrink-0 items-center gap-0.5 pr-2"><slot name="actions" /></span>
  </li>
</template>
