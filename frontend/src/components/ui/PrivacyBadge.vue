<script setup lang="ts">
import { computed } from 'vue'
import { useTrans } from '@/composables/useTrans'
import { cn } from '@/lib/cn'
import Icon from './Icon.vue'

// a serious attribute: always an icon and a label, never colour alone
const props = defineProps<{ level: 'public' | 'private'; label?: string; toggle?: boolean; toggleLabel?: string }>()
const emit = defineEmits<{ toggle: [] }>()
const { t } = useTrans()
const text = computed(() => props.label ?? t(`enum.privacy.${props.level}`))
const tone = computed(() => (props.level === 'private' ? 'bg-warning-soft text-warning-ink ring-warning-line' : 'text-ink-secondary ring-line-strong hover:bg-hover'))
const base = 'inline-flex h-5 shrink-0 items-center gap-1 rounded-md px-[7px] text-xs font-medium ring-1'
</script>

<template>
  <button v-if="toggle" type="button" :class="cn(base, tone)" :aria-label="toggleLabel ?? text" :title="text" @click="emit('toggle')">
    <Icon :name="level === 'private' ? 'lucide:lock' : 'lucide:globe'" class="h-3 w-3" />
    {{ text }}
  </button>
  <span v-else :class="cn(base, tone)">
    <Icon :name="level === 'private' ? 'lucide:lock' : 'lucide:globe'" class="h-3 w-3" />{{ text }}
  </span>
</template>
