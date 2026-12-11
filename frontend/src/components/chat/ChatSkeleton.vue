<script setup lang="ts">
import { useTrans } from '@/composables/useTrans'
import MessageListSkeleton from '@/components/ui/skeleton/MessageListSkeleton.vue'
import Composer from './Composer.vue'

const { t } = useTrans()
</script>

<template>
  <div class="app-scroll-top flex flex-1 min-h-0 flex-col justify-between overflow-hidden bg-surface">
    <MessageListSkeleton />
    <div class="chat-composer-footer shrink-0 px-4 pb-[max(14px,env(safe-area-inset-bottom))]">
      <Composer loading :busy="false" :tier="null" :reasoning="null" :placeholder="t('chat.composer.placeholder_reply')" />
      <p class="mx-auto max-w-3xl px-2 pt-1.5 text-center text-2xs text-ink-secondary">{{ t('chat.composer.disclaimer') }}</p>
    </div>
  </div>
</template>
