<script setup lang="ts">
import { onMounted, ref } from 'vue'
import Button from '@/components/ui/Button.vue'
import { guarded } from '@/composables/useRequest'
import { useTrans } from '@/composables/useTrans'
import { formatDate } from '@/lib/dates'
import { type ArchivedFact, useMemoryStore } from '@/stores/memory'
import { useToastStore } from '@/stores/toasts'

const props = defineProps<{ themeId: number }>()
const emit = defineEmits<{ restored: [] }>()
const { t, locale } = useTrans()
const store = useMemoryStore()
const toasts = useToastStore()

const rows = ref<ArchivedFact[] | null>(null)
const restoring = ref<number | null>(null)

async function load(): Promise<void> {
  await guarded(async () => (rows.value = await store.loadArchive(props.themeId)))
  rows.value ??= []
}

async function restore(row: ArchivedFact): Promise<void> {
  restoring.value = row.id
  try {
    if (await guarded(() => store.restore(row.id, props.themeId))) {
      rows.value = (rows.value ?? []).filter((r) => r.id !== row.id)
      toasts.success(t('memory.flash.restored'))
      emit('restored')
    }
  } finally {
    restoring.value = null
  }
}

onMounted(load)
</script>

<template>
  <div>
    <p class="mb-3 text-body-sm text-ink-secondary">{{ t('memory.archive.hint') }}</p>
    <p v-if="rows === null" class="py-6 text-center text-sm text-ink-secondary">{{ t('common.loading') }}</p>
    <p v-else-if="rows.length === 0" class="py-6 text-center text-sm text-ink-secondary">{{ t('memory.archive.empty') }}</p>
    <ul v-else class="divide-y divide-line overflow-hidden rounded-xl bg-field shadow-xs ring-1 ring-line">
      <li v-for="row in rows" :key="row.id" class="flex items-start gap-3 px-4 py-3">
        <div class="min-w-0 flex-1">
          <p class="text-sm leading-[1.55] text-ink">{{ row.content }}</p>
          <p class="text-xs text-ink-secondary">{{ t(`memory.archive.reason.${row.reason}`) }} · {{ formatDate(row.archived_at, locale) }}</p>
          <p v-if="row.replaced_by" class="text-xs text-ink-secondary">{{ t('memory.archive.kept_as', { text: row.replaced_by }) }}</p>
        </div>
        <Button variant="secondary" :disabled="restoring !== null" @click="restore(row)">{{ t('memory.archive.restore') }}</Button>
      </li>
    </ul>
  </div>
</template>
