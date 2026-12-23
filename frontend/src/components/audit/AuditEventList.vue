<script setup lang="ts">
import { ref } from 'vue'
import type { components } from '@/api/schema'
import Badge from '@/components/ui/Badge.vue'
import Icon from '@/components/ui/Icon.vue'
import ItemList from '@/components/ui/ItemList.vue'
import ItemRow from '@/components/ui/ItemRow.vue'
import { useTrans } from '@/composables/useTrans'
import { formatDateTime } from '@/lib/dates'

type AuditEvent = components['schemas']['AuditEventResource']

// `people`: whose account and by whom, which only the administrator's journal needs
const props = defineProps<{ events: AuditEvent[]; people?: boolean }>()
const { t, locale } = useTrans()
const open = ref<number | null>(null)

// one's own e-mail as the target says nothing on one's own page, and twice over in the journal
function meta(event: AuditEvent): string {
  const target = !props.people && event.target === event.subject ? null : event.target
  const parts = [formatDateTime(event.occurred_at, locale.value), props.people ? (event.actor ?? event.subject) : null, target ?? event.ip]
  return [...new Set(parts.filter(Boolean))].join(' · ')
}

const isNewBrowser = (event: AuditEvent): boolean => event.details.some((detail) => detail.key === 'new_browser')

function fields(event: AuditEvent): { key: string; label: string; value: string }[] {
  return [
    { key: 'actor', label: t('audit.field.actor'), value: event.actor },
    { key: 'subject', label: t('audit.field.subject'), value: props.people ? event.subject : null },
    { key: 'target', label: t('audit.field.target'), value: event.target },
    { key: 'origin', label: t('audit.field.origin'), value: t(`audit.origin.${event.origin}`) },
    { key: 'ip', label: t('audit.field.ip'), value: event.ip },
    { key: 'browser', label: t('audit.field.browser'), value: event.browser },
    ...event.details,
  ].filter((field): field is { key: string; label: string; value: string } => Boolean(field.value))
}
</script>

<template>
  <ItemList>
    <template v-for="event in events" :key="event.id">
      <ItemRow
        as="button"
        type="button"
        class="w-full text-left"
        :aria-expanded="open === event.id"
        :icon="event.success ? 'lucide:check' : 'lucide:triangle-alert'"
        :title="event.label"
        :meta="meta(event)"
        @click="open = open === event.id ? null : event.id"
      >
        <template #actions>
          <Badge v-if="!event.success" variant="danger">{{ t('audit.failure') }}</Badge>
          <Badge v-else-if="isNewBrowser(event)" variant="warning" data-new-browser>{{ t('audit.new_browser') }}</Badge>
          <Icon :name="open === event.id ? 'lucide:chevron-up' : 'lucide:chevron-down'" class="mx-1 h-4 w-4 text-ink-tertiary" />
        </template>
      </ItemRow>
      <li v-if="open === event.id" class="px-4 pt-1 pb-3" data-audit-details>
        <dl class="grid grid-cols-[auto_1fr] gap-x-4 gap-y-1 text-xs">
          <template v-for="field in fields(event)" :key="field.key">
            <dt class="text-ink-secondary">{{ field.label }}</dt>
            <dd class="min-w-0 break-words text-ink">{{ field.value }}</dd>
          </template>
        </dl>
      </li>
    </template>
  </ItemList>
</template>
