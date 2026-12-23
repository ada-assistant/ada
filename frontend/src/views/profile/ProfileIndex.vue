<script setup lang="ts">
import { computed } from 'vue'
import { useRouter } from 'vue-router'
import SectionsIndex from '@/components/layout/SectionsIndex.vue'
import Avatar from '@/components/ui/Avatar.vue'
import Button from '@/components/ui/Button.vue'
import Icon from '@/components/ui/Icon.vue'
import { useTrans } from '@/composables/useTrans'
import { initials } from '@/lib/initials'
import { useAuthStore } from '@/stores/auth'
import { profileSections } from './sections'

const { t } = useTrans()
const router = useRouter()
const auth = useAuthStore()
const user = computed(() => auth.session?.user)
const userInitials = computed(() => initials(user.value))

async function logout(): Promise<void> {
  await auth.logout()
  await router.push({ name: 'login' })
}
</script>

<template>
  <p class="max-w-[56ch] text-ui text-ink-secondary text-pretty">{{ t('profile.help') }}</p>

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

  <SectionsIndex :sections="profileSections" prefix="profile" />
</template>
