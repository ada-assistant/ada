<script setup lang="ts">
import { computed } from 'vue'
import Menu from '@/components/ui/Menu.vue'
import MenuTrigger from '@/components/ui/menu/MenuTrigger.vue'
import { useTrans } from '@/composables/useTrans'
import { formatCompact } from '@/lib/numbers'
import ContextGauge from './ContextGauge.vue'

// the header's context ring: a tap opens the figures, since a title is invisible on a phone
const props = defineProps<{ used: number; budget: number }>()
const { t, locale } = useTrans()

const label = computed(() => t('chat.composer.context', { percent: Math.round((props.used / props.budget) * 100), used: formatCompact(props.used, locale.value), budget: formatCompact(props.budget, locale.value) }))
</script>

<template>
  <Menu panel-width="w-[240px]" :label="label">
    <template #trigger>
      <MenuTrigger :aria-label="label" class="header-action flex shrink-0">
        <ContextGauge :used="used" :budget="budget" />
      </MenuTrigger>
    </template>
    <p class="px-3 py-2 text-meta leading-[1.45] text-ink-secondary">{{ label }}</p>
  </Menu>
</template>
