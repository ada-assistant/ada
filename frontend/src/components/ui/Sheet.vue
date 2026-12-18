<script setup lang="ts">
import { nextTick, useId, useTemplateRef, watch } from 'vue'
import { useTrans } from '@/composables/useTrans'
import Icon from './Icon.vue'

const props = defineProps<{ open: boolean; title: string }>()
const emit = defineEmits<{ 'update:open': [open: boolean] }>()

const { t } = useTrans()
const titleId = useId()
const dialog = useTemplateRef<HTMLDialogElement>('dialog')

// closed by hand, in the caller's own gesture: the dialog hands the focus back to what had it, and a caller that wants it
// elsewhere (the composer's textarea, to bring the keyboard back) can only move it after that has happened
function close(): void {
  if (dialog.value?.open) dialog.value.close()
}
// the close event of a dialog closed from here has already been answered by the emit
let dismissing = false
function dismiss(): void {
  dismissing = dialog.value?.open ?? false
  close()
  emit('update:open', false)
}
function onClose(): void {
  if (dismissing) dismissing = false
  else emit('update:open', false)
}
defineExpose({ close })

watch(
  () => props.open,
  async (open) => {
    await nextTick()
    if (open && !dialog.value?.open) dialog.value?.showModal()
    else if (!open && dialog.value?.open) dialog.value.close()
  },
  { immediate: true },
)
</script>

<template>
  <dialog ref="dialog" class="modal sheet" :aria-labelledby="titleId" @close="onClose" @click.self="dismiss">
    <div class="sheet-panel">
      <div class="sheet-header">
        <h2 :id="titleId" class="sheet-title">{{ title }}</h2>
        <button type="button" data-haptic="selection" class="sheet-close press" :aria-label="t('common.close')" @click="dismiss">
          <Icon name="lucide:x" class="h-4 w-4" />
        </button>
      </div>
      <slot />
    </div>
  </dialog>
</template>
