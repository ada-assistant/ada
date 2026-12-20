<script setup lang="ts">
import { computed } from 'vue'
import { RouterLink, useRouter } from 'vue-router'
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

  <ul class="overflow-hidden rounded-xl bg-field shadow-xs ring-1 ring-line">
    <li v-for="section in profileSections" :key="section.id" class="shadow-[0_-1px_0_var(--color-line)] first:shadow-none">
      <RouterLink :to="{ name: `profile-${section.id}` }" class="flex h-12 items-center gap-3 px-4.5 text-body text-ink transition-colors hover:bg-hover pointer-coarse:h-14">
        <Icon :name="section.icon" class="h-4.5 w-4.5 text-ink-secondary" />
        <span class="flex-1">{{ t(section.label) }}</span>
        <Icon name="lucide:chevron-right" class="h-4 w-4 text-ink-tertiary" />
      </RouterLink>
    </li>
  </ul>
</template>
