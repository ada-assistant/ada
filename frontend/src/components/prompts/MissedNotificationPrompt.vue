<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import { api, call } from '@/api/client'
import type { components } from '@/api/schema'
import Button from '@/components/ui/Button.vue'
import Icon from '@/components/ui/Icon.vue'
import { useTrans } from '@/composables/useTrans'
import { log } from '@/lib/log'
import { safeRedirect } from '@/lib/redirect'

// webkit bug 268797: a declarative push tapped while the installed ios app is suspended brings it back where it was,
// without navigating and without telling it. what arrived while it was away is offered instead, never followed by itself
type Notification = components['schemas']['NotificationResource']

const LEFT_AT_KEY = 'ada:left-at'

const { t } = useTrans()
const router = useRouter()
const missed = ref<{ notification: Notification; target: string } | null>(null)
let generation = 0

const onTarget = (target: string) => router.resolve(target).path === router.currentRoute.value.path
const visible = computed(() => missed.value !== null && !onTarget(missed.value.target))

// storage can be blocked (private window): nothing is then ever offered
function leftAt(): number {
  try {
    return Number(localStorage.getItem(LEFT_AT_KEY))
  } catch {
    return 0
  }
}
function remember(): void {
  try {
    localStorage.setItem(LEFT_AT_KEY, String(Date.now()))
  } catch {
    // nothing to remember it with
  }
}

async function look(): Promise<void> {
  const since = leftAt()
  if (!(since > 0)) return
  const current = ++generation
  try {
    await router.isReady()
    const { notifications } = await call(api.GET('/api/web/notifications', { params: { query: { unread: true } } }))
    if (current !== generation) return
    // newest first
    for (const notification of notifications) {
      const target = safeRedirect(notification.url)
      if (!target || Date.parse(notification.created_at) <= since) continue
      missed.value = onTarget(target) ? null : { notification, target }
      return
    }
  } catch (error) {
    log.info('Looking for a missed notification failed', { error: String(error) })
  }
}

function onVisibility(): void {
  if (document.visibilityState === 'visible') {
    void look()
    return
  }
  generation++
  missed.value = null
  remember()
}

async function open(): Promise<void> {
  if (!missed.value) return
  const { notification, target } = missed.value
  missed.value = null
  await router.push(target)
  try {
    await call(api.POST('/api/web/notifications/{id}/read', { params: { path: { id: String(notification.id) } } }))
  } catch (error) {
    log.info('Marking a missed notification read failed', { error: String(error) })
  }
}

// reached by another way: the offer is spent
watch(
  () => router.currentRoute.value.path,
  () => {
    if (missed.value && onTarget(missed.value.target)) missed.value = null
  },
)

onMounted(() => {
  document.addEventListener('visibilitychange', onVisibility)
  if (document.visibilityState === 'visible') void look()
})
onBeforeUnmount(() => document.removeEventListener('visibilitychange', onVisibility))
</script>

<template>
  <div v-if="visible && missed" class="pointer-events-auto flex w-full max-w-[400px] items-start gap-3 rounded-xl bg-field py-3.5 pr-3.5 pl-4 text-ink shadow-3" role="status" aria-live="polite">
    <Icon name="lucide:bell" class="mt-0.5 h-[18px] w-[18px] shrink-0 text-info-ink" />
    <div class="min-w-0 flex-1">
      <p class="text-meta leading-4 text-ink-secondary">{{ t('inbox.missed.label') }}</p>
      <p class="mt-0.5 line-clamp-2 text-sm leading-5 font-medium">{{ missed.notification.title }}</p>
      <div class="mt-3 flex justify-end">
        <Button data-haptic @click="open">{{ t('inbox.missed.open') }}</Button>
      </div>
    </div>
    <Button variant="ghost" size="icon" compact data-haptic :title="t('common.close')" :aria-label="t('common.close')" class="-my-1 -mr-1 text-ink-tertiary" @click="missed = null">
      <Icon name="lucide:x" class="h-4 w-4" />
    </Button>
  </div>
</template>
