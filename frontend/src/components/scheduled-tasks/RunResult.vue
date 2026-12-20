<script setup lang="ts">
import { computed } from 'vue'
import AssistantMessage from '@/components/chat/AssistantMessage.vue'
import AssistantSteps from '@/components/chat/AssistantSteps.vue'
import ErrorMessage from '@/components/chat/ErrorMessage.vue'
import Markdown from '@/components/Markdown.vue'
import Banner from '@/components/ui/Banner.vue'
import Icon from '@/components/ui/Icon.vue'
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
    <div v-if="detail.run.status === 'silent'" data-silent class="flex flex-col gap-3">
      <p class="flex items-start gap-2 text-body text-ink"><Icon name="lucide:moon" class="mt-1 h-4 w-4 shrink-0 text-ink-secondary" />{{ detail.output }}</p>
      <AssistantSteps v-if="detail.steps.length > 0" :steps="(detail.steps as never)" :streaming="false" />
    </div>
    <ErrorMessage v-else-if="message?.error" :message="message" scheduled />
    <AssistantMessage v-else-if="message" :message="message" :is-last="false" scheduled />
    <template v-else>
      <Banner v-if="detail.run.status === 'failure'" tone="danger" icon="lucide:triangle-alert">{{ detail.run.error_message || t('scheduled_task.status.failed') }}</Banner>
      <Markdown v-else-if="detail.output" :source="detail.output" />
      <p v-else class="text-sm text-ink-tertiary">{{ t('scheduled_task.no_output') }}</p>
    </template>
  </div>
</template>
