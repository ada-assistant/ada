<script setup lang="ts">
import { nextTick, useTemplateRef, watch } from 'vue'
import Button from '@/components/ui/Button.vue'
import Input from '@/components/ui/Input.vue'
import { useTrans } from '@/composables/useTrans'

const props = defineProps<{ open: boolean; title: string | null }>()
const emit = defineEmits<{ 'update:open': [open: boolean]; save: [title: string] }>()
const { t } = useTrans()
const dialog = useTemplateRef<HTMLDialogElement>('dialog')
const value = defineModel<string>('value', { default: '' })

watch(
  () => props.open,
  async (open) => {
    if (open) value.value = props.title ?? ''
    await nextTick()
    if (open && !dialog.value?.open) {
      dialog.value?.showModal()
      dialog.value?.querySelector('input')?.select()
    } else if (!open && dialog.value?.open) dialog.value.close()
  },
  { immediate: true },
)

function submit(): void {
  const title = value.value.trim()
  emit('update:open', false)
  if (title !== '' && title !== props.title) emit('save', title)
}
</script>

<template>
  <dialog ref="dialog" class="modal confirm-dialog" @cancel.prevent="emit('update:open', false)" @click.self="emit('update:open', false)" @close="emit('update:open', false)">
    <form class="modal-panel confirm-dialog-panel bg-surface" @submit.prevent="submit">
      <p class="confirm-dialog-message">{{ t('sidebar.conversation.rename') }}</p>
      <div class="px-5">
        <Input v-model="value" maxlength="255" autocomplete="off" :aria-label="t('sidebar.conversation.rename')" />
      </div>
      <div class="confirm-dialog-actions">
        <Button type="button" variant="secondary" @click="emit('update:open', false)">{{ t('common.cancel') }}</Button>
        <Button type="submit" :disabled="value.trim() === ''">{{ t('common.save') }}</Button>
      </div>
    </form>
  </dialog>
</template>
