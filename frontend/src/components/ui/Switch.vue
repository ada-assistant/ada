<script setup lang="ts">
defineProps<{ checked?: boolean }>()
</script>

<template>
  <span class="switch-track" :data-checked="checked ? 'true' : 'false'" aria-hidden="true"><span class="switch-thumb" /></span>
</template>
