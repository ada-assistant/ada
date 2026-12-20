<script setup lang="ts">
import TraceLine from '@/components/ui/TraceLine.vue'
import { useTrans } from '@/composables/useTrans'

const { t } = useTrans()
</script>

<template>
  <div class="min-w-0" role="status">
    <TraceLine icon="lucide:loader-circle" spin status="running">{{ t('tool.activity.reasoning') }}…</TraceLine>
  </div>
</template>
