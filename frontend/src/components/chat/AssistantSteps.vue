<script setup lang="ts">
import { ref } from 'vue'
import Badge from '@/components/ui/Badge.vue'
import TraceCollapsible from '@/components/ui/TraceCollapsible.vue'
import TraceLine from '@/components/ui/TraceLine.vue'
import { useTrans } from '@/composables/useTrans'
import { formatDuration } from '@/lib/dates'
import type { Step } from '@/lib/events'

const props = defineProps<{ steps: Step[]; streaming: boolean }>()
const { t, locale } = useTrans()

// past this length a detail no longer fits the line on a phone, so the step unfolds to show it whole
const LONG_DETAIL = 48
const manual = ref(new Map<number, boolean>())

// a step left open by a turn that is over (a stop, an old row) is not running any more
const status = (step: Step) => (step.ok === false ? 'error' : step.ended_at || !props.streaming ? undefined : 'running')
const hasChildren = (step: Step) => (step.children?.length ?? 0) > 0
const hasArguments = (step: Step) => (step.arguments?.length ?? 0) > 0
// the arguments already say it whole; an old step without them has only its detail
const longDetail = (step: Step) => !hasArguments(step) && (step.detail?.length ?? 0) > LONG_DETAIL
// a single site is the one the detail already names (a page that was read)
const sites = (step: Step) => ((step.hosts?.length ?? 0) > 1 ? (step.hosts as string[]) : [])
// a delegation shows what its sub-task is doing while it runs, then folds like the turn itself
const isOpen = (step: Step, index: number) => manual.value.get(index) ?? (hasChildren(step) && status(step) === 'running')

function duration(step: Step): string | undefined {
  if (!step.ended_at) return undefined
  const ms = Date.parse(step.ended_at) - Date.parse(step.started_at)
  return ms >= 1000 ? formatDuration(ms, locale.value) : undefined
}
</script>

<template>
  <ol class="flex flex-col gap-2 pointer-coarse:gap-0">
    <li v-for="(step, i) in steps" :key="i" class="min-w-0">
      <TraceCollapsible :open="isOpen(step, i)" :collapsible="longDetail(step) || hasArguments(step) || hasChildren(step) || sites(step).length > 0" @update:open="(open) => manual.set(i, open)">
        <template #trigger>
          <TraceLine :icon="step.icon" :status="status(step)" :description="duration(step)" class="pointer-coarse:min-h-11">
            <span :class="status(step) !== 'error' && 'text-ink'">{{ step.label }}</span>
            <template v-if="step.detail">&nbsp;{{ step.detail }}</template>
          </TraceLine>
        </template>
        <div class="flex flex-col gap-2">
          <p v-if="longDetail(step)" class="text-meta break-words whitespace-pre-wrap text-ink-secondary">{{ step.detail }}</p>
          <dl v-if="hasArguments(step)" class="text-meta flex flex-col gap-1">
            <div v-for="argument in step.arguments" :key="argument.name" class="min-w-0">
              <dt class="text-ink-secondary">{{ argument.name }}</dt>
              <dd class="break-words whitespace-pre-wrap text-ink">
                <template v-if="argument.value != null">{{ argument.value }}</template>
                <template v-else>{{ t('chat.assistant.step_argument_hidden') }}</template>
              </dd>
            </div>
          </dl>
          <ul v-if="sites(step).length > 0" class="flex flex-wrap gap-1.5">
            <li v-for="host in sites(step)" :key="host"><Badge>{{ host }}</Badge></li>
          </ul>
          <AssistantSteps v-if="step.children && hasChildren(step)" :steps="step.children" :streaming="streaming" />
        </div>
      </TraceCollapsible>
    </li>
  </ol>
</template>
