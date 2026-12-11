<script setup lang="ts">
import type { ApiError } from '@/api/client'
import { useTrans } from '@/composables/useTrans'
import Button from './Button.vue'
import EmptyState from './EmptyState.vue'

defineProps<{ error: ApiError }>()
defineEmits<{ retry: [] }>()
const { t } = useTrans()
</script>

<template>
  <EmptyState icon="lucide:triangle-alert" :title="t('common.load_error')" :description="error.message">
    <template #action><Button variant="secondary" @click="$emit('retry')">{{ t('common.retry') }}</Button></template>
  </EmptyState>
</template>
