<script setup lang="ts">
import { nextTick, useTemplateRef, watch } from 'vue'
import { confirmState } from '@/composables/useConfirm'
import { useTrans } from '@/composables/useTrans'
import Button from './Button.vue'

const { t } = useTrans()
const dialog = useTemplateRef<HTMLDialogElement>('dialog')

watch(
  () => confirmState.open,
  async (open) => {
    await nextTick()
    if (open && !dialog.value?.open) dialog.value?.showModal()
  },
)

function answer(accepted: boolean): void {
  confirmState.open = false
  confirmState.resolve?.(accepted)
  confirmState.resolve = null
  dialog.value?.close()
}
</script>

<template>
  <dialog ref="dialog" class="modal confirm-dialog" @cancel.prevent="answer(false)" @click.self="answer(false)">
    <div class="modal-panel confirm-dialog-panel">
      <p class="confirm-dialog-message">{{ confirmState.message }}</p>
      <div class="confirm-dialog-actions">
        <Button variant="secondary" data-haptic="light" @click="answer(false)">{{ t('common.cancel') }}</Button>
        <Button :variant="confirmState.variant === 'danger' ? 'destructive' : 'primary'" :data-haptic="confirmState.variant === 'danger' ? 'error' : 'light'" @click="answer(true)">{{ confirmState.label ?? t('js.confirm.delete') }}</Button>
      </div>
    </div>
  </dialog>
</template>
