<script setup lang="ts">
import { type ComponentPublicInstance, nextTick, ref, useTemplateRef } from 'vue'
import { useTrans } from '@/composables/useTrans'
import Button from './Button.vue'
import Icon from './Icon.vue'

// on a phone the open field covers the whole toolbar (its positioned ancestor) rather than squeezing into it
defineProps<{ placeholder: string }>()
const model = defineModel<string>({ default: '' })
const { t } = useTrans()
const open = ref(false)
const input = useTemplateRef<HTMLInputElement>('input')
const opener = useTemplateRef<ComponentPublicInstance>('opener')

async function show(): Promise<void> {
  open.value = true
  await nextTick()
  input.value?.focus()
}

async function hide(): Promise<void> {
  model.value = ''
  open.value = false
  await nextTick()
  ;(opener.value?.$el as HTMLElement | undefined)?.focus()
}

function onBlur(): void {
  if (model.value.trim() === '') open.value = false
}
</script>

<template>
  <!-- no out-in: the field must exist in the tap that opens it, or iOS keeps the keyboard shut -->
  <Transition name="search-reveal">
  <div v-if="open || model !== ''" role="search" class="flex items-center gap-1 max-sm:absolute max-sm:inset-0 max-sm:z-10 max-sm:bg-surface sm:w-64">
    <div class="relative min-w-0 flex-1">
      <Icon name="lucide:search" class="pointer-events-none absolute top-1/2 left-3 h-4 w-4 -translate-y-1/2 text-ink-tertiary" />
      <input ref="input" v-model="model" type="search" autocomplete="off" :placeholder="placeholder" :aria-label="placeholder" class="field-control field-control--leading-icon" @keydown.esc="hide" @blur="onBlur" />
    </div>
    <Button variant="ghost" size="icon" :aria-label="t('common.close')" @click="hide"><Icon name="lucide:x" class="h-[18px] w-[18px]" /></Button>
  </div>
  <Button v-else ref="opener" variant="ghost" size="icon" :aria-label="placeholder" :title="placeholder" data-search-open @click="show">
    <Icon name="lucide:search" class="h-[18px] w-[18px]" />
  </Button>
  </Transition>
</template>
