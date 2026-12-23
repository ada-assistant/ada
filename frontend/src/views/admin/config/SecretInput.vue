<script setup lang="ts">
import { computed } from 'vue'
import Input from '@/components/ui/Input.vue'
import { useTrans } from '@/composables/useTrans'
import { useAdminConfigStore } from '@/stores/adminConfig'

// a secret is written, never read: the field is always empty, and leaving it empty keeps what is stored
const props = defineProps<{ id: string; path: string | null }>()
const model = defineModel<string>({ default: '' })
const { t } = useTrans()
const store = useAdminConfigStore()
const stored = computed(() => props.path !== null && store.isSet(props.path))
</script>

<template>
  <Input :id="id" v-model="model" type="password" autocomplete="new-password" spellcheck="false" :placeholder="stored ? t('admin.config.secret_set') : t('admin.config.secret_unset')" />
</template>
