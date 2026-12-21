<script setup lang="ts">
import { computed } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import AdaLogo from '@/components/ui/AdaLogo.vue'
import Avatar from '@/components/ui/Avatar.vue'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import Icon from '@/components/ui/Icon.vue'
import Menu from '@/components/ui/Menu.vue'
import SectionHeading from '@/components/ui/SectionHeading.vue'
import Skeleton from '@/components/ui/Skeleton.vue'
import SkeletonGroup from '@/components/ui/SkeletonGroup.vue'
import SkeletonText from '@/components/ui/SkeletonText.vue'
import MenuItem from '@/components/ui/menu/MenuItem.vue'
import MenuSeparator from '@/components/ui/menu/MenuSeparator.vue'
import MenuTrigger from '@/components/ui/menu/MenuTrigger.vue'
import { useShell } from '@/composables/useShell'
import { useTrans } from '@/composables/useTrans'
import { initials } from '@/lib/initials'
import { dismissOverlays } from '@/lib/overlays'
import { useAuthStore } from '@/stores/auth'
import { useInboxStore } from '@/stores/inbox'
import { useSidebarStore } from '@/stores/sidebar'
import ConversationItem from './ConversationItem.vue'

const { t } = useTrans()
const auth = useAuthStore()
const sidebar = useSidebarStore()
const inbox = useInboxStore()
const shell = useShell()
const route = useRoute()
const router = useRouter()

const user = computed(() => auth.session?.user)
const displayName = computed(() => user.value?.name || user.value?.email || '')
const userInitials = computed(() => initials(user.value))

const nav = computed(() => [
  { to: { name: 'conversations' }, icon: 'lucide:messages-square', label: 'sidebar.all_conversations', active: route.path.startsWith('/conversations'), count: 0 },
  { to: { name: 'projects' }, icon: 'lucide:folder', label: 'sidebar.projects', active: route.path.startsWith('/projects'), count: 0 },
  { to: { name: 'library' }, icon: 'lucide:library', label: 'sidebar.library', active: route.path.startsWith('/library'), count: 0 },
  { to: { name: 'scheduled-tasks' }, icon: 'lucide:calendar-clock', label: 'sidebar.scheduled_tasks', active: route.path.startsWith('/scheduled-tasks'), count: 0 },
  { to: { name: 'notifications' }, icon: 'lucide:bell', label: 'sidebar.inbox', active: route.path.startsWith('/notifications'), count: inbox.unread },
  { to: { name: 'customize' }, icon: 'lucide:sliders-horizontal', label: 'sidebar.section.customize', active: route.path.startsWith('/settings/'), count: 0 },
])

async function logout(): Promise<void> {
  await auth.logout()
  await router.push({ name: 'login' })
}

// the shape of the conversation rows: no gap, a line of text each, varied widths so it reads as titles
const skeletonWidths = ['w-3/4', 'w-3/5', 'w-5/6', 'w-1/2', 'w-2/3', 'w-4/5', 'w-2/5', 'w-7/12']
</script>

<template>
  <!-- bg-fill is nearly the sidebar's own colour on desktop: the bars need the hover shade to show -->
  <aside class="flex h-full w-full flex-col shrink-0 border-line bg-surface md:w-71.75 md:border-r md:bg-sidebar md:[&_.animate-pulse]:bg-sidebar-hover">
    <div class="flex h-13 shrink-0 items-center justify-between pr-2.5 pl-4" style="margin-top: env(safe-area-inset-top)">
      <AdaLogo />
      <div class="flex items-center gap-1">
        <Button variant="ghost" size="icon" :aria-label="t('palette.open')" :title="t('palette.open')" class="hover:bg-sidebar-hover" @click="shell.openPalette()">
          <Icon name="lucide:search" class="h-4.5 w-4.5" />
        </Button>
        <Button variant="ghost" size="icon" :aria-label="t('sidebar.close_navigation')" class="hover:bg-sidebar-hover md:hidden" @click="shell.closeDrawer()">
          <Icon name="lucide:x" class="h-4.5 w-4.5" />
        </Button>
      </div>
    </div>

    <div class="flex min-h-0 flex-1 flex-col">
      <div class="no-scrollbar flex-1 overflow-y-auto px-2 pb-2 pt-1">
        <nav class="space-y-0.5" :aria-label="t('sidebar.navigation')">
          <RouterLink
            v-for="item in nav"
            :key="item.label"
            :to="item.to"
            :aria-current="item.active ? 'page' : undefined"
            :class="['flex h-8 w-full items-center gap-2.5 rounded-md px-2 text-sm transition-colors pointer-coarse:h-11', item.active ? 'bg-selected font-medium text-ink' : 'text-ink hover:bg-sidebar-hover']"
          >
            <Icon :name="item.icon" class="h-4 w-4 shrink-0 text-ink-secondary" />
            <span class="min-w-0 flex-1 truncate">{{ t(item.label) }}</span>
            <Badge v-if="item.count > 0" variant="brand" :aria-label="t('sidebar.unread_count', { count: item.count })">{{ item.count }}</Badge>
          </RouterLink>
        </nav>

        <div v-if="sidebar.loaded" class="no-scrollbar pt-4">
          <template v-if="sidebar.favorites.length > 0">
            <div class="px-2 pt-3 pb-1.5"><SectionHeading>{{ t('sidebar.section.favorites') }}</SectionHeading></div>
            <ConversationItem v-for="c in sidebar.favorites" :key="c.uuid" :conversation="c" :responding="c.responding" />
          </template>
          <div v-if="sidebar.recents.length > 0" :class="['px-2 pb-1.5', sidebar.favorites.length > 0 ? 'pt-1' : 'pt-3']"><SectionHeading>{{ t('sidebar.section.recents') }}</SectionHeading></div>
          <ConversationItem v-for="c in sidebar.recents" :key="c.uuid" :conversation="c" :responding="c.responding" />
          <RouterLink
            v-if="sidebar.hasMore"
            :to="{ name: 'conversations' }"
            class="flex h-8 w-full items-center rounded-md px-2 text-sm text-ink-secondary transition-colors hover:bg-sidebar-hover hover:text-ink pointer-coarse:h-11"
          >
            {{ t('sidebar.see_all') }}
          </RouterLink>
        </div>
        <SkeletonGroup v-else class="no-scrollbar pt-4">
          <div class="px-2 pt-3 pb-1.5"><SectionHeading><SkeletonText class="text-2xs" width="w-16" /></SectionHeading></div>
          <div v-for="(width, i) in skeletonWidths" :key="i" data-skeleton-row class="flex h-8 items-center px-2 text-sm pointer-coarse:h-11 pointer-coarse:text-body">
            <SkeletonText class="w-full" :width="width" />
          </div>
        </SkeletonGroup>
      </div>

      <div class="shrink-0 px-3 py-2">
        <Button :as="RouterLink" :to="{ name: 'new' }" pill block @click="dismissOverlays()">
          <Icon name="lucide:square-pen" />
          {{ t('sidebar.new_conversation') }}
        </Button>
      </div>
    </div>

    <div class="shrink-0 border-t border-line px-2 pt-1.5 pb-[max(10px,env(safe-area-inset-bottom))]">
      <div v-if="!user" data-skeleton-user class="flex h-11 w-full items-center gap-2.5 px-2" aria-hidden="true">
        <Skeleton class="h-7 w-7 shrink-0 rounded-full" />
        <SkeletonText class="min-w-0 flex-1 text-sm" width="w-1/2" />
      </div>
      <Menu v-else panel-width="w-[269px]" placement="top" align="start" panel-id="user-menu-panel" :label="t('sidebar.account_menu')">
        <template #trigger>
          <MenuTrigger
            aria-controls="user-menu-panel"
            :aria-label="t('sidebar.account_menu')"
            class="flex h-11 w-full items-center gap-2.5 rounded-lg px-2 transition-colors hover:bg-sidebar-hover aria-expanded:bg-hover"
          >
            <Avatar :initials="userInitials" size="sm" />
            <span class="min-w-0 flex-1 truncate text-left text-sm font-medium text-ink">{{ displayName }}</span>
            <Icon name="lucide:chevrons-up-down" class="h-4 w-4 shrink-0 text-ink-secondary" />
          </MenuTrigger>
        </template>
        <div class="px-2.5 py-2" role="presentation">
          <p class="truncate text-body-sm font-semibold text-ink">{{ displayName }}</p>
          <p class="truncate text-caption text-ink-secondary">{{ user?.email }}</p>
        </div>
        <MenuSeparator />
        <MenuItem :as="RouterLink" :to="{ name: 'profile' }"><Icon name="lucide:user" class="h-4 w-4 shrink-0" />{{ t('sidebar.menu.my_profile') }}</MenuItem>
        <MenuItem :as="RouterLink" :to="{ name: 'memory' }"><Icon name="lucide:brain" class="h-4 w-4 shrink-0" />{{ t('sidebar.menu.memory') }}</MenuItem>
        <MenuItem v-if="user?.is_admin" :as="RouterLink" :to="{ name: 'admin' }"><Icon name="lucide:shield" class="h-4 w-4 shrink-0" />{{ t('sidebar.menu.administration') }}</MenuItem>
        <MenuItem class="pointer-coarse:hidden" @click="shell.openShortcuts"><Icon name="lucide:keyboard" class="h-4 w-4 shrink-0" />{{ t('shortcuts.title') }}</MenuItem>
        <MenuSeparator />
        <MenuItem destructive @click="logout"><Icon name="lucide:log-out" class="h-4 w-4 shrink-0" />{{ t('sidebar.menu.sign_out') }}</MenuItem>
      </Menu>
    </div>
  </aside>
</template>
