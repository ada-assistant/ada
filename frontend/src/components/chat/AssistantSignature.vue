<script setup lang="ts">
const markUrl = `url(${import.meta.env.BASE_URL}icons/logo.svg)`
</script>

<template>
  <div class="mb-2.5 flex flex-wrap items-center gap-x-2 gap-y-1.5 text-meta text-ink-secondary">
    <span class="ada-logo__mark text-brand-ink" :style="{ '--ada-mark-url': markUrl }" aria-hidden="true" />
    <span class="font-semibold text-ink">Ada</span>
    <slot />
  </div>
</template>
