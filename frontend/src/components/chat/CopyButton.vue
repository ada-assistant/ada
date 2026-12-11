<script setup lang="ts">
import { onBeforeUnmount, ref } from 'vue'
import Icon from '@/components/ui/Icon.vue'
import { useTrans } from '@/composables/useTrans'

// label: what is copied, when it is not a message
const props = defineProps<{ text: string; label?: string }>()
const { t } = useTrans()
const copied = ref(false)
let timer: ReturnType<typeof setTimeout> | undefined

async function copy(): Promise<void> {
  try {
    await navigator.clipboard.writeText(props.text)
  } catch {
    return
  }
  copied.value = true
  clearTimeout(timer)
  timer = setTimeout(() => (copied.value = false), 2000)
}
onBeforeUnmount(() => clearTimeout(timer))
</script>

<template>
  <button
    type="button"
    data-haptic
    class="ada-inline-action"
    :title="label ?? t('chat.assistant.copy_message')"
    @click="copy"
  >
    <Icon :name="copied ? 'lucide:check' : 'lucide:copy'" :class="['h-[15px] w-[15px]', copied && 'text-brand-ink']" />
    <span class="sr-only">{{ label ?? t('chat.assistant.copy') }}</span>
  </button>
</template>
