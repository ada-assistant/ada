<script setup lang="ts">
import Button from '@/components/ui/Button.vue'
import { useTrans } from '@/composables/useTrans'
import { useUpdatePrompt } from '@/composables/useSwUpdate'

const { t } = useTrans()
const { reload, dismiss } = useUpdatePrompt()
const markUrl = `url(${import.meta.env.BASE_URL}icons/logo.svg)`
</script>

<template>
  <div class="update-prompt pointer-events-auto flex w-full max-w-[400px] items-start gap-3.5 rounded-xl bg-field p-4 shadow-3" role="status" aria-live="polite">
    <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg bg-brand-soft text-brand-ink" aria-hidden="true">
      <span class="ada-logo__mark text-[1.1rem]" :style="{ '--ada-mark-url': markUrl }" />
    </span>
    <div class="min-w-0 flex-1">
      <p class="text-sm leading-5 font-semibold text-ink">{{ t('pwa.update.available') }}</p>
      <p class="mt-0.5 text-meta leading-4 text-ink-secondary">{{ t('pwa.update.description') }}</p>
      <div class="mt-3 flex justify-end gap-2">
        <Button variant="ghost" data-haptic @click="dismiss">{{ t('pwa.update.later') }}</Button>
        <Button data-haptic @click="reload">{{ t('pwa.update.reload') }}</Button>
      </div>
    </div>
  </div>
</template>

<style scoped>
/* a transition component would pull Vue's transition runtime into the entry chunk for a one-off card */
.update-prompt {
  animation: update-prompt-in 0.2s ease-out;
}
@keyframes update-prompt-in {
  from {
    opacity: 0;
    transform: translateY(0.75rem);
  }
}
@media (prefers-reduced-motion: reduce) {
  .update-prompt {
    animation-name: update-prompt-fade;
  }
  @keyframes update-prompt-fade {
    from {
      opacity: 0;
    }
  }
}
</style>
