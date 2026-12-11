<script setup lang="ts">
import { computed } from 'vue'
import Sheet from '@/components/ui/Sheet.vue'
import { keyLabels, useShortcuts } from '@/composables/useShortcuts'
import { useTrans } from '@/composables/useTrans'

const open = defineModel<boolean>('open', { required: true })
const { t } = useTrans()
const { shortcuts } = useShortcuts()

// straight from the registry, in the order the screen declared them: nothing to keep in step by hand
const rows = computed(() =>
  [...shortcuts.value]
    .reverse()
    .filter((shortcut) => !shortcut.hidden)
    .map((shortcut) => ({ id: shortcut.id, combos: [shortcut.keys].flat().map(keyLabels) })),
)
</script>

<template>
  <Sheet v-model:open="open" :title="t('shortcuts.title')">
    <dl class="flex flex-col gap-1 px-4 pb-4">
      <div v-for="row in rows" :key="row.id" class="flex items-center justify-between gap-4 py-1.5">
        <dt class="text-sm text-ink">{{ t(`shortcuts.${row.id}`) }}</dt>
        <dd class="flex shrink-0 items-center gap-2 text-caption text-ink-secondary">
          <template v-for="(combo, index) in row.combos" :key="index">
            <span v-if="index > 0">{{ t('shortcuts.or') }}</span>
            <span class="flex items-center gap-1">
              <kbd v-for="key in combo" :key="key" class="rounded-md border border-line-strong bg-surface-2 px-1.5 py-0.5 font-sans text-caption text-ink">{{ key }}</kbd>
            </span>
          </template>
        </dd>
      </div>
    </dl>
  </Sheet>
</template>
