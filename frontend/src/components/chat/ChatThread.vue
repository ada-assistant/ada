<script setup lang="ts">
import { computed, defineAsyncComponent, provide, useTemplateRef, watch } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { ApiError } from '@/api/client'
import Banner from '@/components/ui/Banner.vue'
import Button from '@/components/ui/Button.vue'
import Icon from '@/components/ui/Icon.vue'
import { DOCKED_QUERY, useArtifactPanel } from '@/composables/useArtifactPanel'
import { confirm } from '@/composables/useConfirm'
import { useMediaQuery } from '@/composables/useMediaQuery'
import { useModelChoice } from '@/composables/useModelChoice'
import { useShortcut } from '@/composables/useShortcuts'
import { useTrans } from '@/composables/useTrans'
import { ARTIFACT_PANEL, artifactsOf } from '@/lib/artifacts'
import { appName, isMessaging } from '@/lib/conversationSurface'
import { log } from '@/lib/log'
import { buildExchanges } from '@/lib/outline'
import { useToastStore } from '@/stores/toasts'
import { useConversationStore } from '@/stores/conversation'
import { useAuthStore } from '@/stores/auth'
import { useSidebarStore } from '@/stores/sidebar'
import { defaultMode, useTiersStore } from '@/stores/tiers'
import Composer from './Composer.vue'
import MessageList from './MessageList.vue'

/**
 * The thread of one conversation, or the empty state of a new one: greeting + centred composer.
 */
const emit = defineEmits<{ created: [uuid: string] }>()

const { t } = useTrans()
const store = useConversationStore()
const auth = useAuthStore()
const toasts = useToastStore()
const tiers = useTiersStore()
const router = useRouter()
const route = useRoute()
const composer = useTemplateRef<InstanceType<typeof Composer>>('composer')
// chosen before the first message, by the page it is typed on, then the conversation's own for good
const temporary = computed(() => route.name === 'temporary')

const detail = computed(() => store.detail)
const { tier, reasoning } = useModelChoice(() => ({ key: detail.value?.uuid ?? null, model: detail.value?.model, reasoning: detail.value?.reasoning }))
// before a conversation exists the count is the selected tier's own
// an instance nobody configured yet: there is no model to send a message to
const unconfigured = computed(() => tiers.loaded && tiers.tiers.length === 0)
const withheld = computed(() => detail.value?.withheld_private_fact_count ?? tiers.byName(tier.value)?.withheld_private_fact_count ?? 0)
const state = computed(() => store.state)
const readOnly = computed(() => detail.value?.read_only ?? false)
const scheduled = computed(() => detail.value?.scheduled ?? false)
// only the owner's own web chats: not a scheduled channel, a temporary chat (nothing may outlive it) or a terminal's
const schedulable = computed(() => !!detail.value && detail.value.surface === 'web' && !detail.value.scheduled && !detail.value.temporary)
const isEmpty = computed(() => store.isEmpty)
const exchanges = computed(() => buildExchanges(state.value.messages))

// the greeting is an idle-screen headline: it follows the hour, like the server-side bucket it replaces
const greeting = computed(() => {
  const hour = new Date().getHours()
  const key = hour < 5 ? 'night' : hour < 12 ? 'morning' : hour < 18 ? 'afternoon' : hour < 22 ? 'evening' : 'night'
  const first = auth.session?.user.first_name
  return t(`chat.greeting.${key}`, { named: first ? 'yes' : 'no', name: first ?? '' })
})

// one quiet line under the welcome composer: what the current choice means
const summary = computed(() => {
  const current = tiers.byName(tier.value)
  if (!current) return null
  const mode = current.reasoning && current.reasoning.length > 1 ? (current.reasoning.find((m) => m.name === reasoning.value) ?? defaultMode(current.reasoning)) : null
  const parts = [current.description ? `${current.label} — ${current.description}` : current.label]
  if (mode) parts.push(t('chat.welcome.reasoning', { mode: mode.label.toLocaleLowerCase() }))
  return parts.join(' · ')
})

async function send(payload: { message: string; files: File[] }): Promise<void> {
  try {
    const created = await store.send({ ...payload, tier: tier.value, reasoning: reasoning.value, temporary: temporary.value })
    if (created) {
      emit('created', created)
    }
  } catch (e) {
    if (!(e instanceof ApiError)) log.error('Sending the first message failed with something other than an API error', {}, e)
    // a refused file is named on its own field, in the user's language
    toasts.error(e instanceof ApiError ? (e.violations.attachments?.[0] ?? e.message) : String(e))
    // a failed first message must not lose what was typed: hand it back
    composer.value?.setText(payload.message)
    composer.value?.setFiles(payload.files)
  }
}

async function run(action: () => Promise<unknown>): Promise<void> {
  try {
    await action()
  } catch (e) {
    if (!(e instanceof ApiError)) log.error('A conversation action failed with something other than an API error', {}, e)
    toasts.error(e instanceof ApiError ? e.message : String(e))
  }
}

async function removeNow(): Promise<void> {
  const uuid = detail.value?.uuid
  if (!uuid || !(await confirm(t('js.confirm.delete_conversation')))) return
  await run(async () => {
    await useSidebarStore().remove(uuid)
    await router.push({ name: 'new' })
  })
}

// ---- artifact panel ----
// its own chunk: a conversation that never makes an artifact never loads it
const ArtifactPanel = defineAsyncComponent(() => import('@/components/artifact/ArtifactPanel.vue'))
const artifactPanel = useArtifactPanel()
provide(ARTIFACT_PANEL, artifactPanel)
const docked = useMediaQuery(DOCKED_QUERY)
const wide = computed(() => docked.value && artifactPanel.expanded.value)

// the newest version of each artifact the thread knows of, so an open panel follows the conversation
const knownVersions = computed(() => {
  const versions = new Map<string, number>()
  for (const message of state.value.messages) {
    for (const artifact of artifactsOf(message.steps)) versions.set(artifact.id, Math.max(artifact.version, versions.get(artifact.id) ?? 0))
  }
  return versions
})
const openRevision = computed(() => (artifactPanel.openId.value ? (knownVersions.value.get(artifactPanel.openId.value) ?? null) : null))

// what the running turn just wrote opens by itself where there is room beside the thread; a phone gets the card
const written = computed(() => artifactsOf([...state.value.messages].reverse().find((m) => m.streaming)?.steps ?? []).at(-1) ?? null)
watch(
  () => (written.value ? `${written.value.id}:${written.value.version}` : null),
  (now) => {
    if (now && written.value && docked.value) void artifactPanel.open(written.value.id, true)
  },
)

function resize(event: PointerEvent): void {
  const handle = event.currentTarget as HTMLElement
  const row = handle.closest<HTMLElement>('.artifact-row')
  if (!row) return
  handle.setPointerCapture(event.pointerId)
  const share = (e: PointerEvent): number => {
    const box = row.getBoundingClientRect()
    return (box.right - e.clientX) / box.width
  }
  const move = (e: PointerEvent): void => artifactPanel.setWidth(share(e))
  const stop = (e: PointerEvent): void => {
    handle.removeEventListener('pointermove', move)
    artifactPanel.setWidth(share(e), true)
  }
  handle.addEventListener('pointermove', move)
  handle.addEventListener('pointerup', stop, { once: true })
  handle.addEventListener('pointercancel', stop, { once: true })
}

// ---- keyboard ----
const lastAnswer = () => [...state.value.messages].reverse().find((m) => m.role === 'assistant' && !m.error && !m.streaming && m.content !== '')
const editButton = () => (store.lastUserMessageId ? document.querySelector<HTMLElement>(`#message-${store.lastUserMessageId} [data-edit]`) : null)

useShortcut({ id: 'focus', keys: ['/', 'shift+escape'], when: () => !readOnly.value, run: () => composer.value?.focus() })
useShortcut({ id: 'stop', keys: 'escape', when: () => state.value.busy, run: () => void run(() => store.stop()) })
useShortcut({ id: 'model', keys: 'mod+shift+m', when: () => !readOnly.value, run: () => composer.value?.openModelMenu() })
useShortcut({
  id: 'copy',
  keys: 'mod+shift+c',
  when: () => lastAnswer() !== undefined,
  run: () => void navigator.clipboard.writeText(lastAnswer()!.content).then(() => toasts.success(t('shortcuts.copied')), () => undefined),
})
useShortcut({ id: 'edit_last', keys: 'arrowup', when: () => (composer.value?.isIdle() ?? false) && editButton() !== null, run: () => editButton()?.click() })

defineExpose({ focus: () => composer.value?.focus() })
</script>

<template>
  <div class="flex flex-1 min-h-0 flex-col bg-surface text-ink antialiased">
    <div v-if="isEmpty && !readOnly" class="chat-empty-state flex flex-1 min-h-0 flex-col items-center justify-center px-4 pt-6 pb-[72px]">
      <div class="chat-empty-inner w-full max-w-3xl">
        <div class="chat-empty-intro mb-5 text-center">
          <Transition name="swap" mode="out-in">
            <div v-if="temporary" key="temporary">
              <Icon name="lucide:ghost" class="mx-auto mb-3 h-8 w-8 text-ink-tertiary" />
              <p class="text-2xl font-semibold tracking-[-0.02em] text-ink">{{ t('chat.temporary.title') }}</p>
            </div>
            <p v-else key="greeting" class="text-2xl font-semibold tracking-[-0.02em] text-ink">{{ greeting }}</p>
          </Transition>
        </div>
        <Banner v-if="unconfigured" tone="warning" icon="lucide:circle-alert" class="mx-auto mb-2 max-w-3xl text-meta leading-[1.45]">
          {{ t('chat.unconfigured.banner') }}
          <template v-if="auth.session?.user.is_admin" #action>
            <Button :as="RouterLink" :to="{ name: 'admin-section', params: { section: 'platforms' } }" variant="ghost" size="sm">{{ t('chat.unconfigured.action') }}</Button>
          </template>
        </Banner>
        <Composer
          ref="composer"
          v-model:tier="tier"
          v-model:reasoning="reasoning"
          menu-placement="bottom"
          :rows="2"
          :collapsible="false"
          :placeholder="t('chat.composer.placeholder_new')"
          :busy="state.busy"
          :withheld="withheld"
          @send="send"
          @stop="run(() => store.stop())"
        />
        <Transition name="swap" mode="out-in">
          <p v-if="temporary" key="temporary" class="mt-3 px-2 text-center text-xs leading-[1.45] text-ink-secondary">{{ t('chat.temporary.intro') }}</p>
          <p v-else-if="summary" key="summary" class="mt-3 px-2 text-center text-xs leading-[1.45] text-ink-secondary">{{ summary }}</p>
        </Transition>
      </div>
    </div>

    <template v-else>
      <div class="artifact-row relative flex min-h-0 flex-1">
        <div class="flex min-w-0 flex-1 flex-col">
          <MessageList
            class="min-h-0 min-w-0 flex-1"
            :state="state"
            :exchanges="exchanges"
            :read-only="readOnly"
            :scheduled="scheduled"
            :terminal="detail?.surface === 'cli'"
            :schedulable="schedulable"
            :last-user-message-id="store.lastUserMessageId"
            :has-more="store.hasMoreMessages"
            @edit="(id, content) => run(() => store.edit(id, content))"
            @regenerate="run(() => store.regenerate(tier || undefined))"
            @pick-model="composer?.openModelMenu()"
            @decide="(id, decision, remember) => run(() => store.decide(id, decision, remember))"
            @load-older="store.loadOlder()"
          />
          <div v-if="!readOnly" class="chat-composer-footer shrink-0 px-4 pb-[max(14px,env(safe-area-inset-bottom))]">
            <Banner v-if="detail?.temporary" icon="lucide:ghost" class="mx-auto mb-2 max-w-3xl text-meta leading-[1.45]">
              {{ t('chat.temporary.banner') }}
              <template #action>
                <Button variant="ghost" size="sm" @click="removeNow">{{ t('chat.temporary.delete_now') }}</Button>
              </template>
            </Banner>
            <Banner v-if="unconfigured" tone="warning" icon="lucide:circle-alert" class="mx-auto mb-2 max-w-3xl text-meta leading-[1.45]">
              {{ t('chat.unconfigured.banner') }}
              <template v-if="auth.session?.user.is_admin" #action>
                <Button :as="RouterLink" :to="{ name: 'admin-section', params: { section: 'platforms' } }" variant="ghost" size="sm">{{ t('chat.unconfigured.action') }}</Button>
              </template>
            </Banner>
            <Composer
              ref="composer"
              v-model:tier="tier"
              v-model:reasoning="reasoning"
              :placeholder="t('chat.composer.placeholder_reply')"
              :busy="state.busy"
              :withheld="detail?.withheld_private_fact_count ?? 0"
              @send="send"
              @stop="run(() => store.stop())"
            />
            <p class="chat-composer-disclaimer mx-auto max-w-3xl px-2 pt-1.5 text-center text-2xs text-ink-secondary">{{ t('chat.composer.disclaimer') }}</p>
          </div>
          <div v-else-if="detail?.surface === 'cli'" class="shrink-0 border-t border-line px-4 py-3 pb-safe sm:px-6">
            <div class="mx-auto flex max-w-3xl items-center gap-3">
              <Icon name="lucide:terminal" class="h-4 w-4 shrink-0 text-ink-secondary" />
              <p class="min-w-0 flex-1 text-meta leading-[1.45] text-ink-secondary">
                {{ t('chat.cli.footer') }}
              </p>
            </div>
          </div>
          <div v-else-if="detail && isMessaging(detail.surface)" class="shrink-0 border-t border-line px-4 py-3 pb-safe sm:px-6">
            <div class="mx-auto flex max-w-3xl items-center gap-3">
              <Icon name="lucide:messages-square" class="h-4 w-4 shrink-0 text-ink-secondary" />
              <p class="min-w-0 flex-1 text-meta leading-[1.45] text-ink-secondary">
                {{ t('chat.messaging.footer', { app: appName(detail.channel) }) }}
              </p>
            </div>
          </div>
          <div v-else-if="detail?.scheduled_task" class="shrink-0 border-t border-line px-4 py-3 pb-safe sm:px-6">
            <div class="mx-auto flex max-w-3xl items-center gap-2 sm:gap-3">
              <Icon name="lucide:calendar-clock" class="h-4 w-4 shrink-0 text-ink-secondary max-sm:hidden" />
              <p class="hidden min-w-0 flex-1 text-meta leading-[1.45] text-ink-secondary sm:block">
                {{ t('chat.scheduled.footer', { title: detail.scheduled_task.title, schedule: detail.scheduled_task.schedule_label }) }}
              </p>
              <div class="flex min-w-0 flex-1 items-center justify-end gap-2 sm:flex-none">
                <Button :as="RouterLink" :to="{ name: 'scheduled-task', params: { id: detail.scheduled_task.id }, query: { ask: '1' } }" variant="ghost" class="max-sm:flex-1" data-scheduled-ask><span class="sm:hidden">{{ t('chat.scheduled.ask_short') }}</span><span class="max-sm:hidden">{{ t('chat.scheduled.ask') }}</span></Button>
                <Button :as="RouterLink" :to="{ name: 'scheduled-task', params: { id: detail.scheduled_task.id } }" variant="secondary" class="max-sm:flex-1">{{ t('chat.scheduled.view_task') }}</Button>
              </div>
            </div>
          </div>
        </div>
        <aside v-if="artifactPanel.openId.value" :class="['artifact-dock', wide && 'artifact-dock--expanded']" :style="docked && !wide ? { width: `${artifactPanel.width.value * 100}%` } : undefined">
          <div v-if="docked && !wide" class="artifact-dock__handle" role="separator" aria-orientation="vertical" :aria-label="t('artifact.resize')" @pointerdown.prevent="resize" />
          <ArtifactPanel :id="artifactPanel.openId.value" :revision="openRevision" closable :expandable="docked" :expanded="wide" class="h-full" @close="artifactPanel.close()" @deleted="artifactPanel.close()" @expand="(to) => (artifactPanel.expanded.value = to)" />
        </aside>
      </div>
    </template>
  </div>
</template>
