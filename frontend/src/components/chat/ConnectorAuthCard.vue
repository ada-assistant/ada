<script setup lang="ts">
import { ref } from 'vue'
import { useRoute } from 'vue-router'
import Button from '@/components/ui/Button.vue'
import Icon from '@/components/ui/Icon.vue'
import { useConnectorActions } from '@/composables/useConnectorActions'
import { useTrans } from '@/composables/useTrans'
import type { ConnectorAuth } from '@/lib/events'

const props = defineProps<{ auth: ConnectorAuth }>()
const { t } = useTrans()
const route = useRoute()
const actions = useConnectorActions()
const busy = ref(false)

// signing in leaves the app: it comes back to this very conversation
async function connect(): Promise<void> {
  busy.value = true
  const redirected = await actions.connect(props.auth.connector_id, route.path)
  if (!redirected) busy.value = false
}
</script>

<template>
  <div :id="`connector-auth-${auth.connector_id}`" class="flex flex-wrap items-center gap-3 rounded-xl bg-field px-5 py-4 shadow-1 ring-1 ring-warning-line">
    <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-warning-soft"><Icon name="lucide:log-in" class="h-[18px] w-[18px] text-warning-ink" /></span>
    <div class="min-w-0 flex-1">
      <p class="text-xs font-medium text-warning-ink">{{ t('connector.auth_card.title') }}</p>
      <p class="truncate text-body font-semibold text-ink">{{ t('connector.auth_card.text', { name: auth.label }) }}</p>
    </div>
    <Button :disabled="busy" @click="connect">{{ t('connector.connect') }}</Button>
  </div>
</template>
