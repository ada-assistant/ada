<script setup lang="ts">
import { computed } from 'vue'
import Button from '@/components/ui/Button.vue'
import Icon from '@/components/ui/Icon.vue'
import Menu from '@/components/ui/Menu.vue'
import MenuItem from '@/components/ui/menu/MenuItem.vue'
import MenuTrigger from '@/components/ui/menu/MenuTrigger.vue'
import { useTrans } from '@/composables/useTrans'
import { readingMinutes, stepZoom, type Heading } from '@/lib/documentText'

/** The bar under a document, read or edited: its outline, how long it is, and the zoom of the page. */
const props = defineProps<{ words: number; headings: Heading[] }>()
const emit = defineEmits<{ go: [index: number] }>()
const zoom = defineModel<number>('zoom', { required: true })
const { t } = useTrans()

const minutes = computed(() => readingMinutes(props.words))
</script>

<template>
  <footer class="doc-status">
    <Menu v-if="headings.length > 1" :label="t('document.outline')" placement="top" align="start" panel-width="w-[280px]">
      <template #trigger>
        <MenuTrigger class="doc-status__button" :aria-label="t('document.outline')" :title="t('document.outline')">
          <Icon name="lucide:list-tree" class="h-4 w-4" />
          <span class="doc-status__label">{{ t('document.outline') }}</span>
        </MenuTrigger>
      </template>
      <MenuItem v-for="(heading, index) in headings" :key="index" :class="['doc-outline__item', `doc-outline__item--${heading.level}`]" @click="emit('go', index)">
        <span class="truncate">{{ heading.text }}</span>
      </MenuItem>
    </Menu>
    <span class="min-w-0 flex-1 truncate px-1.5">{{ t('document.words', { count: words }) }}<template v-if="minutes > 0"> · {{ t('document.reading', { minutes }) }}</template></span>
    <div class="flex shrink-0 items-center gap-0.5" role="group" :aria-label="t('canvas.toolbar')">
      <Button variant="ghost" size="icon" compact :disabled="zoom <= 0.5" :aria-label="t('canvas.zoom_out')" :title="t('canvas.zoom_out')" @click="zoom = stepZoom(zoom, -1)">
        <Icon name="lucide:minus" class="h-4 w-4" />
      </Button>
      <button type="button" class="canvas-tools__scale" :aria-label="t('canvas.actual_size')" :title="t('canvas.actual_size')" @click="zoom = 1">{{ t('canvas.percent', { value: Math.round(zoom * 100) }) }}</button>
      <Button variant="ghost" size="icon" compact :disabled="zoom >= 2" :aria-label="t('canvas.zoom_in')" :title="t('canvas.zoom_in')" @click="zoom = stepZoom(zoom, 1)">
        <Icon name="lucide:plus" class="h-4 w-4" />
      </Button>
    </div>
  </footer>
</template>
