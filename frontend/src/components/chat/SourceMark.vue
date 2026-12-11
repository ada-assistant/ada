<script setup lang="ts">
import { computed } from 'vue'
import { siteOf } from '@/lib/url'

const props = defineProps<{ source: { host?: string; reference: string }; overlap?: boolean }>()
const initial = computed(() => siteOf(props.source).charAt(0).toUpperCase())
</script>

<template>
  <span :class="['flex h-5 w-5 shrink-0 items-center justify-center rounded-full bg-field text-3xs font-semibold text-ink-secondary ring-1 ring-line-strong', overlap && '-ml-1.5']" aria-hidden="true">{{ initial }}</span>
</template>
