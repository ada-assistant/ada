<script setup lang="ts">
import Icon from '@/components/ui/Icon.vue'
import Menu from '@/components/ui/Menu.vue'
import MenuTrigger from '@/components/ui/menu/MenuTrigger.vue'

// the kebab of a detail page header (CardMenu is sized for a card corner)
defineProps<{ title: string }>()
</script>

<template>
  <Menu :label="title">
    <template #trigger>
      <MenuTrigger :aria-label="title" class="flex h-8 w-8 items-center justify-center rounded-lg text-ink-secondary transition-colors hover:bg-hover pointer-coarse:h-11 pointer-coarse:w-11">
        <Icon name="lucide:ellipsis" class="h-4 w-4" />
      </MenuTrigger>
    </template>
    <slot />
  </Menu>
</template>
