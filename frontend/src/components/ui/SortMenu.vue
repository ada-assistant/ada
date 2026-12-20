<script setup lang="ts" generic="T extends string">
import Button from './Button.vue'
import Icon from './Icon.vue'
import Menu from './Menu.vue'
import MenuOption from './menu/MenuOption.vue'
import MenuTrigger from './menu/MenuTrigger.vue'

// the icon says what the menu picks: the order by default, a filter when it is given another
withDefaults(defineProps<{ options: { value: T; label: string }[]; label: string; icon?: string }>(), { icon: 'lucide:arrow-up-down' })
const model = defineModel<T>({ required: true })
</script>

<template>
  <Menu panel-width="w-48" :label="label">
    <template #trigger>
      <MenuTrigger :as="Button" variant="ghost" size="icon" :aria-label="label" :title="label">
        <Icon :name="icon" class="h-[18px] w-[18px]" />
      </MenuTrigger>
    </template>
    <MenuOption v-for="option in options" :key="option.value" :label="option.label" :selected="option.value === model" @click="model = option.value" />
  </Menu>
</template>
