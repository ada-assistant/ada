<script setup lang="ts">
import { RouterLink } from 'vue-router'
import Icon from './Icon.vue'

// `href` is for what is not a page of the app (a file to open or download): it opens beside it
defineProps<{ title: string; to?: string | null; href?: string | null; download?: string | null; monogram?: string | null; icon?: string | null; description?: string | null; danger?: boolean }>()
</script>

<template>
  <div data-resource-card class="relative flex items-start gap-3 rounded-xl bg-field py-3 pr-2.5 pl-3.5 shadow-xs ring-1 transition hover:shadow-1" :class="danger ? 'ring-danger-line hover:ring-danger-ink' : 'ring-line hover:ring-line-strong'">
    <span v-if="icon" class="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-fill ring-1 ring-line">
      <Icon :name="icon" class="h-[18px] w-[18px] text-ink-secondary" />
    </span>
    <span v-else class="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-brand-soft text-meta font-semibold text-brand-ink ring-1 ring-brand-soft-hover select-none">{{ monogram }}</span>

    <div class="min-w-0 flex-1">
      <p class="truncate text-ui font-semibold text-ink">
        <!-- stretched link: the actions div comes after it in the DOM, so it paints on top with no
             z-index (a numeric one would trap this card's own fixed menu panel in a stacking context) -->
        <RouterLink v-if="to" :to="to" class="before:absolute before:inset-0 before:rounded-xl focus:outline-none focus-visible:before:ring-2 focus-visible:before:ring-brand">{{ title }}</RouterLink>
        <a v-else-if="href" :href="href" :download="download ?? undefined" :target="download ? undefined : '_blank'" rel="noopener" class="before:absolute before:inset-0 before:rounded-xl focus:outline-none focus-visible:before:ring-2 focus-visible:before:ring-brand">{{ title }}</a>
        <template v-else>{{ title }}</template>
      </p>
      <p v-if="description" class="truncate text-meta leading-[1.45] text-ink-secondary">{{ description }}</p>
      <!-- clipped: a separator that would open a wrapped line falls outside (.meta-row) -->
      <div v-if="$slots.meta" class="mt-1.5 overflow-x-clip">
        <div class="meta-row flex min-w-0 flex-wrap items-center gap-x-2 gap-y-1 text-xs tabular-nums text-ink-secondary"><slot name="meta" /></div>
      </div>
    </div>

    <div class="relative flex shrink-0 items-center gap-0.5"><slot name="actions" /></div>
  </div>
</template>
