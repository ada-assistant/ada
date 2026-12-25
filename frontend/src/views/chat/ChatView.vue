<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { ApiError } from '@/api/client'
import ChatSkeleton from '@/components/chat/ChatSkeleton.vue'
import ChatThread from '@/components/chat/ChatThread.vue'
import ContextIndicator from '@/components/chat/ContextIndicator.vue'
import RenameDialog from '@/components/chat/RenameDialog.vue'
import ConversationMenu from '@/components/sidebar/ConversationMenu.vue'
import Button from '@/components/ui/Button.vue'
import Icon from '@/components/ui/Icon.vue'
import PageHeader from '@/components/ui/PageHeader.vue'
import { DOCKED_QUERY, useArtifactPanel } from '@/composables/useArtifactPanel'
import { usePageTitle } from '@/composables/useDocumentTitle'
import { useMediaQuery } from '@/composables/useMediaQuery'
import { useReadMark } from '@/composables/useReadMark'
import { useTrans } from '@/composables/useTrans'
import { useConversationStore } from '@/stores/conversation'
import { useSidebarStore } from '@/stores/sidebar'
import { useTiersStore } from '@/stores/tiers'

const { t } = useTrans()
const route = useRoute()
const router = useRouter()
const store = useConversationStore()
const sidebar = useSidebarStore()
const tiers = useTiersStore()

const uuid = computed(() => (typeof route.params.uuid === 'string' ? route.params.uuid : null))
const isTemporary = computed(() => route.name === 'temporary')
const loading = ref(false)
const renaming = ref(false)
const detail = computed(() => store.detail)
const state = computed(() => store.state)
// the budget of the tier that answered, the one the context figure was measured on
const contextBudget = computed(() => tiers.resolve(detail.value?.model)?.context_budget ?? null)

// the docked artifact panel takes the right of the row: the bar ends where it starts, so its actions stay reachable
const artifactPanel = useArtifactPanel()
const docked = useMediaQuery(DOCKED_QUERY)
const headerRoom = computed(() => (docked.value && artifactPanel.openId.value && !loading.value ? { right: `${artifactPanel.width.value * 100}%` } : undefined))

useReadMark(computed(() => uuid.value))
usePageTitle(() => (detail.value && detail.value.uuid === uuid.value ? (detail.value.title ?? null) : null))

async function open(): Promise<void> {
  // a conversation just created by this view is already hydrated: no round trip
  if (uuid.value && store.uuid !== uuid.value) {
    loading.value = true
    try {
      await store.load(uuid.value)
    } catch (e) {
      if (e instanceof ApiError && (e.status === 404 || e.status === 403)) await router.replace({ name: 'new' })
      else throw e
    } finally {
      loading.value = false
    }
  } else if (!uuid.value) {
    store.reset()
  }
}

watch(uuid, open, { immediate: true })
void tiers.load()

// iOS kills the SSE connection in the background: the shell asks every view to resync on return
const onResync = () => void store.resync()
onMounted(() => window.addEventListener('ada:resync', onResync))
onBeforeUnmount(() => window.removeEventListener('ada:resync', onResync))

async function created(newUuid: string): Promise<void> {
  await router.replace({ name: 'chat', params: { uuid: newUuid } })
}
</script>

<template>
  <PageHeader class="pr-3 pl-4 sm:pr-3 sm:pl-4" :style="headerRoom" :title="uuid && detail?.uuid === uuid ? detail.title : null" title-on-scroll>
    <template v-if="loading && uuid" #actions>
      <Button variant="ghost" size="icon" disabled class="header-action" :aria-label="t('sidebar.conversation.options')">
        <Icon name="lucide:ellipsis" class="h-[18px] w-[18px]" />
      </Button>
    </template>
    <template v-else-if="!uuid" #actions>
      <Button
        :as="RouterLink"
        :to="{ name: isTemporary ? 'new' : 'temporary' }"
        replace
        :variant="isTemporary ? 'tinted' : 'ghost'"
        size="icon"
        class="header-action"
        :aria-current="isTemporary ? 'true' : undefined"
        :title="t('chat.temporary.toggle')"
        :aria-label="t('chat.temporary.toggle')"
      >
        <Icon name="lucide:ghost" class="h-[18px] w-[18px]" />
      </Button>
    </template>
    <template v-else-if="detail && uuid" #actions>
      <ContextIndicator v-if="contextBudget && state.contextTokens" :used="state.contextTokens" :budget="contextBudget" />
      <ConversationMenu
        :conversation="detail"
        flyout-prefix="header"
        trigger-class="header-action flex shrink-0"
        icon-class="h-[18px] w-[18px]"
        @rename="renaming = true"
      />
    </template>
  </PageHeader>
  <RenameDialog v-if="detail && uuid" v-model:open="renaming" :title="detail.title ?? null" @save="(title) => sidebar.rename(detail!.uuid, title)" />
  <ChatThread v-if="!loading" @created="created" />
  <ChatSkeleton v-else />
</template>
