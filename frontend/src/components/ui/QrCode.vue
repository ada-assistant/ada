<script setup lang="ts">
import { shallowRef, watchEffect } from 'vue'

const props = defineProps<{ value: string; label: string }>()
const qr = shallowRef<{ size: number; path: string } | null>(null)

// drawn here, never by a remote service: the value is a secret
watchEffect(async () => {
  const value = props.value
  const { encode } = await import('uqr')
  const { size, data } = encode(value, { ecc: 'M', border: 2 })
  qr.value = { size, path: data.flatMap((row, y) => row.flatMap((dark, x) => (dark ? [`M${x} ${y}h1v1h-1z`] : []))).join('') }
})
</script>

<template>
  <!-- black on white whatever the theme: that is what a camera reads -->
  <svg v-if="qr" :viewBox="`0 0 ${qr.size} ${qr.size}`" role="img" :aria-label="label" shape-rendering="crispEdges" class="rounded-lg">
    <rect :width="qr.size" :height="qr.size" fill="#fff" />
    <path :d="qr.path" fill="#000" />
  </svg>
</template>
