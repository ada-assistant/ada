<script setup lang="ts">
import { useTemplateRef } from 'vue'
import { api, ApiError, call } from '@/api/client'
import Icon from '@/components/ui/Icon.vue'
import Menu from '@/components/ui/Menu.vue'
import MenuItem from '@/components/ui/menu/MenuItem.vue'
import MenuTrigger from '@/components/ui/menu/MenuTrigger.vue'
import { useTrans } from '@/composables/useTrans'
import { useToastStore } from '@/stores/toasts'

// the memory as a file to keep, and the way back in
const emit = defineEmits<{ imported: [] }>()
const { t } = useTrans()
const toasts = useToastStore()
const picker = useTemplateRef<HTMLInputElement>('picker')
const MAX_BYTES = 1_000_000

async function onPick(): Promise<void> {
  const file = picker.value?.files?.[0]
  if (picker.value) picker.value.value = ''
  if (!file) return
  if (file.size > MAX_BYTES) return toasts.error(t('memory.import.too_large'))

  let body: unknown
  try {
    body = JSON.parse(await file.text())
  } catch {
    return toasts.error(t('memory.import.invalid'))
  }

  try {
    const result = await call(api.POST('/api/web/memory/import', { body: body as never }))
    toasts.success(t('memory.import.done', result))
    emit('imported')
  } catch (e) {
    toasts.error(e instanceof ApiError ? e.message : String(e))
  }
}
</script>

<template>
  <Menu :label="t('memory.transfer')">
    <template #trigger>
      <MenuTrigger class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full text-ink-secondary hover:bg-hover pointer-coarse:h-11 pointer-coarse:w-11" :aria-label="t('memory.transfer')" :title="t('memory.transfer')">
        <Icon name="lucide:ellipsis" class="h-4 w-4" />
      </MenuTrigger>
    </template>
    <MenuItem as="a" href="/api/web/memory/export" download><Icon name="lucide:download" class="h-4 w-4 shrink-0" />{{ t('memory.export.label') }}</MenuItem>
    <MenuItem @click="picker?.click()"><Icon name="lucide:upload" class="h-4 w-4 shrink-0" />{{ t('memory.import.label') }}</MenuItem>
  </Menu>
  <input ref="picker" type="file" accept="application/json,.json" hidden @change="onPick" />
</template>
