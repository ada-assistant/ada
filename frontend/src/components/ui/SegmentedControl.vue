<script setup lang="ts">
withDefaults(defineProps<{ as?: string; inline?: boolean }>(), { as: 'div', inline: false })
</script>

<template>
  <component :is="as" :class="['segmented-track', inline && 'segmented-track--inline']"><slot /></component>
</template>
