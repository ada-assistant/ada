<script setup lang="ts">
import { computed, nextTick, ref, useTemplateRef } from 'vue'
import { RouterLink, useRoute } from 'vue-router'
import Icon from '@/components/ui/Icon.vue'
import { useTrans } from '@/composables/useTrans'
import { appName, isMessaging, surfaceIcon } from '@/lib/conversationSurface'
import { type ConversationSummary, useSidebarStore } from '@/stores/sidebar'
import ConversationMenu from './ConversationMenu.vue'

const props = withDefaults(defineProps<{ conversation: ConversationSummary; responding?: boolean }>(), { responding: false })
const { t } = useTrans()
const sidebar = useSidebarStore()
const route = useRoute()

const LONG_PRESS_MS = 500
const MOVE_TOLERANCE = 10

const menu = useTemplateRef<InstanceType<typeof ConversationMenu>>('menu')
const renameInput = useTemplateRef<HTMLInputElement>('renameInput')
const renaming = ref(false)

const active = computed(() => route.params.uuid === props.conversation.uuid)
// every row carries an icon for what it is, so none looks like it lost one
const kind = computed(() => {
  if (props.conversation.scheduled) return { icon: 'lucide:calendar-clock', label: t('sidebar.conversation.scheduled_label') }
  const icon = surfaceIcon(props.conversation.surface)
  if (props.conversation.surface === 'cli') return { icon, label: t('sidebar.conversation.device_label') }
  if (isMessaging(props.conversation.surface)) return { icon, label: t('sidebar.conversation.messaging_label', { app: appName(props.conversation.channel) }) }
  return { icon, label: null }
})
const title = computed(() => props.conversation.title || t('sidebar.conversation.default_title'))

// ---- long press opens the menu on touch (a ⋮ button is too small a target on a phone) ----
let timer: ReturnType<typeof setTimeout> | undefined
let origin: { x: number; y: number } | null = null
let swallowClick = false

function onPointerDown(event: PointerEvent): void {
  if (event.pointerType === 'mouse') return
  origin = { x: event.clientX, y: event.clientY }
  timer = setTimeout(() => {
    navigator.vibrate?.(10)
    swallowClick = true
    void menu.value?.open()
  }, LONG_PRESS_MS)
}
function onPointerMove(event: PointerEvent): void {
  if (origin && Math.hypot(event.clientX - origin.x, event.clientY - origin.y) > MOVE_TOLERANCE) cancelPress()
}
function cancelPress(): void {
  clearTimeout(timer)
  origin = null
}
// the click that ends the press would hit the menu's outside-click handler and close what just opened
function onClickCapture(event: MouseEvent): void {
  if (!swallowClick) return
  swallowClick = false
  event.preventDefault()
  event.stopPropagation()
}

async function startRename(): Promise<void> {
  renaming.value = true
  await nextTick()
  renameInput.value?.focus()
  renameInput.value?.select()
}
async function commitRename(): Promise<void> {
  if (!renaming.value) return
  const value = renameInput.value?.value.trim() ?? ''
  renaming.value = false
  if (value !== '' && value !== props.conversation.title) await sidebar.rename(props.conversation.uuid, value)
}
</script>

<template>
  <div class="group/item relative">
    <RouterLink
      v-show="!renaming"
      :to="{ name: 'chat', params: { uuid: conversation.uuid } }"
      :title="title"
      :class="[
        '[-webkit-touch-callout:none] press flex h-8 items-center gap-2 rounded-md pr-[30px] pl-2 text-sm transition-colors select-none pointer-coarse:h-11 pointer-coarse:text-body',
        active ? 'bg-selected font-medium text-ink' : conversation.unread ? 'font-semibold text-ink hover:bg-sidebar-hover' : 'text-ink-secondary hover:bg-sidebar-hover hover:text-ink',
      ]"
      @pointerdown="onPointerDown"
      @pointermove="onPointerMove"
      @pointerup="cancelPress"
      @pointercancel="cancelPress"
      @click.capture="onClickCapture"
    >
      <Icon
        v-if="responding"
        name="lucide:sparkles"
        class="h-[15px] w-[15px] shrink-0 animate-pulse text-brand-ink"
      />
      <Icon v-else :name="kind.icon" class="h-[15px] w-[15px] shrink-0 text-ink-secondary" />
      <span v-if="responding || kind.label" class="sr-only">{{ responding ? t('sidebar.conversation.responding') : kind.label }}</span>
      <span v-if="conversation.unread" class="unread-dot" aria-hidden="true" />
      <span class="truncate min-w-0">{{ title }}</span>
    </RouterLink>

    <ConversationMenu
      ref="menu"
      :conversation="conversation"
      flyout-prefix="sidebar"
      menu-class="contents"
      trigger-class="absolute top-1/2 right-1 hidden h-[26px] w-[26px] items-center justify-center rounded-md text-ink-secondary transition -translate-y-1/2 group-focus-within/item:flex group-hover/item:flex hover:bg-sidebar-hover hover:text-ink pointer-coarse:flex pointer-coarse:h-9 pointer-coarse:w-9"
      @rename="startRename"
    />

    <form v-if="renaming && !conversation.scheduled" class="px-1 py-1" @submit.prevent="commitRename">
      <input
        ref="renameInput"
        type="text"
        maxlength="255"
        autocomplete="off"
        :value="conversation.title ?? ''"
        :aria-label="t('sidebar.conversation.rename')"
        class="field-control field-control--compact"
        @keydown.esc="renaming = false"
        @blur="commitRename"
      />
    </form>
  </div>
</template>
