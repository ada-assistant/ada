<script setup lang="ts">
import { useAttrs } from 'vue'
import { cn } from '@/lib/cn'

defineOptions({ inheritAttrs: false })
const attrs = useAttrs()
</script>

<template>
  <div v-bind="{ ...attrs, class: undefined }" aria-hidden="true" :class="cn('animate-pulse rounded-lg bg-fill motion-reduce:animate-none', attrs.class as string)" />
</template>
