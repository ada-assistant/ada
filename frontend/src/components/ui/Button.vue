<script setup lang="ts">
import { cva } from 'class-variance-authority'
import { type Component, computed, useAttrs } from 'vue'
import { cn } from '@/lib/cn'

defineOptions({ inheritAttrs: false })
const props = withDefaults(
  defineProps<{
    variant?: 'primary' | 'secondary' | 'ghost' | 'tinted' | 'danger' | 'destructive'
    size?: 'sm' | 'md' | 'icon'
    as?: string | Component
    // squares the button off below `sm` for the icon + hidden-label pairing of listings' primary action
    collapse?: boolean
    // fully rounded: the sidebar's "new conversation"
    pill?: boolean
    block?: boolean
    // a 28px icon button, for a toolbar that cannot spare the 32px one
    compact?: boolean
  }>(),
  { variant: 'primary', size: 'md', as: 'button', collapse: false, pill: false, block: false, compact: false },
)
const attrs = useAttrs()

// a text button is always md; sm is the ghost's, for a tertiary action alone in a row
const size = computed(() => (props.size === 'sm' && props.variant !== 'ghost' ? 'md' : props.size))

const buttonStyle = cva(
  'press inline-flex shrink-0 items-center justify-center whitespace-nowrap font-medium transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-brand disabled:pointer-events-none disabled:opacity-[.45]',
  {
    variants: {
      variant: {
        primary: 'bg-brand text-on-brand shadow-[inset_0_0_0_1px_var(--color-brand-solid-edge),inset_0_1px_0_rgb(255_255_255/0.14)] hover:bg-brand-hover active:bg-brand-active',
        secondary: 'bg-field text-ink shadow-xs ring-1 ring-inset ring-line-strong hover:bg-hover',
        ghost: 'text-ink-secondary hover:bg-hover hover:text-ink',
        tinted: 'bg-brand-soft text-brand-ink hover:bg-brand-soft-hover',
        danger: 'bg-danger-soft text-danger-ink hover:bg-danger-soft-hover',
        destructive: 'bg-danger-solid text-white hover:bg-danger-solid-hover',
      },
      size: {
        sm: 'h-7 gap-1 rounded-md px-2.5 text-meta font-medium pointer-coarse:h-11 [&_svg]:size-3.5',
        md: 'h-9 gap-1.5 rounded-lg px-3.5 text-sm font-medium pointer-coarse:h-11 [&_svg]:size-4',
        icon: 'h-8 w-8 rounded-lg pointer-coarse:h-11 pointer-coarse:w-11',
      },
      collapse: { true: '', false: '' },
      pill: { true: 'rounded-full!', false: '' },
      block: { true: 'w-full', false: '' },
      compact: { true: '', false: '' },
    },
    compoundVariants: [
      { collapse: true, size: 'sm', class: 'w-7 px-0 sm:w-auto sm:px-2.5' },
      { collapse: true, size: 'md', class: 'w-9 px-0 sm:w-auto sm:px-3.5' },
      { compact: true, size: 'icon', class: 'h-7 w-7 rounded-md' },
    ],
  },
)
</script>

<template>
  <component
    :is="as"
    :type="as === 'button' ? 'button' : undefined"
    v-bind="{ ...attrs, class: undefined }"
    :class="cn(buttonStyle({ variant: props.variant, size, collapse: props.collapse, pill: props.pill, block: props.block, compact: props.compact }), attrs.class as string)"
  >
    <slot />
  </component>
</template>
