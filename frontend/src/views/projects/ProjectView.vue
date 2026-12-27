<script setup lang="ts">
import { computed, nextTick, ref, useTemplateRef } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { api, ApiError, call } from '@/api/client'
import ImportButton from '@/components/artifact/ImportButton.vue'
import Composer from '@/components/chat/Composer.vue'
import DetailMenu from '@/components/layout/DetailMenu.vue'
import DetailPage from '@/components/layout/DetailPage.vue'
import ConversationMenu from '@/components/sidebar/ConversationMenu.vue'
import Button from '@/components/ui/Button.vue'
import Icon from '@/components/ui/Icon.vue'
import ItemRow from '@/components/ui/ItemRow.vue'
import ItemList from '@/components/ui/ItemList.vue'
import CardMenu from '@/components/ui/CardMenu.vue'
import MenuItem from '@/components/ui/menu/MenuItem.vue'
import MenuSeparator from '@/components/ui/menu/MenuSeparator.vue'
import PanelSection from '@/components/ui/PanelSection.vue'
import SectionHeading from '@/components/ui/SectionHeading.vue'
import RowListSkeleton from '@/components/ui/skeleton/RowListSkeleton.vue'
import SkeletonText from '@/components/ui/SkeletonText.vue'
import StatList from '@/components/ui/StatList.vue'
import { confirm } from '@/composables/useConfirm'
import { useModelChoice } from '@/composables/useModelChoice'
import { guarded, useRequest } from '@/composables/useRequest'
import { useTrans } from '@/composables/useTrans'
import { fileUrl } from '@/lib/artifacts'
import { formatDate } from '@/lib/dates'
import { monogram } from '@/lib/monogram'
import { formatBytes } from '@/lib/playback'
import { timeAgo } from '@/lib/timeAgo'
import { useConversationStore } from '@/stores/conversation'
import { useSidebarStore } from '@/stores/sidebar'
import { useTiersStore } from '@/stores/tiers'
import { useToastStore } from '@/stores/toasts'

const VISIBLE = 5

const { t, locale } = useTrans()
const route = useRoute()
const router = useRouter()
const toasts = useToastStore()
const sidebar = useSidebarStore()
const store = useConversationStore()
void useTiersStore().load()
// the composer starts a fresh conversation, never continues whichever one was open
store.reset()
const { tier, reasoning } = useModelChoice(() => ({ key: null }))
const composer = useTemplateRef<InstanceType<typeof Composer>>('composer')

const id = computed(() => String(route.params.id))
const { data, loading, error, reload, retry } = useRequest(() => call(api.GET('/api/web/projects/{id}', { params: { path: { id: id.value } } })))
const project = computed(() => data.value?.project)
const conversations = computed(() => data.value?.conversations ?? [])
const files = computed(() => data.value?.files ?? [])
const showAll = ref(false)
const visible = computed(() => (showAll.value ? conversations.value : conversations.value.slice(0, VISIBLE)))

const stats = computed(() => {
  const items: { label: string; value: string }[] = []
  if (project.value?.created_at) items.push({ label: t('project.created_at'), value: formatDate(project.value.created_at, locale.value) })
  if (data.value?.last_activity_at) items.push({ label: t('project.last_activity'), value: timeAgo(data.value.last_activity_at) })
  return items
})

async function start(payload: { message: string; files: File[] }): Promise<void> {
  try {
    const uuid = await store.send({ ...payload, tier: tier.value, reasoning: reasoning.value, projectId: Number(project.value?.id) })
    if (uuid) await router.push({ name: 'chat', params: { uuid } })
  } catch (e) {
    // a refused file is named on its own field, in the user's language
    toasts.error(e instanceof ApiError ? (e.violations.attachments?.[0] ?? e.message) : String(e))
    // a failed first message must not lose what was typed
    composer.value?.setText(payload.message)
    composer.value?.setFiles(payload.files)
  }
}

const renamingUuid = ref<string | null>(null)
const renameInput = useTemplateRef<HTMLInputElement[]>('renameInput')

async function startRename(uuid: string): Promise<void> {
  renamingUuid.value = uuid
  await nextTick()
  renameInput.value?.[0]?.focus()
  renameInput.value?.[0]?.select()
}
async function commitRename(uuid: string): Promise<void> {
  if (renamingUuid.value !== uuid) return
  const value = renameInput.value?.[0]?.value.trim() ?? ''
  renamingUuid.value = null
  if (value !== '') {
    await sidebar.rename(uuid, value)
    await reload()
  }
}

async function removeFile(uuid: string): Promise<void> {
  if (!(await confirm(t('artifact.delete_confirm')))) return
  if (!(await guarded(() => call(api.DELETE('/api/web/artifacts/{uuid}', { params: { path: { uuid } } }))))) return
  toasts.success(t('artifact.deleted'))
  await reload()
}

async function remove(): Promise<void> {
  if (!(await confirm(t('project.delete_confirm')))) return
  if (!(await guarded(() => call(api.DELETE('/api/web/projects/{id}', { params: { path: { id: id.value } } }))))) return
  toasts.success(t('project.flash.deleted'))
  await sidebar.load()
  await router.push({ name: 'projects' })
}
</script>

<template>
  <DetailPage
    :parent-label="t('project.heading')"
    :parent-to="{ name: 'projects' }"
    :edit-to="`/projects/${id}/edit`"
    :title="project?.name ?? null"
    :description="project?.description"
    :monogram="project ? monogram(project.name) : null"
    :loading="loading"
    :error="error"
    @retry="retry"
  >
    <template #menu>
      <DetailMenu :title="t('project.options')">
        <MenuItem destructive @click="remove"><Icon name="lucide:trash-2" class="h-4 w-4 shrink-0" />{{ t('project.delete_title') }}</MenuItem>
      </DetailMenu>
    </template>

    <template #before>
      <Composer
        ref="composer"
        :rows="2"
        v-model:tier="tier"
        v-model:reasoning="reasoning"
        :placeholder="t('project.composer_placeholder')"
        :hint="t('project.composer_hint')"
        :busy="false"
        :loading="loading"
        form-class="w-full"
        menu-placement="bottom"
        @send="start"
        @stop="() => {}"
      />
    </template>

    <template #main>
      <div>
        <div class="mb-2 flex items-baseline justify-between px-1">
          <SectionHeading as="h2">{{ t('project.conversations') }}</SectionHeading>
          <span class="text-xs text-ink-secondary">{{ conversations.length }}</span>
        </div>
        <div v-if="conversations.length === 0" class="rounded-xl px-4 py-6 text-center text-sm text-ink-tertiary ring-1 ring-line">{{ t('project.no_conversations') }}</div>
        <ItemList v-else>
          <template v-for="conversation in visible" :key="conversation.uuid">
            <li v-if="renamingUuid === conversation.uuid" class="px-3 py-2">
              <form @submit.prevent="commitRename(conversation.uuid)">
                <input ref="renameInput" type="text" maxlength="255" autocomplete="off" :value="conversation.title ?? ''" class="field-control field-control--compact" @keydown.esc="renamingUuid = null" @blur="commitRename(conversation.uuid)" />
              </form>
            </li>
            <ItemRow v-else :as="RouterLink" :to="`/chat/${conversation.uuid}`" icon="lucide:message-square" :title="conversation.title ?? t('sidebar.conversation.default_title')">
              <template #meta><time :datetime="conversation.last_activity_at ?? undefined">{{ timeAgo(conversation.last_activity_at) }}</time></template>
              <template #actions>
                <ConversationMenu
                  :conversation="conversation"
                  flyout-prefix="project"
                  in-project
                  trigger-class="flex h-7 w-7 items-center justify-center rounded-md text-ink-secondary transition-colors hover:bg-hover hover:text-ink pointer-coarse:h-11 pointer-coarse:w-11"
                  @rename="startRename(conversation.uuid)"
                  @removed="reload"
                />
              </template>
            </ItemRow>
          </template>
        </ItemList>
        <Button v-if="!showAll && conversations.length > VISIBLE" variant="ghost" size="sm" class="mt-2" @click="showAll = true">
          {{ t('project.show_more', { count: conversations.length - VISIBLE }) }}<Icon name="lucide:chevron-down" class="h-3.5 w-3.5" />
        </Button>
      </div>

      <div data-project-files>
        <div class="mb-2 flex items-center justify-between gap-2 px-1">
          <SectionHeading as="h2">{{ t('project.files') }}</SectionHeading>
          <ImportButton v-if="project?.id" variant="ghost" size="sm" :label="t('project.files.add')" :project-id="project.id" @imported="reload" />
        </div>
        <div v-if="files.length === 0" class="rounded-xl px-4 py-6 text-center text-sm text-ink-tertiary ring-1 ring-line">{{ t('project.files.empty') }}</div>
        <ItemList v-else>
          <ItemRow v-for="file in files" :key="file.id" :as="RouterLink" :to="`/library/${file.id}`" icon="lucide:file-up" :title="file.title">
            <template #meta>{{ formatBytes(file.size) }} · <time :datetime="file.updated_at">{{ timeAgo(file.updated_at) }}</time></template>
            <template #actions>
              <CardMenu :title="t('library.options')">
                <MenuItem as="a" :href="fileUrl(file.id)" :download="file.title"><Icon name="lucide:download" class="h-4 w-4 shrink-0" />{{ t('library.download') }}</MenuItem>
                <MenuSeparator />
                <MenuItem destructive @click="removeFile(file.id)"><Icon name="lucide:trash-2" class="h-4 w-4 shrink-0" />{{ t('common.delete') }}</MenuItem>
              </CardMenu>
            </template>
          </ItemRow>
        </ItemList>
      </div>
    </template>

    <template #loading-main>
      <div>
        <div class="mb-2 flex items-baseline justify-between px-1">
          <SectionHeading as="h2">{{ t('project.conversations') }}</SectionHeading>
          <SkeletonText class="text-xs" width="w-4" />
        </div>
        <RowListSkeleton :count="VISIBLE" :actions="1" />
      </div>
    </template>

    <template #loading-aside>
      <PanelSection :label="t('project.context')" loading :lines="3" />
      <PanelSection :label="t('project.instructions')" loading :lines="3" />
      <StatList :items="[{ label: t('project.created_at'), value: null }, { label: t('project.last_activity'), value: null }]" />
    </template>

    <template #aside>
      <template v-if="project">
        <PanelSection :label="t('project.context')" :action-label="project.context ? t('common.edit') : t('common.add')" :action-to="`/projects/${id}/edit#context`" :empty="!project.context">
          <p class="whitespace-pre-wrap">{{ project.context || t('project.no_context') }}</p>
        </PanelSection>
        <PanelSection :label="t('project.instructions')" :action-label="project.instructions ? t('common.edit') : t('common.add')" :action-to="`/projects/${id}/edit#instructions`" :empty="!project.instructions">
          <p class="whitespace-pre-wrap">{{ project.instructions || t('project.no_instructions') }}</p>
        </PanelSection>
        <StatList :items="stats" />
      </template>
    </template>
  </DetailPage>
</template>
