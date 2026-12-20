<script setup lang="ts">
import { computed, inject, ref } from 'vue'
import { RouterLink } from 'vue-router'
import ArtifactCard from '@/components/artifact/ArtifactCard.vue'
import Icon from '@/components/ui/Icon.vue'
import Markdown from '@/components/Markdown.vue'
import TraceCollapsible from '@/components/ui/TraceCollapsible.vue'
import TraceLine from '@/components/ui/TraceLine.vue'
import { useTrans } from '@/composables/useTrans'
import { ARTIFACT_PANEL, artifactsOf } from '@/lib/artifacts'
import { type ChatMessage, currentStep } from '@/lib/conversationReducer'
import type { Source } from '@/lib/events'
import { formatDayTime, formatDuration, formatTime } from '@/lib/dates'
import { type CitationSource, citedSources } from '@/lib/markdownCitations'
import { safeHttpUrl, siteOf } from '@/lib/url'
import { useTiersStore } from '@/stores/tiers'
import AssistantSignature from './AssistantSignature.vue'
import AssistantSteps from './AssistantSteps.vue'
import CitationCard from './CitationCard.vue'
import CopyButton from './CopyButton.vue'
import MediaGallery from './MediaGallery.vue'
import SourcesSheet from './SourcesSheet.vue'
import SourceStack from './SourceStack.vue'

const props = withDefaults(defineProps<{ message: ChatMessage; isLast: boolean; scheduled: boolean; schedulable?: boolean }>(), { schedulable: false })
const emit = defineEmits<{ regenerate: [] }>()
const { t, locale } = useTrans()
const tiers = useTiersStore()

const current = computed(() => (props.message.streaming ? currentStep(props.message) : null))
const running = computed(() => current.value !== null)
// nothing streamed yet and no tool running: the model is thinking
const thinking = computed(() => props.message.streaming && !running.value && !props.message.content)
const active = computed(() => running.value || thinking.value)
// local and per answer: unfolded by default only while a tool runs
const manual = ref<boolean | null>(null)
const expanded = computed(() => manual.value ?? running.value)

const media = computed(() => props.message.steps.flatMap((s) => s.media ?? []))
const artifacts = computed(() => artifactsOf(props.message.steps))
const artifactPanel = inject(ARTIFACT_PANEL, null)

const usedSources = computed(() => citedSources(props.message.content, props.message.sources))
const numberOf = (source: Source) => source.index ?? props.message.sources.indexOf(source) + 1
// only what the answer cites becomes a chip: a source it merely read has no marker to turn into one
const citationSources = computed(() => new Map<number, CitationSource>(usedSources.value.map((s) => [numberOf(s), { url: safeHttpUrl(s.reference), site: siteOf(s) }])))

const sheetOpen = ref(false)
const highlight = ref<number[]>([])
function openSources(numbers: number[] = []): void {
  highlight.value = numbers
  preview.value = null
  sheetOpen.value = true
}

const preview = ref<{ source: Source; anchor: DOMRect } | null>(null)
function previewCitation(n: number | null, anchor?: DOMRect): void {
  const source = n === null ? undefined : usedSources.value.find((s) => numberOf(s) === n)
  preview.value = source && anchor ? { source, anchor } : null
}

// the label already ends in an ellipsis for some tools ("En cours…"): never print two
const ongoing = (label: string) => (label.endsWith('…') ? label : `${label}…`)

const summary = computed(() => {
  if (current.value) return ongoing(current.value.label)
  if (thinking.value) return ongoing(t('tool.activity.reasoning'))
  const count = props.message.steps.length
  const failed = props.message.steps.filter((s) => s.ok === false).length
  return failed > 0 ? t('chat.assistant.steps_failed', { count, failed }) : t('chat.assistant.steps', { count })
})

const duration = computed(() => {
  const ms = props.message.durationMs
  return props.message.streaming || ms === null ? undefined : formatDuration(ms, locale.value)
})

// the tier that answered and how hard it thought; a tier since removed from the configuration keeps its name
const answeredBy = computed(() => {
  if (!props.message.model) return null
  const tier = tiers.byName(props.message.model)
  const mode = tier?.reasoning?.find((m) => m.name === props.message.reasoningMode)
  return [tier?.label ?? props.message.model, mode?.label].filter(Boolean).join(' · ')
})

const time = (iso: string) => formatTime(iso, locale.value)
</script>

<template>
  <div class="min-w-0" :id="message.id ? `message-${message.id}` : message.streamId ? `assistant-stream-${message.streamId}` : undefined">
    <AssistantSignature>
      <span v-if="scheduled && message.createdAt">· {{ formatDayTime(message.createdAt, locale) }}</span>
    </AssistantSignature>

    <TraceCollapsible v-if="message.steps.length > 0 || active" class="mb-3" :open="expanded" :collapsible="message.steps.length > 0" @update:open="(open) => (manual = open)">
      <template #trigger>
        <TraceLine :icon="active ? 'lucide:loader-circle' : 'lucide:list-checks'" :spin="active" :status="active ? 'running' : undefined" :description="duration">{{ summary }}</TraceLine>
      </template>
      <AssistantSteps :steps="message.steps" :streaming="message.streaming" />
    </TraceCollapsible>

    <Markdown v-if="message.content" :source="message.content" :streaming="message.streaming" :sources="citationSources" @cite="openSources" @preview="previewCitation" />
    <!-- reasoning-only turn: the trace itself is never shown, but the turn must not silently vanish -->
    <p v-else-if="message.hasReasoning && !message.streaming" class="text-xs text-ink-secondary italic">
      {{ message.reasoningFallback === 'length' ? t('chat.assistant.reasoning_length_fallback') : t('chat.assistant.reasoning_only_fallback') }}
    </p>
    <CitationCard v-if="preview" :source="preview.source" :anchor="preview.anchor" @close="preview = null" />

    <div v-if="artifacts.length > 0" class="mt-3 flex flex-col gap-2">
      <ArtifactCard v-for="artifact in artifacts" :key="artifact.id" :artifact="artifact" :active="artifactPanel?.openId.value === artifact.id" @open="artifactPanel?.open" />
    </div>
    <MediaGallery v-if="media.length > 0" :media="media" />

    <div v-if="message.showActions || !message.streaming" class="mt-2 flex flex-wrap items-center gap-x-1 gap-y-1">
      <CopyButton :text="message.content" />
      <button v-if="isLast && !scheduled" type="button" data-haptic class="ada-inline-action" :title="t('chat.assistant.regenerate')" @click="emit('regenerate')">
        <Icon name="lucide:refresh-cw" class="h-[15px] w-[15px]" />
        <span class="sr-only">{{ t('chat.assistant.regenerate') }}</span>
      </button>
      <!-- the last answer is where "I want this every morning" comes to mind: the task is drafted from the request that produced it -->
      <RouterLink v-if="schedulable && isLast && message.id && !message.error" :to="{ name: 'scheduled-task-new', query: { from_message: message.id } }" data-haptic class="ada-inline-action" data-schedule :title="t('chat.schedule_action')">
        <Icon name="lucide:calendar-clock" class="h-[15px] w-[15px]" />
        <span class="sr-only">{{ t('chat.schedule_action') }}</span>
      </RouterLink>
      <SourceStack v-if="usedSources.length > 0" :sources="usedSources" @open="openSources()" />
      <SourcesSheet v-model:open="sheetOpen" :sources="usedSources" :highlight="highlight" />
      <span class="ml-auto flex min-w-0 items-center gap-1.5 text-2xs text-ink-secondary">
        <span v-if="answeredBy" class="truncate">{{ answeredBy }}</span>
        <span v-if="answeredBy && message.createdAt" aria-hidden="true">·</span>
        <time v-if="message.createdAt" :datetime="message.createdAt" class="shrink-0">{{ time(message.createdAt) }}</time>
      </span>
    </div>
  </div>
</template>
