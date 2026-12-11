<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, reactive, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { api, call } from '@/api/client'
import FormPage from '@/components/layout/FormPage.vue'
import Field from '@/components/ui/Field.vue'
import FormSection from '@/components/ui/FormSection.vue'
import Icon from '@/components/ui/Icon.vue'
import Input from '@/components/ui/Input.vue'
import { useForm } from '@/composables/useForm'
import { useTrans } from '@/composables/useTrans'
import { useToastStore } from '@/stores/toasts'

type Discovered = { url: string; title: string }

const { t } = useTrans()
const route = useRoute()
const router = useRouter()
const toasts = useToastStore()
const form = useForm()
const id = computed(() => (typeof route.params.id === 'string' ? route.params.id : null))
const values = reactive({ label: '', url: '' })
const status = ref<{ kind: 'searching' | 'found' | 'none'; text: string } | null>(null)
const choices = ref<Discovered[]>([])
const loading = ref(id.value !== null)

onMounted(async () => {
  if (!id.value) return
  try {
    const { feeds } = await call(api.GET('/api/web/feeds'))
    const feed = feeds.find((f) => String(f.id) === id.value)
    if (feed) Object.assign(values, { label: feed.label, url: feed.url })
  } finally {
    loading.value = false
  }
})

let controller: AbortController | null = null
let lastUrl: string | null = null
onBeforeUnmount(() => controller?.abort())

// only a blank label is filled: a name the user typed is never clobbered
function apply(feed: Discovered): void {
  values.url = feed.url
  if (values.label.trim() === '' && feed.title) values.label = feed.title
}

function domain(url: string): string {
  try {
    return new URL(url).host
  } catch {
    return url
  }
}

// feed autodiscovery: pointed at a page, the field finds the feed(s) it advertises
async function discover(): Promise<void> {
  const url = values.url.trim()
  if (!url || url === lastUrl) return
  lastUrl = url
  controller?.abort()
  controller = new AbortController()
  choices.value = []
  status.value = { kind: 'searching', text: t('js.feed.searching') }
  try {
    const { feeds } = await call(api.GET('/api/web/feeds/discover', { params: { query: { url } }, signal: controller.signal }))
    if (feeds.length === 0) status.value = { kind: 'none', text: t('js.feed.none') }
    else if (feeds.length === 1) {
      apply(feeds[0])
      status.value = { kind: 'found', text: t('js.feed.one', { title: feeds[0].title || feeds[0].url }) }
    } else {
      status.value = { kind: 'found', text: t('feed.discovered', { count: feeds.length, domain: domain(url) }) }
      choices.value = feeds
    }
  } catch (e) {
    if ((e as Error).name !== 'AbortError') status.value = { kind: 'none', text: t('js.feed.none') }
  }
}

function choose(feed: Discovered): void {
  apply(feed)
  // the field now holds a feed address: leaving it must not search again
  lastUrl = feed.url
}

const detailRoute = (target: string) => ({ name: 'feed', params: { id: target } })
const cancelTo = computed(() => (id.value ? detailRoute(id.value) : { name: 'customize', query: { tab: 'feeds' } }))
// "no feed found" is the field's own error; the other states are progress, not a fault
const urlErrors = computed(() => [...form.fieldErrors('url'), ...(status.value?.kind === 'none' ? [status.value.text] : [])])

async function submit(): Promise<void> {
  const body = { ...values }
  let target = id.value
  const ok = await form.submit(async () => {
    if (id.value) {
      await call(api.PUT('/api/web/feeds/{id}', { params: { path: { id: id.value } }, body }))
    } else {
      target = String((await call(api.POST('/api/web/feeds', { body }))).id ?? '')
    }
  })
  if (!ok) return
  toasts.success(t(id.value ? 'feed.flash.updated' : 'feed.flash.created'))
  await router.push(target ? detailRoute(target) : { name: 'customize', query: { tab: 'feeds' } })
}
</script>

<template>
  <FormPage
    form-id="feed-form"
    :parent-label="t('sidebar.section.customize')"
    :parent-to="{ name: 'customize', query: { tab: 'feeds' } }"
    :current="id ? t('feed.edit') : t('feed.new')"
    :title="id ? t('feed.edit') : t('feed.new')"
    :description="t('feed.form.intro')"
    :cancel-to="cancelTo"
    :submit-label="id ? t('common.save') : t('common.add')"
    :submitting="form.submitting"
    :loading="loading"
    :form-error="form.formError"
    @submit="submit"
  >
    <FormSection :title="t('feed.form.section_connection')" :description="t('feed.form.section_connection_help')">
      <Field :label="t('feed.form.url')" for="url" required :help="t('feed.form.url_help')" :errors="urlErrors">
        <Input id="url" v-model="values.url" type="url" required autocomplete="off" :invalid="urlErrors.length > 0" @blur="discover" />
      </Field>
      <p v-if="status && status.kind !== 'none'" role="status" aria-live="polite" class="flex items-center gap-1.5 text-meta text-ink-secondary">
        <Icon :name="status.kind === 'searching' ? 'lucide:loader-circle' : 'lucide:search-check'" :class="['h-4 w-4 shrink-0', status.kind === 'searching' && 'animate-spin']" />{{ status.text }}
      </p>
      <div v-if="choices.length > 0" class="flex flex-col gap-2">
        <button
          v-for="feed in choices"
          :key="feed.url"
          type="button"
          :aria-pressed="values.url === feed.url"
          :class="['flex w-full min-w-0 items-center gap-3 rounded-lg px-3.5 py-2.5 text-left transition-colors', values.url === feed.url ? 'bg-selected ring-1 ring-brand' : 'ring-1 ring-line hover:bg-hover']"
          @click="choose(feed)"
        >
          <Icon :name="values.url === feed.url ? 'lucide:circle-check' : 'lucide:circle'" :class="['h-4 w-4 shrink-0', values.url === feed.url ? 'text-brand-ink' : 'text-ink-tertiary']" />
          <span class="flex min-w-0 flex-1 flex-col">
            <span class="truncate text-body-sm font-medium text-ink">{{ feed.title || feed.url }}</span>
            <span class="truncate text-xs text-ink-secondary">{{ feed.url }}</span>
          </span>
        </button>
      </div>
      <Field :label="t('feed.form.label')" for="label" required :help="t('feed.form.label_help')" :errors="form.fieldErrors('label')">
        <Input id="label" v-model="values.label" required maxlength="255" :invalid="form.fieldErrors('label').length > 0" />
      </Field>
    </FormSection>
  </FormPage>
</template>
