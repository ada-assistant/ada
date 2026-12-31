<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, useId } from 'vue'
import Button from '@/components/ui/Button.vue'
import Icon from '@/components/ui/Icon.vue'
import { useTrans } from '@/composables/useTrans'
import type { Approval } from '@/lib/events'

// terminal: the call runs on the owner's machine, and is decided there
const props = defineProps<{ approval: Approval; terminal?: boolean }>()
const emit = defineEmits<{ decide: [decision: 'approve' | 'deny', remember: boolean] }>()
const { t } = useTrans()
const busy = ref(false)
const detail = ref<HTMLElement | null>(null)
const detailId = `approval-detail-${useId()}`
const expanded = ref(false)
const overflowing = ref(false)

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

// only measurable while folded: once unfolded nothing clips, so the toggle must stay
function measure(): void {
  const el = detail.value
  if (el && !expanded.value) overflowing.value = el.scrollHeight > el.clientHeight + 1
}

let observer: ResizeObserver | undefined
onMounted(() => {
  measure()
  if (detail.value && typeof ResizeObserver !== 'undefined') {
    observer = new ResizeObserver(measure)
    observer.observe(detail.value)
  }
})
onBeforeUnmount(() => observer?.disconnect())

function decide(decision: 'approve' | 'deny', remember = false): void {
  busy.value = true
  emit('decide', decision, remember)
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

    <div v-if="args || approval.arguments_summary" class="mx-5">
      <div ref="detail" :id="detailId" :class="['rounded-lg bg-surface-2', !expanded && 'max-h-40 overflow-hidden', !expanded && overflowing && 'approval-fade']">
        <dl v-if="args" class="grid grid-cols-[auto_minmax(0,1fr)] gap-x-4 gap-y-1.5 px-4 py-3.5 text-meta">
          <template v-for="[key, value] in args" :key="key">
            <dt class="text-ink-secondary">{{ key }}</dt>
            <dd class="font-mono break-words whitespace-pre-wrap text-ink">{{ value }}</dd>
          </template>
        </dl>
        <pre v-else class="px-4 py-3.5 font-mono text-meta leading-relaxed break-words whitespace-pre-wrap text-ink">{{ approval.arguments_summary }}</pre>
      </div>
      <Button v-if="overflowing" variant="ghost" size="sm" class="mt-1" :aria-expanded="expanded" :aria-controls="detailId" @click="expanded = !expanded">
        {{ expanded ? t('tool_approval.show_less') : t('tool_approval.show_more') }}
        <Icon name="lucide:chevron-down" :class="['transition-transform', expanded && 'rotate-180']" />
      </Button>
    </div>

    <p v-if="terminal" class="flex items-center gap-2 px-5 pt-4 pb-[18px] text-meta text-ink-secondary"><Icon name="lucide:terminal" class="h-3.5 w-3.5 shrink-0" />{{ t('tool_approval.terminal_only') }}</p>
    <div v-else class="flex flex-col gap-2 px-5 pt-4 pb-[18px] sm:flex-row sm:flex-wrap sm:justify-end">
      <Button class="w-full sm:w-auto" data-haptic="success" :disabled="busy" @click="decide('approve')">{{ t('tool_approval.approve') }}</Button>
      <Button variant="tinted" class="w-full sm:w-auto" data-haptic="success" :disabled="busy" @click="decide('approve', true)">{{ t('tool_approval.remember') }}</Button>
      <Button variant="secondary" class="w-full sm:w-auto" data-haptic="warning" :disabled="busy" @click="decide('deny')">{{ t('tool_approval.deny') }}</Button>
    </div>
  </div>
</template>

<style scoped>
.approval-fade {
  -webkit-mask-image: linear-gradient(to bottom, #000 60%, transparent);
  mask-image: linear-gradient(to bottom, #000 60%, transparent);
}
</style>
