<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { useTrans } from '@/composables/useTrans'
import Button from './Button.vue'
import Icon from './Icon.vue'
import Input from './Input.vue'

defineProps<{ label: string; maxlength?: number; busy?: boolean }>()
const emit = defineEmits<{ save: []; cancel: [] }>()
const model = defineModel<string>({ required: true })
const { t } = useTrans()
const input = ref<InstanceType<typeof Input> | null>(null)

onMounted(() => (input.value?.$el as HTMLElement | undefined)?.querySelector('input')?.focus())
</script>

<template>
  <form class="flex items-center gap-1.5" @submit.prevent="emit('save')" @keydown.esc.stop="emit('cancel')">
    <Input ref="input" v-model="model" compact type="text" :maxlength="maxlength" :aria-label="label" class="min-w-0 flex-1" />
    <Button type="button" variant="ghost" size="icon" :aria-label="t('common.cancel')" @click="emit('cancel')"><Icon name="lucide:x" class="h-4 w-4" /></Button>
    <Button type="submit" variant="ghost" size="icon" :aria-label="t('common.save')" :disabled="busy"><Icon name="lucide:check" class="h-4 w-4" /></Button>
  </form>
</template>
