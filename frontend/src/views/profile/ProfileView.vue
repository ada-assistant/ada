<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import Avatar from '@/components/ui/Avatar.vue'
import Button from '@/components/ui/Button.vue'
import Icon from '@/components/ui/Icon.vue'
import PageBody from '@/components/ui/PageBody.vue'
import PageHeader from '@/components/ui/PageHeader.vue'
import SectionHeading from '@/components/ui/SectionHeading.vue'
import { useScrollSpy } from '@/composables/useScrollSpy'
import { initials } from '@/lib/initials'
import { useTrans } from '@/composables/useTrans'
import { cn } from '@/lib/cn'
import { useAuthStore } from '@/stores/auth'
import AccountSection from './sections/AccountSection.vue'
import ChannelsSection from './sections/ChannelsSection.vue'
import DevicesSection from './sections/DevicesSection.vue'
import PreferencesSection from './sections/PreferencesSection.vue'
import SecuritySection from './sections/SecuritySection.vue'
import UsageSection from './sections/UsageSection.vue'

const sections = [
  { id: 'account', icon: 'lucide:user', label: 'profile.tab.account' },
  { id: 'preferences', icon: 'lucide:sliders-horizontal', label: 'profile.tab.preferences' },
  { id: 'security', icon: 'lucide:shield-check', label: 'profile.tab.security' },
  { id: 'devices', icon: 'lucide:laptop', label: 'profile.tab.devices' },
  { id: 'channels', icon: 'lucide:messages-square', label: 'profile.tab.channels' },
  { id: 'usage', icon: 'lucide:gauge', label: 'profile.tab.usage' },
] as const

const { t } = useTrans()
const route = useRoute()
const router = useRouter()
const auth = useAuthStore()

const body = ref<InstanceType<typeof PageBody> | null>(null)
const scroller = computed(() => (body.value?.el as HTMLElement | null) ?? null)
const { current, scrollTo } = useScrollSpy(
  scroller,
  sections.map((s) => s.id),
)

// the container, not the window: the sidebar takes room from the page without resizing it
const wide = ref(false)
let observer: ResizeObserver | undefined
onMounted(() => {
  if (scroller.value && typeof ResizeObserver !== 'undefined') {
    observer = new ResizeObserver(([entry]) => (wide.value = entry.contentRect.width >= 920))
    observer.observe(scroller.value)
  }
  void jumpToHash('auto').then(holdHash)
})
onBeforeUnmount(() => {
  observer?.disconnect()
  stopHolding()
})

// the sections above an anchor load after the first paint and push it down: keep aligning on it
// until the content settles, or the reader takes over by scrolling
const content = ref<HTMLElement | null>(null)
let holding: ResizeObserver | undefined
let holdTimer: ReturnType<typeof setTimeout> | undefined
function stopHolding(): void {
  holding?.disconnect()
  holding = undefined
  clearTimeout(holdTimer)
}
function holdHash(): void {
  const id = route.hash.slice(1)
  if (!sections.some((s) => s.id === id) || !content.value || typeof ResizeObserver === 'undefined') return
  holding = new ResizeObserver(() => scrollTo(id, 'auto'))
  holding.observe(content.value)
  holdTimer = setTimeout(stopHolding, 2000)
  for (const event of ['wheel', 'touchstart', 'keydown'] as const) scroller.value?.addEventListener(event, stopHolding, { once: true, passive: true })
}

async function jumpToHash(behavior: ScrollBehavior): Promise<void> {
  const id = route.hash.slice(1)
  if (!sections.some((s) => s.id === id)) return
  await nextTick()
  scrollTo(id, behavior)
}
watch(() => route.hash, () => void jumpToHash('smooth'))

const user = computed(() => auth.session?.user)
const userInitials = computed(() => initials(user.value))

async function logout(): Promise<void> {
  await auth.logout()
  await router.push({ name: 'login' })
}
</script>

<template>
  <PageHeader leading="menu" :title="t('profile.heading')" title-on-scroll />
  <PageBody ref="body" width="wide">
    <div :class="cn('mx-auto gap-12', wide && 'grid justify-center [grid-template-columns:minmax(0,42rem)_180px]')">
      <div ref="content" class="flex min-w-0 flex-col gap-4 [&>.form-section]:mt-0!">
        <div>
          <h1 class="mb-1 font-semibold text-[29px] text-ink tracking-[-0.022em]">{{ t('profile.heading') }}</h1>
          <p class="max-w-[56ch] text-ui text-ink-secondary text-pretty">{{ t('profile.help') }}</p>
        </div>

        <div class="flex items-center gap-4 rounded-xl bg-field px-4.5 py-4 shadow-xs ring-1 ring-line">
          <Avatar :initials="userInitials" />
          <div class="min-w-0 flex-1">
            <p class="truncate font-semibold text-body text-ink">{{ user?.name || user?.email }}</p>
            <p class="truncate text-meta text-ink-secondary">{{ user?.email }}</p>
          </div>
          <Button variant="ghost" size="sm" collapse :aria-label="t('sidebar.menu.sign_out')" @click="logout">
            <Icon name="lucide:log-out" class="h-4 w-4" /><span class="hidden sm:inline">{{ t('sidebar.menu.sign_out') }}</span>
          </Button>
        </div>

        <AccountSection />
        <PreferencesSection />
        <SecuritySection />
        <DevicesSection />
        <ChannelsSection />
        <UsageSection />
      </div>

      <nav v-if="wide" :aria-label="t('profile.toc')" class="sticky top-[calc(var(--app-header-h)+1.5rem)] self-start">
        <SectionHeading class="mb-2 px-2">{{ t('profile.toc') }}</SectionHeading>
        <ul class="flex flex-col gap-0.5">
          <li v-for="section in sections" :key="section.id">
            <button
              type="button"
              :aria-current="current === section.id ? 'true' : undefined"
              :class="cn('flex h-8 w-full items-center gap-2 rounded-md px-2 text-body-sm transition-colors hover:bg-hover', current === section.id ? 'bg-selected font-medium text-ink' : 'text-ink-secondary')"
              @click="scrollTo(section.id)"
            >
              <Icon :name="section.icon" class="h-3.5 w-3.5" />{{ t(section.label) }}
            </button>
          </li>
        </ul>
      </nav>
    </div>
  </PageBody>
</template>
