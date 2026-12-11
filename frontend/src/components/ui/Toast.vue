<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted } from 'vue'
import { useTrans } from '@/composables/useTrans'
import { cn } from '@/lib/cn'
import Button from './Button.vue'
import Icon from './Icon.vue'

const props = withDefaults(defineProps<{ variant?: 'success' | 'error' | 'info'; icon?: string | null; delay?: number }>(), {
  variant: 'info',
  delay: 5000,
})
const emit = defineEmits<{ dismiss: [] }>()
const { t } = useTrans()

// the card is neutral; the tone lives in the icon
const tone = { success: 'text-brand-ink', error: 'text-danger-ink', info: 'text-info-ink' }
const defaultIcon = { success: 'lucide:circle-check', error: 'lucide:triangle-alert', info: 'lucide:info' }
const iconName = computed(() => props.icon ?? defaultIcon[props.variant])

let timer: ReturnType<typeof setTimeout> | undefined
onMounted(() => {
  if (props.delay > 0) timer = setTimeout(() => emit('dismiss'), props.delay)
})
onBeforeUnmount(() => clearTimeout(timer))
</script>

<template>
  <div class="flex flex-wrap items-start gap-x-3 gap-y-2.5 rounded-xl bg-field py-3.5 pr-3.5 pl-4 text-ink shadow-3" role="status">
    <Icon :name="iconName" :class="cn('mt-0.5 h-[18px] w-[18px] shrink-0', tone[variant])" />
    <p class="min-w-0 flex-1 text-sm leading-5 font-medium"><slot /></p>
    <Button variant="ghost" size="icon" compact data-haptic :title="t('common.close')" :aria-label="t('common.close')" class="-my-1 -mr-1 text-ink-tertiary" @click="emit('dismiss')">
      <Icon name="lucide:x" class="h-4 w-4" />
    </Button>
  </div>
</template>
