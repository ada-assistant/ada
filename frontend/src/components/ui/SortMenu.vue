<script setup lang="ts" generic="T extends string">
import Button from './Button.vue'
import Icon from './Icon.vue'
import Menu from './Menu.vue'
import MenuOption from './menu/MenuOption.vue'
import MenuTrigger from './menu/MenuTrigger.vue'

defineProps<{ options: { value: T; label: string }[]; label: string }>()
const model = defineModel<T>({ required: true })
</script>

<template>
  <Menu panel-width="w-48" :label="label">
    <template #trigger>
      <MenuTrigger :as="Button" variant="ghost" size="icon" :aria-label="label" :title="label">
        <Icon name="lucide:arrow-up-down" class="h-[18px] w-[18px]" />
      </MenuTrigger>
    </template>
    <MenuOption v-for="option in options" :key="option.value" :label="option.label" :selected="option.value === model" @click="model = option.value" />
  </Menu>
</template>
