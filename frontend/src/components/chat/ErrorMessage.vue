<script setup lang="ts">
import { computed } from 'vue'
import Icon from '@/components/ui/Icon.vue'
import { useTrans } from '@/composables/useTrans'
import type { ChatMessage } from '@/lib/conversationReducer'
import { formatDayTime, formatTime } from '@/lib/dates'
import { useTiersStore } from '@/stores/tiers'

const props = defineProps<{ message: ChatMessage; scheduled: boolean }>()
const emit = defineEmits<{ regenerate: []; 'pick-model': [] }>()
const { t, locale } = useTrans()
const tiers = useTiersStore()

const canSwitch = computed(() => tiers.tiers.length > 1)
const time = computed(() => {
  if (!props.message.createdAt) return null
  return props.scheduled ? formatDayTime(props.message.createdAt, locale.value) : formatTime(props.message.createdAt, locale.value)
})
</script>

<template>
  <div class="min-w-0 rounded-lg" :id="message.id ? `message-${message.id}` : undefined">
    <p class="mb-2 flex items-center gap-1.5 text-meta font-semibold text-danger-ink">
      <Icon name="lucide:triangle-alert" class="h-4 w-4" />{{ t('chat.error.title') }}
    </p>
    <p class="text-body leading-relaxed break-words text-ink md:text-base">{{ message.content }}</p>
    <div v-if="message.showActions || time" class="mt-2 flex flex-wrap items-center gap-x-2">
      <template v-if="message.showActions && !scheduled">
        <button type="button" class="ada-inline-action ada-inline-action--danger" :title="t('common.retry')" @click="emit('regenerate')">
          <Icon name="lucide:refresh-cw" class="h-[15px] w-[15px]" />
          <span>{{ t('common.retry') }}</span>
        </button>
        <button v-if="canSwitch" type="button" class="ada-inline-action" :title="t('chat.error.retry_with_tier')" @click="emit('pick-model')">
          <Icon name="lucide:sparkles" class="h-[15px] w-[15px]" />
          <span>{{ t('chat.error.retry_with_tier') }}</span>
        </button>
      </template>
      <time v-if="time" :datetime="message.createdAt ?? undefined" class="ml-auto text-2xs text-ink-secondary">{{ time }}</time>
    </div>
  </div>
</template>
