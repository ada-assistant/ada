<script setup lang="ts">
import { RouterLink } from 'vue-router'
import Icon from '@/components/ui/Icon.vue'
import { useTrans } from '@/composables/useTrans'

// the list a narrow screen lands on: one row per page
defineProps<{ sections: readonly { id: string; icon: string; label: string }[]; prefix: string; param?: string }>()
const { t } = useTrans()
</script>

<template>
  <ul class="overflow-hidden rounded-xl bg-field shadow-xs ring-1 ring-line">
    <li v-for="section in sections" :key="section.id" class="shadow-[0_-1px_0_var(--color-line)] first:shadow-none">
      <RouterLink :to="param ? { name: `${prefix}-section`, params: { [param]: section.id } } : { name: `${prefix}-${section.id}` }" class="flex h-12 items-center gap-3 px-4.5 text-body text-ink transition-colors hover:bg-hover pointer-coarse:h-14">
        <Icon :name="section.icon" class="h-4.5 w-4.5 text-ink-secondary" />
        <span class="flex-1">{{ t(section.label) }}</span>
        <Icon name="lucide:chevron-right" class="h-4 w-4 text-ink-tertiary" />
      </RouterLink>
    </li>
  </ul>
</template>
