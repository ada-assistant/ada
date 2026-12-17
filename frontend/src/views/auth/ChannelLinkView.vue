<script setup lang="ts">
import { computed, ref } from 'vue'
import { RouterLink, useRoute } from 'vue-router'
import { ApiError, api, call } from '@/api/client'
import Button from '@/components/ui/Button.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import FormSection from '@/components/ui/FormSection.vue'
import Icon from '@/components/ui/Icon.vue'
import ListingHeader from '@/components/ui/ListingHeader.vue'
import PageBody from '@/components/ui/PageBody.vue'
import PageHeader from '@/components/ui/PageHeader.vue'
import { useRequest } from '@/composables/useRequest'
import { useTrans } from '@/composables/useTrans'
import { appName } from '@/lib/conversationSurface'
import { ReauthCancelled, withReauth } from '@/lib/reauth'

const { t } = useTrans()
const route = useRoute()
const token = String(route.query.token ?? '')

// looked at, not spent: the page may load again after an SSO sign-in confirmed the identity
const { data: link, loading } = useRequest(() => call(api.GET('/api/web/channels/link', { params: { query: { token } } })))
const outcome = ref<'linked' | 'expired' | 'taken' | null>(null)
const acting = ref(false)
const app = computed(() => appName(link.value?.channel))
const account = computed(() => link.value?.display_name || t('channel_link.unnamed'))

async function confirm(): Promise<void> {
  acting.value = true
  try {
    // linking lets that account read the memory: a sign-in older than 15 minutes is confirmed in a dialog
    await withReauth(() => call(api.POST('/api/web/channels/link', { body: { token } })))
    outcome.value = 'linked'
  } catch (e) {
    if (e instanceof ReauthCancelled) return
    if (!(e instanceof ApiError)) throw e
    outcome.value = e.status === 409 ? 'taken' : 'expired'
  } finally {
    acting.value = false
  }
}
</script>

<template>
  <PageHeader />
  <PageBody>
    <template v-if="outcome === 'linked'">
      <EmptyState icon="lucide:check-circle-2" :title="t('channel_link.linked.title')" :description="t('channel_link.linked.help', { app })" />
      <div class="mt-6 flex justify-center">
        <Button :as="RouterLink" :to="{ name: 'profile', hash: '#channels' }" variant="secondary">{{ t('channel_link.linked.manage') }}</Button>
      </div>
    </template>

    <EmptyState v-else-if="outcome === 'taken'" icon="lucide:circle-x" :title="t('channel_link.taken.title')" :description="t('channel_link.taken.help')" />

    <EmptyState
      v-else-if="outcome === 'expired' || (!loading && !link)"
      icon="lucide:link-2-off"
      :title="t('channel_link.expired.title')"
      :description="t('channel_link.expired.help')"
    />

    <template v-else-if="link">
      <ListingHeader :title="t('channel_link.confirm.title', { app })" :description="t('channel_link.confirm.help')" />
      <FormSection :title="account">
        <p class="text-sm text-ink-secondary">{{ t('channel_link.confirm.warning', { app }) }}</p>
        <template #footer>
          <Button :disabled="acting" data-confirm @click="confirm"><Icon name="lucide:link-2" class="h-4 w-4" />{{ t('channel_link.confirm.submit') }}</Button>
        </template>
      </FormSection>
    </template>
  </PageBody>
</template>
