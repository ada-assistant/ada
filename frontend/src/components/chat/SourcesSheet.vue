<script setup lang="ts">
import { nextTick, ref, useTemplateRef, watch } from 'vue'
import Sheet from '@/components/ui/Sheet.vue'
import { useTrans } from '@/composables/useTrans'
import type { Source } from '@/lib/events'
import { hostOf, safeHttpUrl } from '@/lib/url'
import SourceMark from './SourceMark.vue'

const props = defineProps<{ open: boolean; sources: Source[]; highlight: number[] }>()
const emit = defineEmits<{ 'update:open': [open: boolean] }>()
const { t } = useTrans()

const list = useTemplateRef<HTMLElement>('list')
const flagged = ref<number[]>([])
let timer: ReturnType<typeof setTimeout> | undefined

const numberOf = (s: Source, i: number) => s.index ?? i + 1

// a chip that stood for several sources opens the sheet on them: bring the first into view and flag them for a moment
watch(
  () => props.open,
  async (open) => {
    if (!open || props.highlight.length === 0) return
    await nextTick()
    list.value?.querySelector<HTMLElement>(`#source-${props.highlight[0]}`)?.scrollIntoView({ block: 'nearest' })
    flagged.value = props.highlight
    clearTimeout(timer)
    timer = setTimeout(() => (flagged.value = []), 1500)
  },
)
</script>

<template>
  <Sheet :open="open" :title="t('chat.sources.title')" @update:open="(value) => emit('update:open', value)">
    <ul ref="list" class="surface-card mx-3 mb-3 divide-y divide-line overflow-hidden">
      <li v-for="(s, i) in sources" :id="`source-${numberOf(s, i)}`" :key="numberOf(s, i)" :class="['transition-colors', flagged.includes(numberOf(s, i)) && 'bg-fill']">
        <component
          :is="safeHttpUrl(s.reference) ? 'a' : 'div'"
          :href="safeHttpUrl(s.reference) ?? undefined"
          :target="safeHttpUrl(s.reference) ? '_blank' : undefined"
          rel="noopener noreferrer"
          class="state-layer flex items-center gap-3 px-4 py-3"
        >
          <SourceMark :source="s" />
          <span class="min-w-0 flex-1">
            <span class="block truncate text-body text-ink">{{ s.name || s.reference }}</span>
            <span class="block truncate text-meta text-ink-secondary">{{ s.host || hostOf(s.reference) }}</span>
          </span>
        </component>
      </li>
    </ul>
  </Sheet>
</template>
