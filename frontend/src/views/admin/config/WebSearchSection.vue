<script setup lang="ts">
import { ref } from 'vue'
import Banner from '@/components/ui/Banner.vue'
import Button from '@/components/ui/Button.vue'
import Field from '@/components/ui/Field.vue'
import FormSection from '@/components/ui/FormSection.vue'
import { confirm } from '@/composables/useConfirm'
import { useForm } from '@/composables/useForm'
import { useTrans } from '@/composables/useTrans'
import { useAdminConfigStore } from '@/stores/adminConfig'
import { useToastStore } from '@/stores/toasts'
import SecretInput from './SecretInput.vue'

const { t } = useTrans()
const store = useAdminConfigStore()
const toasts = useToastStore()
const form = useForm()
const key = ref('')

async function save(): Promise<void> {
  if (key.value === '') return
  if (await form.submit(() => store.save('web_search', { api_key: key.value }))) {
    key.value = ''
    toasts.success(t('admin.config.flash.saved'))
  }
}

async function remove(): Promise<void> {
  if (!(await confirm(t('admin.web_search.remove_confirm')))) return
  // an empty section is how a secret is taken away: an empty value would keep it
  if (await form.submit(() => store.save('web_search', {}))) toasts.success(t('admin.config.flash.deleted'))
}
</script>

<template>
  <FormSection as="form" :title="t('admin.tab.web-search')" :description="t('admin.web_search.help')" @submit.prevent="save">
    <Banner v-if="form.formError" tone="danger" icon="lucide:triangle-alert">{{ form.formError }}</Banner>
    <Field :label="t('admin.web_search.api_key')" for="web_search_key" :help="t('admin.config.secret_help')">
      <SecretInput id="web_search_key" v-model="key" path="web_search.api_key" />
    </Field>
    <template #footer>
      <Button v-if="store.isSet('web_search.api_key')" type="button" variant="ghost" @click="remove">{{ t('admin.web_search.remove') }}</Button>
      <Button type="submit" :disabled="key === '' || form.submitting">{{ t('common.save') }}</Button>
    </template>
  </FormSection>
</template>
