<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { ApiError, api, call } from '@/api/client'
import type { components } from '@/api/schema'
import Button from '@/components/ui/Button.vue'
import ErrorState from '@/components/ui/ErrorState.vue'
import Field from '@/components/ui/Field.vue'
import Icon from '@/components/ui/Icon.vue'
import Input from '@/components/ui/Input.vue'
import Select from '@/components/ui/Select.vue'
import RowListSkeleton from '@/components/ui/skeleton/RowListSkeleton.vue'
import UsageRows from '@/components/usage/UsageRows.vue'
import { useQueryChoice } from '@/composables/useQueryChoice'
import { useTrans } from '@/composables/useTrans'
import { keepScroll } from '@/lib/pageScroll'
import { formatCost, formatUsageDay, formatUsageMonth, usageFigures, type UsageRow } from '@/lib/usage'

type Usage = components['schemas']['AdminUsageResource']

const groups = ['user', 'model', 'tier', 'source', 'day', 'month'] as const

const { t, locale } = useTrans()
const route = useRoute()
const router = useRouter()
const group = useQueryChoice('group', groups)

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

const period = computed(() => ({ ...(from.value && { from: from.value }), ...(to.value && { to: to.value }) }))
const exportUrl = computed(() => {
  const query = new URLSearchParams(period.value).toString()
  return `/api/web/admin/usage/export${query ? `?${query}` : ''}`
})

const data = ref<Usage | null>(null)
const error = ref<ApiError | null>(null)
let asked = 0

async function load(): Promise<void> {
  const mine = ++asked
  try {
    const answer = await call(api.GET('/api/web/admin/usage', { params: { query: { ...period.value, group_by: group.value } } }))
    // an older answer must not overwrite the one for the filters now on screen
    if (mine !== asked) return
    data.value = answer
    error.value = null
  } catch (e) {
    if (!(e instanceof ApiError)) throw e
    if (mine !== asked) return
    data.value = null
    error.value = e
  }
}
watch(
  () => JSON.stringify([period.value, group.value]),
  () => {
    data.value = null
    void load()
  },
  { immediate: true },
)

function name(row: UsageRow): string {
  switch (group.value) {
    case 'user':
      return row.label || t(`usage.account.${row.key}`)
    case 'tier':
      return row.label || t('usage.no_tier')
    case 'model':
      return row.key || t('usage.no_model')
    case 'source':
      return t(`usage.source.${row.key}`)
    case 'day':
      return formatUsageDay(row.key, locale.value)
    default:
      return formatUsageMonth(row.key, locale.value)
  }
}
const link = (row: UsageRow) => (group.value === 'user' && /^\d+$/.test(row.key) ? { name: 'admin-user', params: { id: row.key } } : null)
</script>

<template>
  <div class="field-grid">
    <Field :label="t('usage.filter.from')" for="usage_from"><Input id="usage_from" v-model="from" type="date" /></Field>
    <Field :label="t('usage.filter.to')" for="usage_to"><Input id="usage_to" v-model="to" type="date" /></Field>
  </div>
  <div class="flex items-end justify-between gap-2">
    <Field :label="t('usage.filter.group')" for="usage_group">
      <Select id="usage_group" v-model="group">
        <option v-for="choice in groups" :key="choice" :value="choice">{{ t(`usage.group.${choice}`) }}</option>
      </Select>
    </Field>
    <Button as="a" :href="exportUrl" download data-export><Icon name="lucide:download" class="max-sm:hidden" />{{ t('usage.export') }}</Button>
  </div>

  <ErrorState v-if="error" :error="error" @retry="load" />
  <RowListSkeleton v-else-if="!data" :count="5" :actions="1" />
  <p v-else-if="data.rows.length === 0" class="py-10 text-center text-sm text-ink-secondary">{{ t('usage.empty') }}</p>
  <template v-else>
    <p class="flex flex-wrap justify-between gap-x-4 text-sm font-medium text-ink" data-total>
      <span>{{ t('usage.total') }}</span>
      <span class="tabular-nums">{{ t('usage.figures', usageFigures(data.total, locale)) }} · {{ formatCost(data.total.cost, data.currency, locale) }}</span>
    </p>
    <UsageRows :rows="data.rows" :currency="data.currency" :name="name" :to="link" />
    <p class="text-caption text-ink-secondary">{{ t('usage.estimate') }}</p>
  </template>
</template>
