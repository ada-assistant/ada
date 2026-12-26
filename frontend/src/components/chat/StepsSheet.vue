<script setup lang="ts">
import { ref, watch } from 'vue'
import Sheet from '@/components/ui/Sheet.vue'
import { useTrans } from '@/composables/useTrans'
import type { Step } from '@/lib/events'
import AssistantSteps from './AssistantSteps.vue'

const props = defineProps<{ open: boolean; steps: Step[]; streaming: boolean }>()
const emit = defineEmits<{ 'update:open': [open: boolean] }>()
const { t } = useTrans()

// nothing is drawn for an answer nobody opened, and what was drawn stays for the sheet to close on
const opened = ref(false)
watch(
  () => props.open,
  (open) => {
    if (open) opened.value = true
  },
  { immediate: true },
)
</script>

<template>
  <Sheet :open="open" :title="t('chat.steps.title')" @update:open="(value) => emit('update:open', value)">
    <div v-if="opened" class="px-4 pt-1 pb-3">
      <AssistantSteps :steps="steps" :streaming="streaming" />
    </div>
  </Sheet>
</template>
