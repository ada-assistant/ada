<script setup lang="ts">
import { useRouter } from 'vue-router'
import ChatSkeleton from '@/components/chat/ChatSkeleton.vue'
import Sidebar from '@/components/sidebar/Sidebar.vue'
import SkeletonGroup from '@/components/ui/SkeletonGroup.vue'

// the guard has not answered yet, so the route is known only by its address: a conversation gets its thread, anything else a blank page its own skeleton takes over
const router = useRouter()
const onChat = router.resolve(router.options.history.location).name === 'chat'
</script>

<template>
  <!-- first paint, before the guard has answered /me: the real sidebar (its links are static) in the state it has before its list lands, padded clear of the rows iOS samples for the status bar -->
  <SkeletonGroup class="app-shell flex h-app overflow-hidden">
    <div inert class="hidden md:block"><Sidebar /></div>
    <div class="relative flex min-w-0 flex-1 flex-col overflow-hidden">
      <ChatSkeleton v-if="onChat" />
    </div>
  </SkeletonGroup>
</template>
