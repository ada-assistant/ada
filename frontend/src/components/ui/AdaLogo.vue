<script setup lang="ts">
const markUrl = `url(${import.meta.env.BASE_URL}icons/logo.svg)`
</script>

<template>
  <span class="ada-logo">
    <span class="ada-logo__mark" :style="{ '--ada-mark-url': markUrl }" aria-hidden="true" />
    <span class="ada-logo__word">Ada</span>
  </span>
</template>
