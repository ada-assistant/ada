<script setup lang="ts" generic="D extends Record<string, unknown>">
import { computed, ref, type Ref } from 'vue'
import Banner from '@/components/ui/Banner.vue'
import Button from '@/components/ui/Button.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import Field from '@/components/ui/Field.vue'
import FormSection from '@/components/ui/FormSection.vue'
import Icon from '@/components/ui/Icon.vue'
import Input from '@/components/ui/Input.vue'
import ItemList from '@/components/ui/ItemList.vue'
import ItemRow from '@/components/ui/ItemRow.vue'
import { confirm } from '@/composables/useConfirm'
import { useForm } from '@/composables/useForm'
import { useTrans } from '@/composables/useTrans'
import { asObject, useAdminConfigStore, type ConfigObject, type ConfigSection } from '@/stores/adminConfig'
import { useToastStore } from '@/stores/toasts'

// a section made of named entries (providers, models, tiers, SSO providers): a list, and one entry edited in place.
// The name is the key the rest of the configuration refers to, so it is chosen once and never renamed.
// (a slot prop cannot be called `name`: on <slot> that is the name of the slot itself)
const props = defineProps<{
  section: ConfigSection
  // the page already carries its title in the header bar
  description: string
  icon: string
  addLabel: string
  emptyLabel: string
  // the form's own shape of an entry, and back: `toEntry` throws an Error whose message is shown
  toDraft: (entry: ConfigObject, name: string | null) => D
  toEntry: (draft: D) => ConfigObject
  summary: (entry: ConfigObject, name: string) => string
  // the order of the entries is the order of the pickers
  sortable?: boolean
}>()

const { t } = useTrans()
const store = useAdminConfigStore()
const toasts = useToastStore()
const form = useForm()

const entries = computed(() => Object.entries(store.section(props.section)).map(([name, entry]) => ({ name, entry: asObject(entry) })))
// null: nothing open; '': a new entry; else the name of the entry being edited
const editing = ref<string | null>(null)
const name = ref('')
const draft = ref<D | null>(null) as Ref<D | null>

function open(target: string, entry: ConfigObject = {}): void {
  form.reset()
  editing.value = target
  name.value = target
  draft.value = props.toDraft(entry, target === '' ? null : target)
}

function close(): void {
  editing.value = null
  draft.value = null
}

async function write(next: ConfigObject, flash: string): Promise<boolean> {
  const ok = await form.submit(() => store.save(props.section, next))
  if (ok) toasts.success(flash)
  return ok
}

async function save(): Promise<void> {
  if (!draft.value) return
  let entry: ConfigObject
  try {
    entry = props.toEntry(draft.value)
  } catch (e) {
    form.formError = (e as Error).message
    return
  }
  const key = name.value.trim()
  if (editing.value === '' && key in store.section(props.section)) {
    form.formError = t('admin.config.name_taken')
    return
  }
  if (await write({ ...store.section(props.section), [key]: entry }, t('admin.config.flash.saved'))) close()
}

async function remove(target: string): Promise<void> {
  if (!(await confirm(t('admin.config.delete_confirm', { name: target })))) return
  const next = { ...store.section(props.section) }
  delete next[target]
  // a refusal (the entry is still referenced) is shown on the open form, or as a toast when none is
  if (!(await write(next, t('admin.config.flash.deleted'))) && editing.value === null && form.formError) toasts.error(form.formError)
  else if (editing.value === target) close()
}

async function move(index: number, by: number): Promise<void> {
  const names = entries.value.map((e) => e.name)
  const [moved] = names.splice(index, 1)
  names.splice(index + by, 0, moved)
  const current = store.section(props.section)
  await write(Object.fromEntries(names.map((n) => [n, current[n]])), t('admin.config.flash.saved'))
}
</script>

<template>
  <FormSection :description="description">
    <template #aside>
      <Button v-if="editing === null" @click="open('')"><Icon name="lucide:plus" class="max-sm:hidden" />{{ addLabel }}</Button>
    </template>

    <EmptyState v-if="entries.length === 0 && editing === null" :title="emptyLabel" />
    <ItemList v-else-if="entries.length > 0">
      <template v-for="({ name: entryName, entry }, index) in entries" :key="entryName">
        <ItemRow :icon="icon" :title="entryName" :meta="summary(entry, entryName)">
          <template #actions>
            <slot name="row-actions" :entry-name="entryName" :entry="entry" />
            <template v-if="sortable">
              <Button variant="ghost" size="icon" :aria-label="t('admin.config.move_up')" :disabled="index === 0 || form.submitting" @click="move(index, -1)"><Icon name="lucide:arrow-up" class="h-4 w-4" /></Button>
              <Button variant="ghost" size="icon" :aria-label="t('admin.config.move_down')" :disabled="index === entries.length - 1 || form.submitting" @click="move(index, 1)"><Icon name="lucide:arrow-down" class="h-4 w-4" /></Button>
            </template>
            <Button variant="ghost" size="icon" :aria-label="t('common.edit')" :aria-expanded="editing === entryName" @click="editing === entryName ? close() : open(entryName, entry)"><Icon name="lucide:pencil" class="h-4 w-4" /></Button>
            <Button variant="ghost" size="icon" :aria-label="t('common.delete')" @click="remove(entryName)"><Icon name="lucide:trash-2" class="h-4 w-4" /></Button>
          </template>
        </ItemRow>
        <li v-if="editing === entryName && draft" class="px-4 py-3">
          <form class="grid gap-4" :data-testid="`entry-form-${entryName}`" @submit.prevent="save">
            <Banner v-if="form.formError" tone="danger" icon="lucide:triangle-alert">{{ form.formError }}</Banner>
            <slot name="form" :draft="draft" :entry-name="entryName" :is-new="false" />
            <div class="flex justify-end gap-2">
              <Button type="button" variant="ghost" @click="close">{{ t('common.cancel') }}</Button>
              <Button type="submit" :disabled="form.submitting">{{ t('common.save') }}</Button>
            </div>
          </form>
        </li>
      </template>
    </ItemList>

    <form v-if="editing === '' && draft" class="grid gap-4 rounded-lg bg-fill p-4" data-testid="entry-form-new" @submit.prevent="save">
      <Banner v-if="form.formError" tone="danger" icon="lucide:triangle-alert">{{ form.formError }}</Banner>
      <Field :label="t('admin.config.name')" :for="`${section}-name`" required :help="t('admin.config.name_help')">
        <Input :id="`${section}-name`" v-model="name" required pattern="[a-z0-9][a-z0-9\-]*" maxlength="60" autocomplete="off" autocapitalize="none" spellcheck="false" />
      </Field>
      <slot name="form" :draft="draft" :entry-name="name" :is-new="true" />
      <div class="flex justify-end gap-2">
        <Button type="button" variant="ghost" @click="close">{{ t('common.cancel') }}</Button>
        <Button type="submit" :disabled="form.submitting">{{ t('common.save') }}</Button>
      </div>
    </form>
  </FormSection>
</template>
