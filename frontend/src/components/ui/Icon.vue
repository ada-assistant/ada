<script setup lang="ts">
import { Icon } from '@iconify/vue/offline'
import { iconsReady } from '@/lib/icons'

defineProps<{ name: string }>()
</script>

<template>
  <Icon v-if="iconsReady" :icon="name" class="inline-block h-[1em] w-[1em] shrink-0" aria-hidden="true" />
  <span v-else class="inline-block h-[1em] w-[1em] shrink-0" aria-hidden="true" />
</template>
