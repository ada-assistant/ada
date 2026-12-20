<script setup lang="ts">
import { computed } from 'vue'
import { useTrans } from '@/composables/useTrans'
import Badge from './Badge.vue'
import Icon from './Icon.vue'

// anything that is neither "never run" nor a final outcome is a run in progress
const props = defineProps<{ status: 'never' | 'success' | 'failure' | 'running' | 'silent' | string | null | undefined }>()
const { t } = useTrans()
const kind = computed(() => (!props.status || props.status === 'never' ? 'never' : props.status === 'success' || props.status === 'failure' || props.status === 'silent' ? props.status : 'running'))
</script>

<template>
  <Badge v-if="kind === 'never'" variant="neutral">{{ t('scheduled_task.status.never_run') }}</Badge>
  <Badge v-else-if="kind === 'success'" variant="success"><Icon name="lucide:check" class="h-3 w-3" />{{ t('scheduled_task.status.success') }}</Badge>
  <Badge v-else-if="kind === 'silent'" variant="neutral"><Icon name="lucide:moon" class="h-3 w-3" />{{ t('scheduled_task.status.silent') }}</Badge>
  <Badge v-else-if="kind === 'failure'" variant="danger"><Icon name="lucide:x" class="h-3 w-3" />{{ t('scheduled_task.status.failed') }}</Badge>
  <Badge v-else variant="warning" dot pulse>{{ t('scheduled_task.status.running') }}</Badge>
</template>
