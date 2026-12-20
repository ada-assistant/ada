<script setup lang="ts">
import { computed } from 'vue'
import AssistantMessage from '@/components/chat/AssistantMessage.vue'
import ErrorMessage from '@/components/chat/ErrorMessage.vue'
import Markdown from '@/components/Markdown.vue'
import Banner from '@/components/ui/Banner.vue'
import { useTrans } from '@/composables/useTrans'
import type { components } from '@/api/schema'
import { fromResource } from '@/lib/conversationReducer'

type Detail = components['schemas']['ScheduledTaskRunDetailResource']

const props = defineProps<{ detail: Detail }>()
const { t } = useTrans()

// the bubble the run wrote, drawn as the chat draws it; a run from before the link has only its text
const message = computed(() => (props.detail.message ? fromResource(props.detail.message) : null))
</script>

<template>
  <div data-run-result>
    <ErrorMessage v-if="message?.error" :message="message" scheduled />
    <AssistantMessage v-else-if="message" :message="message" :is-last="false" scheduled />
    <template v-else>
      <Banner v-if="detail.run.status === 'failure'" tone="danger" icon="lucide:triangle-alert">{{ detail.run.error_message || t('scheduled_task.status.failed') }}</Banner>
      <Markdown v-else-if="detail.output" :source="detail.output" />
      <p v-else class="text-sm text-ink-tertiary">{{ t('scheduled_task.no_output') }}</p>
    </template>
  </div>
</template>
