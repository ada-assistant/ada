<script setup lang="ts">
import { computed } from 'vue'
import { Icon } from '@iconify/vue/offline'
import { iconsReady } from '@/lib/icons'

const props = defineProps<{ name: string }>()
// a loader that does not turn reads as frozen: every one of them spins, so no caller has to remember
const spins = computed(() => /^lucide:loader(-circle)?$/.test(props.name))
</script>

<template>
  <Icon v-if="iconsReady" :icon="name" :class="['inline-block h-[1em] w-[1em] shrink-0', spins && 'animate-spin motion-reduce:animate-none']" aria-hidden="true" />
  <span v-else :class="['inline-block h-[1em] w-[1em] shrink-0', spins && 'animate-spin motion-reduce:animate-none']" aria-hidden="true" />
</template>
