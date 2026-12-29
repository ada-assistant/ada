<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, useTemplateRef, watch } from 'vue'
import { useRoute } from 'vue-router'
import Icon from '@/components/ui/Icon.vue'
import { useTrans } from '@/composables/useTrans'
import type { ConversationState } from '@/lib/conversationReducer'
import type { Exchange } from '@/lib/outline'
import AssistantMessage from './AssistantMessage.vue'
import ErrorMessage from './ErrorMessage.vue'
import ConnectorAuthCard from './ConnectorAuthCard.vue'
import ToolApproval from './ToolApproval.vue'
import TypingIndicator from './TypingIndicator.vue'
import UserMessage from './UserMessage.vue'
import { useScrollEdge } from '@/composables/useScrollEdge'

const props = defineProps<{
  state: ConversationState
  exchanges: Exchange[]
  readOnly: boolean
  scheduled: boolean
  // a conversation from the terminal: what waits for an approval is shown, never decided here
  terminal?: boolean
  // an ordinary web conversation: a message of it can be drafted into a scheduled task
  schedulable?: boolean
  lastUserMessageId: number | null
  hasMore: boolean
}>()
const emit = defineEmits<{
  edit: [id: number, content: string]
  regenerate: []
  decide: [id: number, decision: 'approve' | 'deny', remember: boolean]
  'pick-model': []
  'load-older': []
}>()

const { t } = useTrans()
const route = useRoute()
const NEAR_BOTTOM = 120
const NAV_MIN_SCROLLABLE = 240
const SCROLL_IDLE_MS = 800
const SCROLL_MARGIN = 16

const scroller = useTemplateRef<HTMLElement>('scroller')
const content = useTemplateRef<HTMLElement>('content')
useScrollEdge(scroller)
const nearBottom = ref(true)
const showNav = ref(false)
const scrolling = ref(false)
let autoScrolling = false
let settling = true
let resizeObserver: ResizeObserver | undefined
let settleTimer: ReturnType<typeof setTimeout> | undefined
let idleTimer: ReturnType<typeof setTimeout> | undefined

const messages = computed(() => props.state.messages)
const lastAssistantKey = computed(() => {
  const last = messages.value[messages.value.length - 1]
  return last && last.role === 'assistant' && !last.error ? last.key : null
})
// an error can be tried again as long as it answers the last question: that is the turn the server replays
const retryableKeys = computed(() => {
  if (props.readOnly || props.scheduled || props.state.busy) return new Set<string>()
  const lastUser = messages.value.map((m) => m.role).lastIndexOf('user')
  return new Set(messages.value.filter((m, i) => m.error && lastUser !== -1 && i > lastUser).map((m) => m.key))
})
// a decided approval stays as a verdict line right after the message it followed; pending ones close the thread
const pendingApprovals = computed(() => props.state.approvals.filter((a) => !a.decision))
const verdictsAfter = (key: string) => props.state.approvals.filter((a) => a.decision && a.afterKey === key)
const editable = (id: number | null) => id !== null && id === props.lastUserMessageId && !props.readOnly && !props.state.busy

function measure(): void {
  const el = scroller.value
  if (!el) return
  if (!autoScrolling) nearBottom.value = el.scrollHeight - el.scrollTop - el.clientHeight < NEAR_BOTTOM
  showNav.value = props.scheduled && anchors().length >= 2 && el.scrollHeight - el.clientHeight > NAV_MIN_SCROLLABLE
  if (el.scrollTop < 200 && props.hasMore) emit('load-older')
}

// the message nav gives way to a reader's own scroll; one that a nav button triggered must not hide the button
function onScroll(): void {
  measure()
  if (autoScrolling) return
  scrolling.value = true
  clearTimeout(idleTimer)
  idleTimer = setTimeout(() => (scrolling.value = false), SCROLL_IDLE_MS)
}

// going back up through the history (finger down) puts the keyboard away so the whole page is back; reading on
// towards the newest messages keeps it, and so does a programmatic scroll
const DRAG_DISMISS_PX = 10
let touchStartY = 0
function onTouchStart(event: TouchEvent): void {
  touchStartY = event.touches[0]?.clientY ?? 0
}
function onTouchMove(event: TouchEvent): void {
  if (!document.documentElement.classList.contains('keyboard-open')) return
  if ((event.touches[0]?.clientY ?? touchStartY) - touchStartY <= DRAG_DISMISS_PX) return
  if (document.activeElement instanceof HTMLElement) document.activeElement.blur()
}

function toBottom(smooth = false): void {
  const el = scroller.value
  if (!el) return
  // a programmatic scroll must not flip nearBottom on its way down
  autoScrolling = true
  el.scrollTo({ top: el.scrollHeight, behavior: smooth ? 'smooth' : 'auto' })
  nearBottom.value = true
  requestAnimationFrame(() => (autoScrolling = false))
}

// the header overlays the scroller: its height is the content's own padding-top
const headerOffset = () => (content.value ? parseFloat(getComputedStyle(content.value).paddingTop) || 0 : 0)

function scrollToHash(): boolean {
  const match = /^#(message-\d+)$/.exec(route.hash)
  const target = match ? document.getElementById(match[1]) : null
  if (!target || !scroller.value) return false
  scroller.value.scrollTop = target.offsetTop - headerOffset()
  return true
}

const anchors = () => Array.from(content.value?.querySelectorAll<HTMLElement>('[id^="message-"],[id^="assistant-stream-"]') ?? [])

// stops a programmatic scroll from being taken for the reader leaving the bottom, until it lands
function smoothScrollTo(top: number): void {
  const el = scroller.value
  if (!el) return
  autoScrolling = true
  el.scrollTo({ top, behavior: 'smooth' })
  const release = () => {
    autoScrolling = false
    el.removeEventListener('scrollend', release)
  }
  el.addEventListener('scrollend', release)
  setTimeout(release, 600)
}

function scrollToExchange(id: string): void {
  const el = scroller.value
  const target = content.value?.querySelector<HTMLElement>(`[id="${id}"]`)
  if (!el || !target) return
  smoothScrollTo(el.scrollTop + target.getBoundingClientRect().top - el.getBoundingClientRect().top - headerOffset() - SCROLL_MARGIN)
}

function step(direction: 1 | -1): void {
  const el = scroller.value
  if (!el) return
  const list = anchors()
  const line = el.getBoundingClientRect().top + headerOffset() + 4
  // the current message is the last whose top is at or above the reading line
  let current = -1
  list.forEach((a, i) => {
    if (a.getBoundingClientRect().top <= line) current = i
  })
  const target = list[Math.max(0, Math.min(list.length - 1, current + direction))]
  if (!target) return
  smoothScrollTo(el.scrollTop + target.getBoundingClientRect().top - el.getBoundingClientRect().top - headerOffset())
}

// once a message was sent, the last exchange is as tall as the viewport: the question can sit at the top with the
// whole screen left for the answer, which then grows in place without moving the view
const pinned = ref(false)
const pinHeight = ref(0)
function updatePinHeight(): void {
  const el = scroller.value
  if (!el || !content.value) return
  const paddingBottom = parseFloat(getComputedStyle(content.value).paddingBottom) || 0
  pinHeight.value = Math.max(0, el.clientHeight - headerOffset() - SCROLL_MARGIN - paddingBottom)
}

const seen = new Set<string>()
watch(
  () => props.state.conversationId,
  () => (pinned.value = false),
)
watch(
  () => messages.value.map((m) => m.key).join('|'),
  async () => {
    const newest = messages.value[messages.value.length - 1]
    const isNew = !!newest && !seen.has(newest.key)
    messages.value.forEach((m) => seen.add(m.key))
    // the only automatic movement: a message the user just sent goes to the top, the answer never drags the view
    if (isNew && newest.role === 'user') {
      updatePinHeight()
      pinned.value = true
      await nextTick()
      const last = props.exchanges[props.exchanges.length - 1]
      if (last) scrollToExchange(last.id)
    } else {
      await nextTick()
    }
    measure()
  },
)

onMounted(async () => {
  messages.value.forEach((m) => seen.add(m.key))
  await nextTick()
  requestAnimationFrame(() =>
    requestAnimationFrame(() => {
      if (!scrollToHash()) toBottom()
      measure()
    }),
  )
  // images and fonts settling after first paint re-pin the bottom, but only while "settling"
  if (content.value && typeof ResizeObserver !== 'undefined') {
    resizeObserver = new ResizeObserver(() => {
      if (pinned.value) updatePinHeight()
      if (settling && nearBottom.value) toBottom()
      measure()
    })
    resizeObserver.observe(content.value)
    // the viewport changes on its own (keyboard, rotation, side panel) without the content following
    if (scroller.value) resizeObserver.observe(scroller.value)
  }
  settleTimer = setTimeout(() => (settling = false), 1500)
})
onBeforeUnmount(() => {
  resizeObserver?.disconnect()
  clearTimeout(settleTimer)
  clearTimeout(idleTimer)
})

defineExpose({ toBottom, scrollToExchange })
</script>

<template>
  <div class="relative flex flex-1 min-h-0 flex-col">
    <main ref="scroller" class="flex-1 overflow-x-clip overflow-y-auto" @scroll.passive="onScroll" @touchstart.passive="onTouchStart" @touchmove.passive="onTouchMove">
      <div ref="content" :class="['app-scroll-top chat-scroll-content mx-auto max-w-3xl px-5 pb-8', readOnly && 'pb-safe']">
        <div class="flex flex-col gap-8 pt-7">
          <section v-for="(exchange, index) in exchanges" :id="exchange.id" :key="exchange.key" class="flex scroll-mt-4 flex-col gap-4" :style="pinned && index === exchanges.length - 1 ? { minHeight: `${pinHeight}px` } : undefined">
            <template v-for="message in exchange.messages" :key="message.key">
              <ErrorMessage v-if="message.error" :message="message" :scheduled="scheduled" :retryable="retryableKeys.has(message.key)" @regenerate="emit('regenerate')" @pick-model="emit('pick-model')" />
              <UserMessage v-else-if="message.role === 'user'" :message="message" :editable="editable(message.id)" :schedulable="schedulable" @edit="(content) => emit('edit', message.id as number, content)" />
              <AssistantMessage v-else :message="message" :is-last="message.key === lastAssistantKey && !state.busy" :scheduled="scheduled" :schedulable="schedulable" @regenerate="emit('regenerate')" />
              <ToolApproval v-for="approval in verdictsAfter(message.key)" :key="approval.id" :approval="approval" />
            </template>
            <template v-if="index === exchanges.length - 1">
              <TypingIndicator v-if="state.typing" />
              <ToolApproval v-for="approval in pendingApprovals" :key="approval.id" :approval="approval" :terminal="terminal" @decide="(decision, remember) => emit('decide', approval.id, decision, remember)" />
              <ConnectorAuthCard v-for="auth in state.connectorAuths" :key="auth.connector_id" :auth="auth" />
            </template>
          </section>
          <!-- a turn that has produced no message at all yet still shows its typing state -->
          <template v-if="exchanges.length === 0">
            <TypingIndicator v-if="state.typing" />
            <ToolApproval v-for="approval in pendingApprovals" :key="approval.id" :approval="approval" :terminal="terminal" @decide="(decision, remember) => emit('decide', approval.id, decision, remember)" />
          </template>
        </div>
      </div>
    </main>

    <div class="relative shrink-0">
      <!-- message-to-message jump, scheduled conversations only: a weekly briefing runs several screens -->
      <div
        v-if="showNav"
        :class="['absolute bottom-14 right-4 z-10 flex overflow-hidden flex-col rounded-full border border-line bg-surface shadow-sm transition-opacity sm:right-6', (nearBottom || scrolling) && 'pointer-events-none opacity-0']"
        :inert="nearBottom || scrolling || undefined"
        data-testid="message-nav"
      >
        <button type="button" data-haptic class="state-layer flex h-9 w-9 items-center justify-center text-ink-secondary" :aria-label="t('chat.nav.previous_message')" @click="step(-1)">
          <Icon name="lucide:chevron-up" class="h-4 w-4" />
        </button>
        <button type="button" data-haptic class="state-layer flex h-9 w-9 items-center justify-center border-line border-t text-ink-secondary" :aria-label="t('chat.nav.next_message')" @click="step(1)">
          <Icon name="lucide:chevron-down" class="h-4 w-4" />
        </button>
      </div>
      <button
        v-if="!nearBottom && messages.length > 0"
        type="button"
        class="state-layer absolute bottom-2 left-1/2 z-10 flex items-center gap-1.5 rounded-full border border-line bg-surface px-3 py-1.5 text-xs text-ink-secondary shadow-xs transition-all -translate-x-1/2"
        :aria-label="t('chat.scroll.to_latest')"
        @click="toBottom(true)"
      >
        <Icon name="lucide:arrow-down" class="h-3.5 w-3.5" />
        <span>{{ t('chat.scroll.latest') }}</span>
      </button>
    </div>
  </div>
</template>
