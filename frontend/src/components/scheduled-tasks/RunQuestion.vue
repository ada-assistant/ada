<script setup lang="ts">
import { onMounted, ref, useTemplateRef } from 'vue'
import { useRouter } from 'vue-router'
import { ApiError } from '@/api/client'
import Button from '@/components/ui/Button.vue'
import Icon from '@/components/ui/Icon.vue'
import Input from '@/components/ui/Input.vue'
import { useTrans } from '@/composables/useTrans'
import { useConversationStore } from '@/stores/conversation'
import { useToastStore } from '@/stores/toasts'

// a question about a result opens an ordinary conversation that quotes it: the task's own channel stays read-only
const props = defineProps<{ runId: number; autofocus?: boolean }>()
const { t } = useTrans()
const router = useRouter()
const store = useConversationStore()
const toasts = useToastStore()
const question = ref('')
const sending = ref(false)
const input = useTemplateRef<{ focus?: () => void; $el?: HTMLElement }>('input')

onMounted(() => {
  if (props.autofocus) (input.value?.$el?.querySelector('input') ?? input.value?.$el)?.focus?.()
})

async function ask(): Promise<void> {
  const message = question.value.trim()
  if (message === '' || sending.value) return
  sending.value = true
  try {
    const uuid = await store.send({ message, tier: null, reasoning: null, taskRunId: props.runId })
    if (uuid) await router.push(`/chat/${uuid}`)
  } catch (e) {
    toasts.error(e instanceof ApiError ? e.message : String(e))
  } finally {
    sending.value = false
  }
}
</script>

<template>
  <form data-run-question class="flex items-center gap-2" @submit.prevent="ask">
    <Input ref="input" v-model="question" class="min-w-0 flex-1" maxlength="2000" :placeholder="t('scheduled_task.ask_placeholder')" :aria-label="t('scheduled_task.ask_placeholder')" />
    <Button type="submit" data-ask :disabled="question.trim() === '' || sending" :aria-label="t('scheduled_task.ask_send')"><Icon name="lucide:send-horizontal" class="h-4 w-4" /></Button>
  </form>
</template>
