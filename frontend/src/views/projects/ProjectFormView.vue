<script setup lang="ts">
import { computed, nextTick, onMounted, reactive, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { api, call } from '@/api/client'
import FormPage from '@/components/layout/FormPage.vue'
import Field from '@/components/ui/Field.vue'
import FormSection from '@/components/ui/FormSection.vue'
import Input from '@/components/ui/Input.vue'
import Textarea from '@/components/ui/Textarea.vue'
import { useForm } from '@/composables/useForm'
import { useTrans } from '@/composables/useTrans'
import { useSidebarStore } from '@/stores/sidebar'
import { useToastStore } from '@/stores/toasts'

const { t } = useTrans()
const route = useRoute()
const router = useRouter()
const toasts = useToastStore()
const sidebar = useSidebarStore()
const form = useForm()

const id = computed(() => (typeof route.params.id === 'string' ? route.params.id : null))
const values = reactive({ name: '', description: '', context: '', instructions: '' })
const loading = ref(id.value !== null)

onMounted(async () => {
  if (!id.value) return
  try {
    const { project } = await call(api.GET('/api/web/projects/{id}', { params: { path: { id: id.value } } }))
    Object.assign(values, { name: project.name, description: project.description ?? '', context: project.context ?? '', instructions: project.instructions ?? '' })
  } finally {
    loading.value = false
  }
  // the detail's "Modifier" links land on the field they are about
  if (/^#(context|instructions)$/.test(route.hash)) {
    await nextTick()
    document.getElementById(route.hash.slice(1))?.focus()
  }
})

async function submit(): Promise<void> {
  const body = { ...values }
  let target = id.value
  const ok = await form.submit(async () => {
    if (id.value) {
      await call(api.PUT('/api/web/projects/{id}', { params: { path: { id: id.value } }, body }))
    } else {
      const created = await call(api.POST('/api/web/projects', { body }))
      target = String(created.id)
    }
  })
  if (!ok) return
  toasts.success(t(id.value ? 'project.flash.updated' : 'project.flash.created'))
  await sidebar.load()
  await router.push({ name: 'project', params: { id: target } })
}
</script>

<template>
  <FormPage
    form-id="project-form"
    :parent-label="t('project.heading')"
    :parent-to="{ name: 'projects' }"
    :current="id ? t('project.edit') : t('project.new')"
    :title="id ? t('project.edit') : t('project.new')"
    :description="t('project.help')"
    :cancel-to="id ? `/projects/${id}` : '/projects'"
    :submit-label="id ? t('common.save') : t('project.create')"
    :submitting="form.submitting"
    :loading="loading"
    :form-error="form.formError"
    @submit="submit"
  >
    <FormSection :title="t('project.form.general')" :description="t('project.form.general_help')">
      <Field :label="t('form.project.name')" for="name" required :errors="form.fieldErrors('name')">
        <Input id="name" v-model="values.name" required maxlength="255" :placeholder="t('form.project.name_placeholder')" :invalid="form.fieldErrors('name').length > 0" />
      </Field>
      <Field :label="t('form.project.description')" for="description" :help="t('form.project.description_help')" :errors="form.fieldErrors('description')">
        <Input id="description" v-model="values.description" :invalid="form.fieldErrors('description').length > 0" />
      </Field>
    </FormSection>
    <FormSection :title="t('project.form.knows')" :description="t('project.form.knows_help')">
      <Field :label="t('form.project.context')" for="context" skeleton="textarea" :skeleton-rows="6" :errors="form.fieldErrors('context')">
        <Textarea id="context" v-model="values.context" :rows="6" />
      </Field>
    </FormSection>
    <FormSection :title="t('project.form.behaves')" :description="t('project.form.behaves_help')">
      <Field :label="t('form.project.instructions')" for="instructions" skeleton="textarea" :skeleton-rows="5" :errors="form.fieldErrors('instructions')">
        <Textarea id="instructions" v-model="values.instructions" :rows="5" />
      </Field>
    </FormSection>
  </FormPage>
</template>
