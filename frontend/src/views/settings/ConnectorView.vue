<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { api, call } from '@/api/client'
import type { components } from '@/api/schema'
import ToolPermissions from '@/components/connectors/ToolPermissions.vue'
import DetailMenu from '@/components/layout/DetailMenu.vue'
import DetailPage from '@/components/layout/DetailPage.vue'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import Icon from '@/components/ui/Icon.vue'
import MenuItem from '@/components/ui/menu/MenuItem.vue'
import MenuSeparator from '@/components/ui/menu/MenuSeparator.vue'
import PanelSection from '@/components/ui/PanelSection.vue'
import PrivacyBadge from '@/components/ui/PrivacyBadge.vue'
import SectionHeading from '@/components/ui/SectionHeading.vue'
import RowListSkeleton from '@/components/ui/skeleton/RowListSkeleton.vue'
import Skeleton from '@/components/ui/Skeleton.vue'
import SkeletonText from '@/components/ui/SkeletonText.vue'
import StatList from '@/components/ui/StatList.vue'
import SwitchField from '@/components/ui/SwitchField.vue'
import { guarded, useRequest } from '@/composables/useRequest'
import { useConnectorActions } from '@/composables/useConnectorActions'
import { useTrans } from '@/composables/useTrans'
import { withReauth } from '@/lib/reauth'
import { knownOauthError, withPermissions, type Permission } from '@/lib/connectors'
import { relativeInSentence, syncReason } from '@/lib/sourceSync'
import { useToastStore } from '@/stores/toasts'

type Detail = components['schemas']['McpConnectorDetailResource']
type Change = { tools: Record<string, Permission>; readOnlyDefault?: Permission; writeDefault?: Permission }

const { t, locale } = useTrans()
const route = useRoute()
const router = useRouter()
const toasts = useToastStore()
const actions = useConnectorActions()
const id = computed(() => String(route.params.id))
const refreshing = ref(false)

const { data, loading, error, retry } = useRequest<Detail>(() => call(api.GET('/api/web/connectors/{id}', { params: { path: { id: id.value } } })))

const connector = computed(() => data.value?.connector ?? null)
const failed = computed(() => connector.value?.sync.status === 'error')
const needsSignIn = computed(() => connector.value?.connection === 'disconnected')
const editTo = computed(() => ({ name: 'connector-edit', params: { id: id.value } }))
const toolCount = computed(() => data.value?.tools.length ?? 0)
const privacyLevel = computed(() => (connector.value?.privacy === 'public' ? 'public' : 'private'))

// back from the server's sign-in page: the router put the outcome in the query, which is then dropped
onMounted(() => {
  const { connected, oauth_error: oauthError } = route.query
  if (connected === undefined && oauthError === undefined) return
  if (connected !== undefined) toasts.success(t('connector.flash.connected'))
  else toasts.error(t(`connector.oauth.error.${knownOauthError(oauthError)}`))
  void router.replace({ query: {} })
})

async function refresh(): Promise<void> {
  refreshing.value = true
  try {
    const fresh = await actions.refresh(id.value)
    if (fresh) data.value = fresh
  } finally {
    refreshing.value = false
  }
}

async function remove(): Promise<void> {
  if (await actions.remove(id.value)) await router.push({ name: 'customize', query: { tab: 'connectors' } })
}

async function disconnect(): Promise<void> {
  if (await actions.disconnect(id.value)) await retry()
}

const connect = () => actions.connect(id.value, `/settings/connectors/${id.value}`)

// one request at a time, in the order the user clicked: the last answer must be the last choice
let queue: Promise<unknown> = Promise.resolve()

function change(change: Change): void {
  const run = async (): Promise<void> => {
    const current = data.value
    if (!current) return
    // shown at once; put back when the server refuses
    data.value = {
      ...current,
      tools: withPermissions(current.tools, change.tools),
      read_only_default: change.readOnlyDefault ?? current.read_only_default,
      write_default: change.writeDefault ?? current.write_default,
    }
    // asking less often before a tool runs needs a recent sign-in
    const ok = await guarded(async () => {
      data.value = await withReauth(() =>
        call(
          api.PUT('/api/web/connectors/{id}/permissions', {
            params: { path: { id: id.value } },
            body: { tools: change.tools, read_only_default: change.readOnlyDefault ?? null, write_default: change.writeDefault ?? null },
          }),
        ),
      )
    })
    if (!ok) data.value = current
  }
  queue = queue.then(run, run)
}

function setTerminal(allowed: boolean): void {
  const run = async (): Promise<void> => {
    const current = data.value
    if (!current) return
    data.value = { ...current, connector: { ...current.connector, allow_terminal: allowed } }
    // lending the account's connector to a terminal needs a recent sign-in
    const ok = await guarded(async () => {
      const connector = await withReauth(() => call(api.PATCH('/api/web/connectors/{id}/settings', { params: { path: { id: id.value } }, body: { allow_terminal: allowed } })))
      if (data.value) data.value = { ...data.value, connector }
    })
    if (!ok) data.value = current
  }
  queue = queue.then(run, run)
}
</script>

<template>
  <DetailPage
    :parent-label="t('sidebar.section.customize')"
    :parent-to="{ name: 'customize', query: { tab: 'connectors' } }"
    :edit-to="editTo"
    :title="connector?.label ?? null"
    :description="connector?.url_host"
    icon="lucide:plug"
    :loading="loading"
    :error="error"
    @retry="retry"
  >
    <template #menu>
      <DetailMenu :title="t('customize.options')">
        <MenuItem @click="refresh"><Icon name="lucide:refresh-cw" class="h-4 w-4 shrink-0" />{{ t('connector.refresh') }}</MenuItem>
        <MenuItem v-if="connector?.connection === 'connected'" @click="disconnect"><Icon name="lucide:log-out" class="h-4 w-4 shrink-0" />{{ t('connector.disconnect') }}</MenuItem>
        <MenuSeparator />
        <MenuItem destructive @click="remove"><Icon name="lucide:trash-2" class="h-4 w-4 shrink-0" />{{ t('common.delete') }}</MenuItem>
      </DetailMenu>
    </template>

    <template #bar>
      <div class="flex min-w-0 flex-wrap items-center gap-x-3 gap-y-1 text-sm text-ink-secondary">
        <template v-if="connector">
          <Badge v-if="needsSignIn" variant="warning"><Icon name="lucide:log-in" class="h-3 w-3" />{{ t('connector.status.needs_sign_in') }}</Badge>
          <Badge v-else-if="failed" variant="danger"><Icon name="lucide:triangle-alert" class="h-3 w-3" />{{ t('source.unreachable') }}</Badge>
          <Badge v-else-if="connector.sync.status === 'ok'" variant="success" dot>{{ t(connector.connection === 'connected' ? 'connector.status.connected' : 'connector.status.ready') }}</Badge>
          <Badge v-else variant="neutral">{{ t('source.pending') }}</Badge>
          <span v-if="failed && !needsSignIn">{{ t('source.last_try', { relative: relativeInSentence(connector.sync.checked_at), reason: syncReason(connector.sync.error) }) }}</span>
          <span v-else-if="connector.sync.checked_at && !needsSignIn">{{ t('source.synced', { relative: relativeInSentence(connector.sync.checked_at) }) }}</span>
        </template>
      </div>
      <Button v-if="needsSignIn" @click="connect"><Icon name="lucide:log-in" />{{ t('connector.connect') }}</Button>
      <Button v-else variant="secondary" :disabled="refreshing" @click="refresh"><Icon name="lucide:refresh-cw" :class="refreshing && 'animate-spin'" />{{ t('connector.refresh') }}</Button>
    </template>

    <template #loading-bar>
      <div class="flex min-w-0 flex-wrap items-center gap-x-3 gap-y-1 text-sm text-ink-secondary">
        <Skeleton class="h-5 w-24 rounded-md" />
        <SkeletonText class="text-sm" width="w-32" />
      </div>
      <Button variant="secondary" disabled><Icon name="lucide:refresh-cw" />{{ t('connector.refresh') }}</Button>
    </template>

    <template #loading-main>
      <div>
        <div class="mb-2 px-1"><SectionHeading as="h2">{{ t('connector.permissions.title') }}</SectionHeading></div>
        <RowListSkeleton :count="5" :icon="false" />
      </div>
    </template>

    <template #loading-aside>
      <PanelSection :label="t('connector.server')" loading />
    </template>

    <template #main>
      <div v-if="data">
        <div class="mb-2 px-1">
          <SectionHeading as="h2">{{ t('connector.permissions.title') }}</SectionHeading>
          <p class="mt-1 text-meta text-ink-secondary">{{ t('connector.permissions.help') }}</p>
        </div>
        <p v-if="needsSignIn" class="rounded-xl bg-field p-4 text-body-sm leading-relaxed text-ink-secondary ring-1 ring-line">{{ t('connector.permissions.sign_in_first') }}</p>
        <p v-else-if="failed && data.tools.length === 0" class="rounded-xl bg-field p-4 text-body-sm leading-relaxed text-ink-secondary ring-1 ring-line">{{ t('connector.permissions.unreachable') }}</p>
        <p v-else-if="data.tools.length === 0" class="rounded-xl px-4 py-6 text-center text-sm text-ink-secondary ring-1 ring-line">{{ t('connector.permissions.no_tools') }}</p>
        <div v-else class="rounded-xl bg-field p-4 ring-1 ring-line"><ToolPermissions :tools="data.tools" @change="change" /></div>
      </div>
    </template>

    <template #aside>
      <template v-if="connector && data">
        <PanelSection :label="t('connector.server')" :action-label="t('common.edit')" :action-to="editTo">
          <code class="block break-all font-mono text-caption">{{ connector.url_host }}</code>
          <p class="mt-1 text-caption text-ink-secondary">{{ t('connector.secret_hint') }}</p>
        </PanelSection>
        <PanelSection :label="t('connector.authentication')">
          <p class="font-medium text-ink">{{ t(`connector.auth.${connector.auth_mode}`) }}</p>
          <p v-if="connector.header_names.length > 0" class="mt-1 text-caption text-ink-secondary">{{ t('connector.headers_sent', { names: connector.header_names.join(', ') }) }}</p>
        </PanelSection>
        <PanelSection :label="t('connector.privacy')">
          <PrivacyBadge :level="privacyLevel" />
          <p class="mt-1 text-caption text-ink-secondary">{{ t(connector.privacy === 'public' ? 'connector.privacy_public_help' : 'connector.privacy_private_help') }}</p>
        </PanelSection>
        <PanelSection :label="t('connector.terminal')">
          <div class="flex items-start justify-between gap-3">
            <label for="connector-terminal" class="text-caption text-ink-secondary">{{ t('connector.terminal_help') }}</label>
            <SwitchField id="connector-terminal" :model-value="connector.allow_terminal" @update:model-value="setTerminal" />
          </div>
        </PanelSection>
        <StatList
          :items="[
            { label: t('source.added_on'), value: new Date(connector.created_at).toLocaleDateString(locale, { dateStyle: 'medium' }) },
            { label: t('connector.tools_read'), value: toolCount },
          ]"
        />
      </template>
    </template>
  </DetailPage>
</template>
