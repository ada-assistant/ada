<script setup lang="ts">
import { computed, nextTick, ref, useTemplateRef } from 'vue'
import { RouterLink } from 'vue-router'
import Button from '@/components/ui/Button.vue'
import Icon from '@/components/ui/Icon.vue'
import { useTrans } from '@/composables/useTrans'
import type { ChatMessage } from '@/lib/conversationReducer'
import { formatDayTime, formatTime } from '@/lib/dates'
import { useConversationStore } from '@/stores/conversation'
import CopyButton from './CopyButton.vue'
import MediaGallery from './MediaGallery.vue'

const props = withDefaults(defineProps<{ message: ChatMessage; editable: boolean; schedulable?: boolean }>(), { schedulable: false })
const emit = defineEmits<{ edit: [content: string] }>()
const { t, locale } = useTrans()
const source = computed(() => useConversationStore().detail?.source_task ?? null)

const editing = ref(false)
const draft = ref('')
const textarea = useTemplateRef<HTMLTextAreaElement>('textarea')

function size(): void {
  const el = textarea.value
  if (!el) return
  el.style.height = 'auto'
  el.style.height = `${el.scrollHeight}px`
}

async function startEdit(): Promise<void> {
  draft.value = props.message.content
  editing.value = true
  await nextTick()
  const el = textarea.value
  el?.focus()
  el?.setSelectionRange(draft.value.length, draft.value.length)
  size()
}

function submit(): void {
  const content = draft.value.trim()
  editing.value = false
  // an empty or unchanged edit is a cancel
  if (content !== '' && content !== props.message.content) emit('edit', content)
}

function onKeydown(event: KeyboardEvent): void {
  if (event.key === 'Enter' && !event.shiftKey && !event.isComposing) {
    event.preventDefault()
    submit()
  } else if (event.key === 'Escape') {
    // taken: the same keystroke must not also stop the answer being generated
    event.preventDefault()
    editing.value = false
  }
}
</script>

<template>
  <div :id="message.id ? `message-${message.id}` : undefined" class="flex flex-col items-end gap-1.5 group">
    <p v-if="message.authorName" class="max-w-[85%] truncate px-1 text-meta text-ink-secondary" data-author>{{ message.authorName }}</p>
    <MediaGallery v-if="message.attachments.length > 0" :media="message.attachments" class="flex max-w-[85%] flex-col items-end" />

    <div
      v-if="message.content && !editing"
      class="max-w-[85%] rounded-[14px] rounded-br-[4px] bg-surface-2 px-4 py-2.5 text-body leading-normal text-ink break-words whitespace-pre-wrap"
    >{{ message.content }}</div>

    <!-- the task result this message asks about: folded, as text (third-party content), with a way back to the run -->
    <details v-if="message.quote" data-quote class="max-w-[85%] rounded-lg bg-fill px-3 py-2 text-meta text-ink-secondary ring-1 ring-line">
      <summary class="cursor-pointer font-medium text-ink">{{ t('chat.user.quote', { task: message.quote.task, date: formatDayTime(message.quote.date, locale) }) }}</summary>
      <pre class="mt-2 max-h-64 overflow-auto text-caption whitespace-pre-wrap break-words">{{ message.quote.text }}</pre>
      <RouterLink v-if="source" :to="{ name: 'scheduled-task-run', params: { id: source.task_id, runId: source.run_id } }" data-quote-link class="mt-2 inline-block font-medium text-brand-ink hover:underline">{{ t('chat.user.quote_open') }}</RouterLink>
    </details>

    <div v-if="editing" class="w-full max-w-[85%]">
      <textarea
        ref="textarea"
        v-model="draft"
        rows="2"
        :aria-label="t('chat.user.edit_message')"
        class="w-full resize-none rounded-[14px] rounded-br-[4px] border border-brand bg-surface-2 px-[15px] py-[9px] text-body leading-normal text-ink shadow-[0_0_0_3px_var(--color-brand-focus)] focus:outline-none"
        @input="size"
        @keydown="onKeydown"
      />
      <div class="mt-1.5 flex items-center justify-end gap-2">
        <Button variant="ghost" @click="editing = false">{{ t('common.cancel') }}</Button>
        <Button data-haptic @click="submit">{{ t('chat.user.send_edit') }}</Button>
      </div>
    </div>

    <div v-if="!editing && !message.pending" class="flex items-center gap-1 opacity-0 pointer-coarse:opacity-100 transition-opacity group-hover:opacity-100">
      <CopyButton :text="message.content" />
      <button
        v-if="editable"
        type="button"
        data-haptic
        class="ada-inline-action"
        data-edit
        :title="t('chat.user.edit_message')"
        @click="startEdit"
      >
        <Icon name="lucide:pencil" class="h-[15px] w-[15px]" />
        <span class="sr-only">{{ t('chat.user.edit_message') }}</span>
      </button>
      <RouterLink v-if="schedulable && message.id" :to="{ name: 'scheduled-task-new', query: { from_message: message.id } }" data-haptic class="ada-inline-action" data-schedule :title="t('chat.schedule_action')">
        <Icon name="lucide:calendar-clock" class="h-[15px] w-[15px]" />
        <span class="sr-only">{{ t('chat.schedule_action') }}</span>
      </RouterLink>
      <time v-if="message.createdAt" :datetime="message.createdAt" class="text-2xs text-ink-secondary">{{ formatTime(message.createdAt, locale) }}</time>
    </div>
  </div>
</template>
