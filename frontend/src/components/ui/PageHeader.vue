<script setup lang="ts">
import { computed, onBeforeUnmount, watchEffect } from 'vue'
import { useRouter, type RouteLocationRaw } from 'vue-router'
import { useTrans } from '@/composables/useTrans'
import { useShell } from '@/composables/useShell'
import { goUp } from '@/lib/pageScroll'
import Button from './Button.vue'
import Icon from './Icon.vue'

// the bar floats: the leading control and the actions are opaque pills over the content, and `pillActions` off leaves
// the actions bare for buttons that already have a surface of their own (a form's Cancel / Save)
// leading: none = nothing (a desktop root screen), menu = the drawer button, back = a way up (needs backTo)
const props = withDefaults(
  defineProps<{ title?: string | null; backTo?: RouteLocationRaw | null; backOnMobileOnly?: boolean; leading?: 'none' | 'menu' | 'back'; titleOnScroll?: boolean; pillActions?: boolean }>(),
  { backOnMobileOnly: false, titleOnScroll: false, pillActions: true },
)
const kind = computed(() => props.leading ?? (props.backTo ? 'back' : 'menu'))
const { t } = useTrans()
const shell = useShell()
const router = useRouter()

// a plain click goes back in the history when the parent is the previous page, so it keeps its scroll
function up(event: MouseEvent): void {
  if (!props.backTo || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return
  event.preventDefault()
  void goUp(router, props.backTo)
}
// roughly the height of a listing's big title: the compact one takes over once it has gone under the bar
const TITLE_THRESHOLD = 40
const scrolled = computed(() => shell.scrollTop.value > 0)
const showTitle = computed(() => !props.titleOnScroll || shell.scrollTop.value > TITLE_THRESHOLD)

watchEffect(() => (shell.backTo.value = props.backTo ?? null))
onBeforeUnmount(() => (shell.backTo.value = null))
</script>

<template>
  <header :data-scrolled="scrolled || undefined" class="page-header-bar absolute inset-x-0 top-0 z-20 flex items-center gap-2 px-4 sm:px-6">
    <Button v-if="kind === 'back' && backTo" :as="'a'" :href="router.resolve(backTo).href" variant="ghost" size="icon" :aria-label="t('common.back')" :class="['header-pill', backOnMobileOnly && 'md:hidden']" @click="up">
      <Icon name="lucide:arrow-left" class="h-5 w-5" />
    </Button>
    <Button
      v-else-if="kind === 'menu'"
      variant="ghost"
      size="icon"
      :aria-label="t('accessibility.open_navigation')"
      :aria-expanded="shell.drawerOpen.value"
      aria-controls="sidebar-nav"
      class="header-pill md:hidden"
      @click="shell.openDrawer()"
    >
      <Icon name="lucide:menu" class="h-5 w-5" />
    </Button>

    <div class="flex-1 min-w-0 px-1">
      <slot name="title">
        <h1 v-if="title && showTitle" class="truncate text-sm font-semibold text-ink">{{ title }}</h1>
      </slot>
    </div>

    <div v-if="$slots.actions" :class="['flex shrink-0 items-center gap-0.5', pillActions && 'header-pill header-pill--group']"><slot name="actions" /></div>
  </header>
</template>
