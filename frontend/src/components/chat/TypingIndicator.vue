<script setup lang="ts">
import TraceLine from '@/components/ui/TraceLine.vue'
import { useTrans } from '@/composables/useTrans'
import AssistantSignature from './AssistantSignature.vue'

const { t } = useTrans()
</script>

<template>
  <div class="min-w-0" role="status">
    <AssistantSignature />
    <TraceLine icon="lucide:loader-circle" spin status="running">{{ t('tool.activity.reasoning') }}…</TraceLine>
  </div>
</template>
