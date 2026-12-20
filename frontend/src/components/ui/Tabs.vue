<script setup lang="ts" generic="T extends string">
import { computed, nextTick, useTemplateRef } from 'vue'
import Icon from './Icon.vue'
import Menu from './Menu.vue'
import MenuOption from './menu/MenuOption.vue'
import MenuTrigger from './menu/MenuTrigger.vue'

// two roots: a class or attribute from the caller has no single element to land on, so wrap the component instead
defineOptions({ inheritAttrs: false })
// both forms are rendered and CSS picks one: underlined tabs where there is room, one menu button on a phone
const props = defineProps<{ options: { value: T; label: string }[]; label: string }>()
const model = defineModel<T>({ required: true })
const list = useTemplateRef<HTMLElement>('list')
const current = computed(() => props.options.find((option) => option.value === model.value) ?? props.options[0])

async function step(event: KeyboardEvent): Promise<void> {
  const move = { ArrowRight: 1, ArrowLeft: -1 }[event.key]
  if (!move) return
  event.preventDefault()
  const index = props.options.findIndex((option) => option.value === model.value)
  model.value = props.options[(index + move + props.options.length) % props.options.length].value
  await nextTick()
  list.value?.querySelector<HTMLElement>('[aria-selected="true"]')?.focus()
}
</script>

<template>
  <div ref="list" role="tablist" :aria-label="label" class="hidden items-center gap-5 md:flex" @keydown="step">
    <button
      v-for="option in options"
      :key="option.value"
      type="button"
      role="tab"
      :aria-selected="option.value === model"
      :tabindex="option.value === model ? 0 : -1"
      class="relative h-9 whitespace-nowrap text-sm font-medium text-ink-secondary transition-colors after:absolute after:inset-x-0 after:bottom-0.5 after:h-0.5 after:rounded-full hover:text-ink focus:outline-none focus-visible:after:bg-brand aria-selected:text-ink aria-selected:after:bg-ink pointer-coarse:h-11"
      @click="model = option.value"
    >
      {{ option.label }}
    </button>
  </div>
  <Menu class="min-w-0 md:hidden" align="start" panel-width="w-56" :label="label">
    <template #trigger>
      <MenuTrigger class="flex h-9 max-w-full items-center gap-1.5 rounded-lg bg-fill pr-2.5 pl-3 text-sm font-medium text-ink transition-colors hover:bg-fill-strong pointer-coarse:h-11" :aria-label="`${label} : ${current.label}`">
        <span class="truncate">{{ current.label }}</span>
        <Icon name="lucide:chevron-down" class="h-4 w-4 shrink-0 text-ink-secondary" />
      </MenuTrigger>
    </template>
    <MenuOption v-for="option in options" :key="option.value" :label="option.label" :selected="option.value === model" @click="model = option.value" />
  </Menu>
</template>
