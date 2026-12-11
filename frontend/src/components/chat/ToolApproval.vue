<script setup lang="ts">
import { computed, ref } from 'vue'
import Button from '@/components/ui/Button.vue'
import Icon from '@/components/ui/Icon.vue'
import { useTrans } from '@/composables/useTrans'
import type { Approval } from '@/lib/events'

const props = defineProps<{ approval: Approval }>()
const emit = defineEmits<{ decide: [decision: 'approve' | 'deny', remember: boolean] }>()
const { t } = useTrans()
const remember = ref(false)
const busy = ref(false)

const lines = (object: object): [string, string][] => Object.entries(object).map(([key, value]) => [key, typeof value === 'string' ? value : JSON.stringify(value)])

// the call's own arguments when the server sent them, else a summary that is a JSON object, as key / value
// lines; anything else (a command, a sentence, a summary cut mid-JSON) stays as it is
const args = computed<[string, string][] | null>(() => {
  const whole = props.approval.arguments
  if (whole && Object.keys(whole).length > 0) return lines(whole)
  const raw = props.approval.arguments_summary
  if (!raw) return null
  try {
    const parsed: unknown = JSON.parse(raw)
    return parsed === null || typeof parsed !== 'object' || Array.isArray(parsed) ? null : lines(parsed)
  } catch {
    return null
  }
})

function decide(decision: 'approve' | 'deny'): void {
  busy.value = true
  emit('decide', decision, decision === 'approve' && remember.value)
}
</script>

<template>
  <p v-if="approval.decision" :id="`approval-${approval.id}`" class="flex items-center gap-2 rounded-lg px-3 py-2 text-meta text-ink-secondary ring-1 ring-line">
    <Icon :name="approval.decision === 'approve' ? 'lucide:check' : 'lucide:x'" :class="['h-3.5 w-3.5 shrink-0', approval.decision === 'approve' ? 'text-success-ink' : 'text-danger-ink']" />
    <span class="font-medium text-ink">{{ approval.decision === 'approve' ? t('tool_approval.approved') : t('tool_approval.denied') }}</span>
    <span>· {{ approval.tool_label }}</span>
  </p>
  <div v-else :id="`approval-${approval.id}`" class="rounded-xl bg-field shadow-1 ring-1 ring-warning-line">
    <div class="flex items-center gap-3 px-5 pt-[18px] pb-4">
      <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-warning-soft"><Icon name="lucide:shield-alert" class="h-[18px] w-[18px] text-warning-ink" /></span>
      <div class="min-w-0 flex-1">
        <p class="text-xs font-medium text-warning-ink">{{ t('tool_approval.title') }}</p>
        <p class="truncate text-body font-semibold text-ink">{{ approval.tool_label }}</p>
      </div>
      <code class="hidden shrink-0 rounded-md bg-fill px-2 py-0.5 font-mono text-xs text-ink-secondary sm:block">{{ approval.tool_name }}</code>
    </div>

    <dl v-if="args" class="mx-5 grid grid-cols-[auto_minmax(0,1fr)] gap-x-4 gap-y-1.5 rounded-lg bg-surface-2 px-4 py-3.5 text-meta">
      <template v-for="[key, value] in args" :key="key">
        <dt class="text-ink-secondary">{{ key }}</dt>
        <dd class="font-mono break-words whitespace-pre-wrap text-ink">{{ value }}</dd>
      </template>
    </dl>
    <pre v-else-if="approval.arguments_summary" class="mx-5 rounded-lg bg-surface-2 px-4 py-3.5 font-mono text-meta leading-relaxed break-words whitespace-pre-wrap text-ink">{{ approval.arguments_summary }}</pre>

    <div class="flex flex-wrap items-center justify-between gap-x-4 gap-y-3 px-5 pt-4 pb-[18px]">
      <label class="flex cursor-pointer items-center gap-2 text-meta text-ink-secondary select-none">
        <input v-model="remember" type="checkbox" class="h-4 w-4 cursor-pointer" />
        <span>{{ t('tool_approval.remember') }}</span>
      </label>
      <div class="flex items-center gap-2">
        <Button data-haptic="success" :disabled="busy" @click="decide('approve')">{{ t('tool_approval.approve') }}</Button>
        <Button variant="secondary" data-haptic="warning" :disabled="busy" @click="decide('deny')">{{ t('tool_approval.deny') }}</Button>
      </div>
    </div>
  </div>
</template>
