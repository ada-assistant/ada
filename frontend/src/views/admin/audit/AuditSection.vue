<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { api, call } from '@/api/client'
import AuditEventList from '@/components/audit/AuditEventList.vue'
import Button from '@/components/ui/Button.vue'
import ErrorState from '@/components/ui/ErrorState.vue'
import Field from '@/components/ui/Field.vue'
import Icon from '@/components/ui/Icon.vue'
import Input from '@/components/ui/Input.vue'
import ListingSearch from '@/components/ui/ListingSearch.vue'
import Select from '@/components/ui/Select.vue'
import RowListSkeleton from '@/components/ui/skeleton/RowListSkeleton.vue'
import Tabs from '@/components/ui/Tabs.vue'
import { useCursorList } from '@/composables/useCursorList'
import { useQueryChoice } from '@/composables/useQueryChoice'
import { useTrans } from '@/composables/useTrans'
import { keepScroll } from '@/lib/pageScroll'

const families = ['login', 'account', 'password', 'email', 'totp', 'passkey', 'identity', 'session', 'data', 'channel', 'device', 'connector', 'tool', 'admin'] as const

const { t } = useTrans()
const route = useRoute()
const router = useRouter()

const outcome = useQueryChoice('outcome', ['all', 'failure'])
const outcomes = computed(() => (['all', 'failure'] as const).map((value) => ({ value, label: t(`audit.view.${value}`) })))
const family = useQueryChoice('family', ['all', ...families])

const queryText = (key: string) =>
  computed({
    get: () => String(route.query[key] ?? ''),
    set: (value: string) => {
      const query = { ...route.query }
      if (value === '') delete query[key]
      else query[key] = value
      keepScroll()
      void router.replace({ query })
    },
  })
const from = queryText('from')
const to = queryText('to')
const user = queryText('user')

const search = ref(user.value)
let typing: ReturnType<typeof setTimeout> | undefined
watch(search, (value) => {
  clearTimeout(typing)
  typing = setTimeout(() => (user.value = value.trim()), 300)
})

const filters = computed(() => ({
  ...(outcome.value === 'failure' && { outcome: outcome.value }),
  ...(family.value !== 'all' && { family: family.value }),
  ...(user.value && { user: user.value }),
  ...(from.value && { from: from.value }),
  ...(to.value && { to: to.value }),
}))
const exportUrl = computed(() => {
  const query = new URLSearchParams(filters.value).toString()
  return `/api/web/admin/audit/export${query ? `?${query}` : ''}`
})

const { items, hasMore, loading, error, reload, more } = useCursorList((before) => call(api.GET('/api/web/admin/audit', { params: { query: { ...filters.value, before } } })))
watch(() => JSON.stringify(filters.value), reload)
</script>

<template>
  <div class="relative flex min-h-9 items-center justify-end gap-2 pointer-coarse:min-h-11">
    <div class="flex min-w-0 flex-1 items-center"><Tabs v-model="outcome" :label="t('audit.view_label')" :options="outcomes" /></div>
    <ListingSearch v-model="search" :placeholder="t('audit.search')" />
    <Button as="a" :href="exportUrl" download data-export><Icon name="lucide:download" class="max-sm:hidden" />{{ t('audit.export') }}</Button>
  </div>

  <div class="field-grid">
    <Field :label="t('audit.filter.family')" for="audit_family">
      <Select id="audit_family" v-model="family">
        <option value="all">{{ t('audit.family.all') }}</option>
        <option v-for="name in families" :key="name" :value="name">{{ t(`audit.family.${name}`) }}</option>
      </Select>
    </Field>
    <Field :label="t('audit.filter.from')" for="audit_from"><Input id="audit_from" v-model="from" type="date" /></Field>
    <Field :label="t('audit.filter.to')" for="audit_to"><Input id="audit_to" v-model="to" type="date" /></Field>
  </div>

  <RowListSkeleton v-if="loading" :count="6" :actions="1" />
  <ErrorState v-else-if="error && items.length === 0" :error="error" @retry="reload" />
  <p v-else-if="items.length === 0" class="py-10 text-center text-sm text-ink-secondary">{{ t('audit.empty') }}</p>
  <template v-else>
    <AuditEventList :events="items" people />
    <p v-if="error" role="alert" class="text-sm text-danger-ink">{{ error.message }}</p>
    <div v-if="hasMore" class="flex justify-center"><Button variant="secondary" data-more @click="more">{{ t('audit.more') }}</Button></div>
  </template>
</template>
