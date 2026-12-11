<script setup lang="ts">
import { useTrans } from '@/composables/useTrans'

const { t } = useTrans()
</script>

<template>
  <div role="status" aria-busy="true">
    <span class="sr-only">{{ t('common.loading') }}</span>
    <slot />
  </div>
</template>
