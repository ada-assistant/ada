<script setup lang="ts">
import Icon from './Icon.vue'

withDefaults(defineProps<{ open: boolean; collapsible?: boolean }>(), { collapsible: true })
const emit = defineEmits<{ 'update:open': [open: boolean] }>()
</script>

<template>
  <div class="min-w-0">
    <button v-if="collapsible" type="button" class="group/trace flex max-w-full items-center gap-1 rounded-md text-left pointer-coarse:min-h-11" :aria-expanded="open" @click="emit('update:open', !open)">
      <slot name="trigger" />
      <Icon name="lucide:chevron-right" :class="['h-3 w-3 shrink-0 text-ink-secondary transition-transform', open && 'rotate-90']" />
    </button>
    <slot v-else name="trigger" />
    <div v-if="collapsible && open" class="trace-fold">
      <!-- the rule sits under the centre of the 14px icon -->
      <div class="ml-[6px] border-l border-line pl-4">
        <div class="pt-2 pb-1"><slot /></div>
      </div>
    </div>
  </div>
</template>
