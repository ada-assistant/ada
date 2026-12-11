<script setup lang="ts">
import Icon from './Icon.vue'
import Menu from './Menu.vue'
import MenuTrigger from './menu/MenuTrigger.vue'

defineProps<{ title: string; panelWidth?: string }>()
</script>

<template>
  <Menu :panel-width="panelWidth ?? 'w-[220px]'" class="-mt-1" :label="title">
    <template #trigger>
      <MenuTrigger :aria-label="title" class="flex h-7 w-7 items-center justify-center rounded-lg text-ink-tertiary transition-colors hover:bg-hover hover:text-ink pointer-coarse:h-11 pointer-coarse:w-11">
        <Icon name="lucide:ellipsis" class="h-4 w-4" />
      </MenuTrigger>
    </template>
    <slot />
  </Menu>
</template>
