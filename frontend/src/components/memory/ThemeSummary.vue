<script setup lang="ts">
import { computed } from 'vue'
import SegmentedControl from '@/components/ui/SegmentedControl.vue'
import SegmentedOption from '@/components/ui/SegmentedOption.vue'
import { useTrans } from '@/composables/useTrans'
import { formatDate } from '@/lib/dates'
import type { Audience, MemoryTheme } from '@/stores/memory'

const props = defineProps<{ theme: MemoryTheme }>()
const audience = defineModel<Audience>('audience', { required: true })
const { t, locale } = useTrans()

const isPublic = computed(() => audience.value === 'public')
const nothingPublic = computed(() => isPublic.value && !props.theme.facts.some((f) => f.privacy === 'public'))
const summary = computed(() => (isPublic.value ? props.theme.public_summary : props.theme.summary))
const synthesis = computed(() => (isPublic.value ? props.theme.public_synthesis : props.theme.synthesis))
const written = computed(() => (props.theme.synthesis_updated_at ? formatDate(props.theme.synthesis_updated_at, locale.value) : null))
const options = computed(() => [
  { value: 'private' as const, label: t('memory.summary.private_models') },
  { value: 'public' as const, label: t('memory.summary.public_models') },
])
</script>

<template>
  <section class="rounded-xl bg-fill p-4">
    <div class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2">
      <h3 class="text-body-sm font-semibold text-ink">{{ t('memory.summary.title') }}</h3>
      <SegmentedControl inline role="group" :aria-label="t('memory.summary.audience')" class="bg-fill-strong">
        <SegmentedOption v-for="option in options" :key="option.value" :active="audience === option.value" :aria-pressed="audience === option.value" @click="audience = option.value">{{ option.label }}</SegmentedOption>
      </SegmentedControl>
    </div>
    <p class="mt-1 text-caption text-ink-secondary">{{ t('memory.summary.help') }}</p>

    <p v-if="nothingPublic" class="mt-4 text-body-sm text-ink">{{ t('memory.summary.nothing_public') }}</p>
    <template v-else>
      <template v-if="summary">
        <h4 class="mt-4 text-caption font-medium text-ink-secondary">{{ t('memory.summary.at_start') }}</h4>
        <p class="mt-1 text-body text-ink">{{ summary }}</p>
      </template>
      <p v-if="theme.synthesis_stale" class="mt-3 text-body-sm text-ink-secondary">{{ t('memory.summary.rewriting') }}</p>
      <template v-else-if="synthesis">
        <div class="mt-4 flex flex-wrap items-baseline justify-between gap-x-3">
          <h4 class="text-caption font-medium text-ink-secondary">{{ t('memory.summary.on_open') }}</h4>
          <span v-if="written" class="text-caption text-ink-secondary">{{ t('memory.synthesis.written', { date: written }) }}</span>
        </div>
        <p class="mt-1 whitespace-pre-line text-body leading-[1.6] text-ink">{{ synthesis }}</p>
      </template>
      <p v-else-if="!summary" class="mt-3 text-body-sm text-ink-secondary">{{ t('memory.theme.summary_pending') }}</p>
    </template>
  </section>
</template>
