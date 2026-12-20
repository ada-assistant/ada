<script setup lang="ts">
import Icon from '@/components/ui/Icon.vue'
import { useTrans } from '@/composables/useTrans'
import { artifactIcon } from '@/lib/artifacts'
import type { ArtifactRef } from '@/lib/events'

defineProps<{ artifact: ArtifactRef; active?: boolean }>()
const emit = defineEmits<{ open: [id: string] }>()
const { t } = useTrans()
</script>

<template>
  <button
    type="button"
    data-haptic
    :aria-label="t('artifact.open', { title: artifact.title })"
    :aria-pressed="active"
    :class="['surface-card press state-layer flex w-full max-w-md items-center gap-3 px-3 py-2.5 text-left text-ink', active && 'ring-2 ring-brand']"
    @click="emit('open', artifact.id)"
  >
    <span class="grid h-9 w-9 shrink-0 place-items-center rounded-lg bg-brand-soft text-brand-ink"><Icon :name="artifactIcon(artifact.type)" class="h-[18px] w-[18px]" /></span>
    <span class="flex min-w-0 flex-1 flex-col">
      <span class="truncate text-body font-medium">{{ artifact.title }}</span>
      <span class="text-2xs text-ink-secondary">{{ t(`artifact.type.${artifact.type}`) }} · {{ t('artifact.version', { number: artifact.version }) }}</span>
    </span>
    <Icon name="lucide:panel-right-open" class="h-4 w-4 shrink-0 text-ink-secondary" />
  </button>
</template>
