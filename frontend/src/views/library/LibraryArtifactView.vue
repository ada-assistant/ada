<script setup lang="ts">
import { computed, onBeforeUnmount, watchEffect } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import ArtifactPanel from '@/components/artifact/ArtifactPanel.vue'
import Button from '@/components/ui/Button.vue'
import Icon from '@/components/ui/Icon.vue'
import { useShell } from '@/composables/useShell'
import { useTrans } from '@/composables/useTrans'
import { goUp } from '@/lib/pageScroll'

/**
 * One artifact on its own page. The panel's bar is the page's: a second one above it would only take rows
 * from the artifact, so the way back sits in it and the shell is told where it leads (the edge swipe).
 */
const route = useRoute()
const router = useRouter()
const shell = useShell()
const { t } = useTrans()

const LIBRARY = { name: 'library' }
const id = computed(() => String(route.params.uuid))
const back = () => void goUp(router, LIBRARY)

watchEffect(() => (shell.backTo.value = LIBRARY))
onBeforeUnmount(() => (shell.backTo.value = null))
</script>

<template>
  <ArtifactPanel :id="id" class="min-h-0 flex-1" @deleted="back">
    <template #leading>
      <Button variant="ghost" size="icon" class="shrink-0" :aria-label="t('library.back')" :title="t('library.back')" @click="back">
        <Icon name="lucide:arrow-left" class="h-5 w-5" />
      </Button>
    </template>
  </ArtifactPanel>
</template>
