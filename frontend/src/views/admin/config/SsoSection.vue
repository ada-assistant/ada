<script setup lang="ts">
import Field from '@/components/ui/Field.vue'
import Input from '@/components/ui/Input.vue'
import SwitchField from '@/components/ui/SwitchField.vue'
import { useTrans } from '@/composables/useTrans'
import type { ConfigObject } from '@/stores/adminConfig'
import ConfigEntries from './ConfigEntries.vue'
import SecretInput from './SecretInput.vue'

type Draft = { label: string; issuer: string; client_id: string; client_secret: string; link_by_email: boolean; auto_create: boolean; allow_private_network: boolean }

const { t } = useTrans()

const toDraft = (entry: ConfigObject): Draft => ({
  label: String(entry.label ?? ''),
  issuer: String(entry.issuer ?? ''),
  client_id: String(entry.client_id ?? ''),
  client_secret: '',
  link_by_email: entry.link_by_email !== false,
  auto_create: entry.auto_create === true,
  allow_private_network: entry.allow_private_network === true,
})
const toEntry = (draft: Draft): ConfigObject => ({ ...draft, label: draft.label.trim(), issuer: draft.issuer.trim(), client_id: draft.client_id.trim() })
</script>

<template>
  <ConfigEntries
    section="sso"
    icon="lucide:key-round"
    :title="t('admin.tab.sso')"
    :description="t('admin.sso.help')"
    :add-label="t('admin.sso.add')"
    :empty-label="t('admin.sso.empty')"
    :to-draft="toDraft"
    :to-entry="toEntry"
    :summary="(entry) => String(entry.issuer ?? '')"
  >
    <template #form="{ draft, entryName: name, isNew }">
      <Field :label="t('admin.sso.label')" :for="`label-${name}`" :help="t('admin.sso.label_help')">
        <Input :id="`label-${name}`" v-model="draft.label" maxlength="60" />
      </Field>
      <Field :label="t('admin.sso.issuer')" :for="`issuer-${name}`" required :help="t('admin.sso.issuer_help')">
        <Input :id="`issuer-${name}`" v-model="draft.issuer" type="url" required placeholder="https://auth.example.com" autocomplete="off" />
      </Field>
      <div class="field-grid">
        <Field :label="t('admin.sso.client_id')" :for="`client_id-${name}`" required>
          <Input :id="`client_id-${name}`" v-model="draft.client_id" required autocomplete="off" spellcheck="false" />
        </Field>
        <Field :label="t('admin.sso.client_secret')" :for="`client_secret-${name}`" :help="t('admin.config.secret_help')">
          <SecretInput :id="`client_secret-${name}`" v-model="draft.client_secret" :path="isNew ? null : `sso.${name}.client_secret`" />
        </Field>
      </div>
      <Field :label="t('admin.sso.link_by_email')" :for="`link-${name}`" inline :help="t('admin.sso.link_by_email_help')">
        <SwitchField :id="`link-${name}`" v-model="draft.link_by_email" />
      </Field>
      <Field :label="t('admin.sso.auto_create')" :for="`create-${name}`" inline :help="t('admin.sso.auto_create_help')">
        <SwitchField :id="`create-${name}`" v-model="draft.auto_create" />
      </Field>
      <Field :label="t('admin.sso.allow_private_network')" :for="`private-${name}`" inline :help="t('admin.sso.allow_private_network_help')">
        <SwitchField :id="`private-${name}`" v-model="draft.allow_private_network" />
      </Field>
    </template>
  </ConfigEntries>
</template>
