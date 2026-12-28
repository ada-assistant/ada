<script setup lang="ts">
import { ref, useTemplateRef } from 'vue'
import { api, ApiError, call } from '@/api/client'
import Button from '@/components/ui/Button.vue'
import Icon from '@/components/ui/Icon.vue'
import { useTrans } from '@/composables/useTrans'
import { DOCUMENT_ACCEPT, toFormData } from '@/lib/attachments'
import { useToastStore } from '@/stores/toasts'

/**
 * Puts documents of the user in their library, in a project or not. The server reads their text and refuses
 * the whole batch when one file cannot be taken.
 */
const props = withDefaults(defineProps<{ label: string; projectId?: number | null; variant?: 'primary' | 'ghost'; size?: 'sm' | 'md' }>(), { projectId: null, variant: 'primary', size: 'md' })
const emit = defineEmits<{ imported: [] }>()

const { t } = useTrans()
const toasts = useToastStore()
const input = useTemplateRef<HTMLInputElement>('input')
const busy = ref(false)

async function send(): Promise<void> {
  const files = [...(input.value?.files ?? [])]
  if (input.value) input.value.value = ''
  if (files.length === 0) return

  busy.value = true
  try {
    const body = { project_id: props.projectId ?? null }
    const { items } = await call(api.POST('/api/web/artifacts', { body, bodySerializer: () => toFormData(body, files) }))
    toasts.success(t('library.imported', { count: items.length }))
    emit('imported')
  } catch (e) {
    // a refused file is named on its own field, in the user's language
    toasts.error(e instanceof ApiError ? (e.violations.attachments?.[0] ?? e.message) : String(e))
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <Button :variant="variant" :size="size" :disabled="busy" @click="input?.click()"><Icon :name="busy ? 'lucide:loader-circle' : 'lucide:upload'" class="max-sm:hidden" />{{ label }}</Button>
  <input ref="input" type="file" multiple :accept="DOCUMENT_ACCEPT" class="hidden" :aria-label="label" data-import-input @change="send" />
</template>
