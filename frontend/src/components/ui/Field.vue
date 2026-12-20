<script setup lang="ts">
import { computed, inject, ref } from 'vue'
import { FORM_LOADING } from '@/lib/formLoading'
import Skeleton from './Skeleton.vue'

const props = withDefaults(defineProps<{
  label?: string
  for?: string
  required?: boolean
  help?: string | null
  errors?: string[]
  // a switch answers a question rather than filling a field, so its label stays on the same line
  inline?: boolean
  // what stands in for the control while the form loads: 'none' keeps a control the data does not fill
  skeleton?: 'input' | 'textarea' | 'segmented' | 'switch' | 'none'
  // a textarea's rows, so its placeholder takes the height the control will
  skeletonRows?: number
  // forced when the field waits on something else than the form (the models, the presets)
  loading?: boolean
}>(), { skeleton: undefined, skeletonRows: 4, loading: undefined })
const formLoading = inject(FORM_LOADING, ref(false))
const invalid = computed(() => (props.errors?.length ?? 0) > 0)
const kind = computed(() => props.skeleton ?? (props.inline ? 'switch' : 'input'))
const pending = computed(() => kind.value !== 'none' && (props.loading ?? formLoading.value))
// .field-control: 14px at 1.45, 7px padding and a 1px border, 84px at the least
const textareaStyle = computed(() => ({ minHeight: '84px', height: `calc(16px + ${props.skeletonRows} * 1.269rem)` }))
</script>

<template>
  <div :class="['field-row', invalid && 'field-row--invalid', inline && 'field-row--inline']">
    <template v-if="inline">
      <div class="field-row-main">
        <label v-if="label" :for="props.for" class="field-row-label">{{ label }}</label>
        <div class="field-row-control">
          <template v-if="pending">
            <Skeleton v-if="kind === 'textarea'" data-skeleton-control class="bg-fill-strong w-full" :style="textareaStyle" />
            <Skeleton v-else-if="kind === 'segmented'" data-skeleton-control class="bg-fill-strong h-8 w-full pointer-coarse:h-11" />
            <Skeleton v-else-if="kind === 'switch'" data-skeleton-control class="bg-fill-strong h-5 w-9 rounded-full" />
            <Skeleton v-else data-skeleton-control class="bg-fill-strong h-9 w-full pointer-coarse:h-11" />
          </template>
          <slot v-else />
        </div>
      </div>
    </template>
    <template v-else>
      <label v-if="label" :for="props.for" :class="['field-row-label', required && 'required']">{{ label }}</label>
      <div class="field-row-control">
          <template v-if="pending">
            <Skeleton v-if="kind === 'textarea'" data-skeleton-control class="bg-fill-strong w-full" :style="textareaStyle" />
            <Skeleton v-else-if="kind === 'segmented'" data-skeleton-control class="bg-fill-strong h-8 w-full pointer-coarse:h-11" />
            <Skeleton v-else-if="kind === 'switch'" data-skeleton-control class="bg-fill-strong h-5 w-9 rounded-full" />
            <Skeleton v-else data-skeleton-control class="bg-fill-strong h-9 w-full pointer-coarse:h-11" />
          </template>
          <slot v-else />
        </div>
    </template>
    <p v-if="help" class="field-row-help">{{ help }}</p>
    <ul v-if="invalid" class="field-row-errors" role="alert"><li v-for="error in errors" :key="error">{{ error }}</li></ul>
  </div>
</template>
