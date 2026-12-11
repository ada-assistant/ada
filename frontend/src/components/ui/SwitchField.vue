<script setup lang="ts">
defineProps<{ id?: string; disabled?: boolean }>()
const model = defineModel<boolean>({ default: false })
</script>

<template>
  <span class="switch-track">
    <input :id="id" v-model="model" type="checkbox" class="switch-input" data-haptic="selection" :disabled="disabled" />
    <span class="switch-thumb" aria-hidden="true" />
  </span>
</template>
