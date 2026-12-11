<script setup lang="ts">
import { computed, onMounted, reactive, ref, watch } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { api, call } from '@/api/client'
import FormPage from '@/components/layout/FormPage.vue'
import Banner from '@/components/ui/Banner.vue'
import Button from '@/components/ui/Button.vue'
import Field from '@/components/ui/Field.vue'
import FormSection from '@/components/ui/FormSection.vue'
import Icon from '@/components/ui/Icon.vue'
import Input from '@/components/ui/Input.vue'
import SegmentedControl from '@/components/ui/SegmentedControl.vue'
import SegmentedOption from '@/components/ui/SegmentedOption.vue'
import Select from '@/components/ui/Select.vue'
import Skeleton from '@/components/ui/Skeleton.vue'
import Textarea from '@/components/ui/Textarea.vue'
import { useForm } from '@/composables/useForm'
import { useTrans } from '@/composables/useTrans'
import { keepScroll } from '@/lib/pageScroll'
import { scheduleSummary } from '@/lib/schedule'
import { defaultMode, useTiersStore } from '@/stores/tiers'
import { useToastStore } from '@/stores/toasts'

type Frequency = 'once' | 'daily' | 'weekly'
type Trigger = 'schedule' | 'feed' | 'calendar' | 'webhook'
type Source = { id?: number | null; label: string }
type Preset = { id: string; icon: string; title: string; description: string; prompt: string; frequency: string; time?: string | null; weekday?: number | null }

const { t, locale } = useTrans()
const route = useRoute()
const router = useRouter()
const toasts = useToastStore()
const tiers = useTiersStore()
const form = useForm()

const id = computed(() => (typeof route.params.id === 'string' ? route.params.id : null))
const values = reactive({
  title: '',
  description: '',
  prompt: '',
  model: '',
  reasoning: '',
  frequency: 'daily' as Frequency,
  once_date: '',
  time: '09:00',
  weekday: 1,
  trigger: 'schedule' as Trigger,
  // '' is "all of them", as the API's null
  feed_id: '' as number | '',
  calendar_id: '' as number | '',
  minutes_before: 15,
  keywords: '',
})
const feeds = ref<Source[]>([])
const calendars = ref<Source[]>([])
const triggerIcons: Record<Trigger, string> = { schedule: 'lucide:clock', feed: 'lucide:rss', calendar: 'lucide:calendar', webhook: 'lucide:webhook' }
const advancedCron = ref(false)
// loading: the models and the presets; fieldsLoading: the values of a task being edited or copied
const loading = ref(true)
const modelsPending = computed(() => loading.value && !tiers.loaded)
const fieldsLoading = computed(() => loading.value && (id.value !== null || typeof route.query.from === 'string'))
const presets = ref<Preset[]>([])
const selectedPreset = ref<string | null>(null)

// Monday first, as the design lays the week out; the values are the API's (0 = Sunday)
const weekdayOrder = [1, 2, 3, 4, 5, 6, 0]
const weekdayShort = (day: number) => new Intl.DateTimeFormat(locale.value, { weekday: 'short' }).format(new Date(2026, 9, 4 + day))

// the reasoning field lists only the modes the selected tier declares, and vanishes when it declares none
const tier = computed(() => tiers.byName(values.model))
const modes = computed(() => tier.value?.reasoning ?? [])
const mode = computed(() => modes.value.find((m) => m.name === values.reasoning))

const pad = (n: number) => String(n).padStart(2, '0')
const onceAt = computed(() => (values.once_date && values.time ? new Date(`${values.once_date}T${values.time}`) : null))
const summary = computed(() =>
  scheduleSummary({ frequency: values.frequency, time: values.time, weekday: values.weekday, once_at: onceAt.value?.toISOString() ?? null }, new Date(), locale.value),
)

const keywordList = computed(() => values.keywords.split(',').map((keyword) => keyword.trim()).filter(Boolean))
// a violation on one keyword comes back as `keywords[0]`
const keywordErrors = computed(() => Object.entries(form.errors).filter(([field]) => field.startsWith('keywords')).flatMap(([, messages]) => messages))

function fill(source: Record<string, unknown>): void {
  const task = source as Partial<Record<'title' | 'description' | 'prompt' | 'model' | 'reasoning' | 'frequency' | 'once_at' | 'time' | 'weekday' | 'trigger' | 'feed_id' | 'calendar_id' | 'minutes_before', string | number | null>>
  values.trigger = (task.trigger as Trigger) ?? 'schedule'
  values.feed_id = typeof task.feed_id === 'number' ? task.feed_id : ''
  values.calendar_id = typeof task.calendar_id === 'number' ? task.calendar_id : ''
  values.minutes_before = Number(task.minutes_before ?? 15)
  values.keywords = Array.isArray(source.keywords) ? source.keywords.join(', ') : ''
  values.title = String(task.title ?? '')
  values.description = String(task.description ?? '')
  values.prompt = String(task.prompt ?? '')
  values.model = String(task.model ?? values.model)
  values.reasoning = String(task.reasoning ?? '')
  values.frequency = (task.frequency as Frequency) ?? 'daily'
  values.time = String(task.time ?? '09:00').slice(0, 5)
  values.weekday = Number(task.weekday ?? 1)
  if (task.once_at) {
    const d = new Date(String(task.once_at))
    values.once_date = `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`
    values.time = `${pad(d.getHours())}:${pad(d.getMinutes())}`
  } else {
    values.once_date = ''
  }
}

function applyPreset(preset: Preset): void {
  // a preset carries no model: the chosen tier stays
  const { model, reasoning } = values
  fill({ ...preset })
  values.model = model
  values.reasoning = reasoning
  selectedPreset.value = preset.id
  keepScroll()
  void router.replace({ query: { preset: preset.id } })
}

onMounted(async () => {
  try {
    const [feedList, calendarList] = await Promise.all([call(api.GET('/api/web/feeds')), call(api.GET('/api/web/calendars')), tiers.load()])
    feeds.value = feedList.feeds
    calendars.value = calendarList.calendars
    values.model = tiers.resolve()?.name ?? ''
    if (id.value) {
      const { task } = await call(api.GET('/api/web/scheduled-tasks/{id}', { params: { path: { id: id.value } } }))
      fill(task as unknown as Record<string, unknown>)
      advancedCron.value = task.has_advanced_cron
      return
    }
    if (typeof route.query.from === 'string') {
      const { task } = await call(api.GET('/api/web/scheduled-tasks/{id}', { params: { path: { id: route.query.from } } }))
      fill(task as unknown as Record<string, unknown>)
    }
    presets.value = (await call(api.GET('/api/web/scheduled-tasks'))).presets
    const wanted = typeof route.query.preset === 'string' ? presets.value.find((p) => p.id === route.query.preset) : undefined
    if (wanted) applyPreset(wanted)
  } finally {
    loading.value = false
  }
})

watch(
  () => values.model,
  () => {
    if (!modes.value.some((m) => m.name === values.reasoning)) values.reasoning = defaultMode(modes.value)?.name ?? ''
  },
)

async function submit(): Promise<void> {
  const clock = values.trigger === 'schedule'
  const polled = values.trigger === 'feed' || values.trigger === 'calendar'
  const body = {
    title: values.title,
    description: values.description,
    prompt: values.prompt,
    model: values.model || null,
    reasoning: modes.value.length > 0 ? values.reasoning || null : null,
    trigger: values.trigger,
    frequency: clock ? values.frequency : null,
    once_at: clock && values.frequency === 'once' && onceAt.value ? onceAt.value.toISOString() : null,
    time: clock && values.frequency !== 'once' ? values.time : null,
    weekday: clock && values.frequency === 'weekly' ? values.weekday : null,
    feed_id: values.trigger === 'feed' && values.feed_id !== '' ? values.feed_id : null,
    calendar_id: values.trigger === 'calendar' && values.calendar_id !== '' ? values.calendar_id : null,
    minutes_before: values.trigger === 'calendar' ? Number(values.minutes_before) : null,
    keywords: polled ? keywordList.value : [],
  }
  let target = id.value
  const ok = await form.submit(async () => {
    if (id.value) {
      await call(api.PUT('/api/web/scheduled-tasks/{id}', { params: { path: { id: id.value } }, body: body as never }))
    } else {
      const created = await call(api.POST('/api/web/scheduled-tasks', { body: body as never }))
      target = String((created as { id?: number }).id ?? '')
    }
  })
  if (!ok) return
  toasts.success(t(id.value ? 'scheduled_task.flash.updated' : 'scheduled_task.flash.created'))
  await router.push(target ? { name: 'scheduled-task', params: { id: target } } : { name: 'scheduled-tasks' })
}
</script>

<template>
  <FormPage
    form-id="scheduled-task-form"
    :parent-label="t('scheduled_task.heading')"
    :parent-to="{ name: 'scheduled-tasks' }"
    :current="id ? t('scheduled_task.edit') : t('scheduled_task.new')"
    :title="id ? t('scheduled_task.edit') : t('scheduled_task.new')"
    :description="t('scheduled_task.help')"
    :cancel-to="id ? `/scheduled-tasks/${id}` : '/scheduled-tasks'"
    :submit-label="id ? t('common.save') : t('scheduled_task.create')"
    :submitting="form.submitting || loading"
    :loading="fieldsLoading"
    :form-error="form.formError"
    @submit="submit"
  >
    <Banner v-if="advancedCron" tone="warning" icon="lucide:triangle-alert">{{ t('scheduled_task.advanced_cron_notice') }}</Banner>

    <div v-if="!id && (loading || presets.length > 0)" class="flex flex-wrap items-center gap-2 rounded-xl bg-fill px-3.5 py-3">
      <span class="flex items-center gap-1.5 pr-1 text-meta font-medium text-ink-secondary"><Icon name="lucide:sparkles" class="h-3.5 w-3.5" />{{ t('scheduled_task.from_preset') }}</span>
      <template v-if="loading">
        <Skeleton v-for="i in 3" :key="i" data-skeleton-preset class="h-8 w-28 rounded-lg bg-fill-strong" />
      </template>
      <Button v-for="preset in presets" :key="preset.id" type="button" :variant="selectedPreset === preset.id ? 'tinted' : 'secondary'" :aria-pressed="selectedPreset === preset.id" @click="applyPreset(preset)">
        <Icon :name="preset.icon" class="h-3.5 w-3.5" />{{ preset.title }}
      </Button>
    </div>

    <FormSection :title="t('scheduled_task.form.section_task')" :description="t('scheduled_task.form.section_task_help')">
      <Field :label="t('form.scheduled_task.title')" for="title" required :help="t('form.scheduled_task.title_help')" :errors="form.fieldErrors('title')">
        <Input id="title" v-model="values.title" required maxlength="255" :invalid="form.fieldErrors('title').length > 0" />
      </Field>
      <Field :label="t('form.scheduled_task.description')" for="description" :help="t('form.scheduled_task.description_help')" :errors="form.fieldErrors('description')">
        <Input id="description" v-model="values.description" maxlength="255" :invalid="form.fieldErrors('description').length > 0" />
      </Field>
      <Field :label="t('form.scheduled_task.prompt')" for="prompt" skeleton="textarea" :skeleton-rows="6" required :help="t('form.scheduled_task.prompt_help')" :errors="form.fieldErrors('prompt')">
        <Textarea id="prompt" v-model="values.prompt" :rows="6" required :invalid="form.fieldErrors('prompt').length > 0" />
      </Field>
    </FormSection>

    <FormSection v-if="modelsPending || tiers.tiers.length > 1 || modes.length > 0" :title="t('scheduled_task.form.section_model')" :description="t('scheduled_task.form.section_model_help')">
      <Field v-if="modelsPending || tiers.tiers.length > 1" :label="t('form.scheduled_task.model')" for="model" :loading="modelsPending" :help="tier ? t(`scheduled_task.privacy.${tier.privacy === 'private' ? 'private' : 'public'}`) : null" :errors="form.fieldErrors('model')">
        <Select id="model" v-model="values.model">
          <option v-for="option in tiers.tiers" :key="option.name" :value="option.name">{{ option.description ? `${option.label} — ${option.description}` : option.label }}</option>
        </Select>
      </Field>
      <Field v-if="modes.length > 0" :label="t('form.scheduled_task.reasoning')" :help="mode?.description || null" :errors="form.fieldErrors('reasoning')">
        <SegmentedControl>
          <SegmentedOption v-for="option in modes" :key="option.name" :active="values.reasoning === option.name" :aria-pressed="values.reasoning === option.name" @click="values.reasoning = option.name">{{ option.label }}</SegmentedOption>
        </SegmentedControl>
      </Field>
    </FormSection>

    <FormSection :title="t('scheduled_task.form.section_trigger')" :description="t('scheduled_task.form.section_trigger_help')">
      <Field :label="t('form.scheduled_task.trigger')" skeleton="segmented" required :help="t(`scheduled_task.trigger_help.${values.trigger}`)" :errors="form.fieldErrors('trigger')">
        <SegmentedControl>
          <SegmentedOption v-for="option in ['schedule', 'feed', 'calendar', 'webhook'] as const" :key="option" :data-trigger="option" :active="values.trigger === option" :aria-pressed="values.trigger === option" @click="values.trigger = option">
            <Icon :name="triggerIcons[option]" class="h-3.5 w-3.5" />{{ t(`enum.task_trigger.${option}`) }}
          </SegmentedOption>
        </SegmentedControl>
      </Field>

      <template v-if="values.trigger === 'feed'">
        <Field :label="t('form.scheduled_task.feed')" for="feed_id" :errors="form.fieldErrors('feed_id')">
          <Select id="feed_id" v-model="values.feed_id" :invalid="form.fieldErrors('feed_id').length > 0">
            <option value="">{{ t('form.scheduled_task.feed_any') }}</option>
            <option v-for="feed in feeds" :key="feed.id ?? feed.label" :value="feed.id">{{ feed.label }}</option>
          </Select>
        </Field>
        <p v-if="!loading && feeds.length === 0" data-no-source class="text-meta text-ink-secondary">
          {{ t('scheduled_task.trigger.no_feed') }}
          <RouterLink :to="{ path: '/settings/customize', query: { tab: 'feeds' } }" class="font-medium text-brand-ink hover:underline">{{ t('scheduled_task.trigger.add_source') }}</RouterLink>
        </p>
      </template>

      <template v-if="values.trigger === 'calendar'">
        <div class="field-grid">
          <Field :label="t('form.scheduled_task.calendar')" for="calendar_id" :errors="form.fieldErrors('calendar_id')">
            <Select id="calendar_id" v-model="values.calendar_id" :invalid="form.fieldErrors('calendar_id').length > 0">
              <option value="">{{ t('form.scheduled_task.calendar_any') }}</option>
              <option v-for="calendar in calendars" :key="calendar.id ?? calendar.label" :value="calendar.id">{{ calendar.label }}</option>
            </Select>
          </Field>
          <Field :label="t('form.scheduled_task.minutes_before')" for="minutes_before" required :errors="form.fieldErrors('minutes_before')">
            <Input id="minutes_before" v-model="values.minutes_before" type="number" min="0" max="1440" required :invalid="form.fieldErrors('minutes_before').length > 0" />
          </Field>
        </div>
        <p v-if="!loading && calendars.length === 0" data-no-source class="text-meta text-ink-secondary">
          {{ t('scheduled_task.trigger.no_calendar') }}
          <RouterLink :to="{ path: '/settings/customize', query: { tab: 'calendars' } }" class="font-medium text-brand-ink hover:underline">{{ t('scheduled_task.trigger.add_source') }}</RouterLink>
        </p>
      </template>

      <Field v-if="values.trigger === 'feed' || values.trigger === 'calendar'" :label="t('form.scheduled_task.keywords')" for="keywords" :help="t('form.scheduled_task.keywords_help')" :errors="keywordErrors">
        <Input id="keywords" v-model="values.keywords" :invalid="keywordErrors.length > 0" />
      </Field>
    </FormSection>

    <FormSection v-if="values.trigger === 'schedule'" :title="t('scheduled_task.form.section_schedule')" :description="t('scheduled_task.form.section_schedule_help')">
      <Field :label="t('form.scheduled_task.frequency')" skeleton="segmented" required :errors="form.fieldErrors('frequency')">
        <SegmentedControl>
          <SegmentedOption v-for="option in ['once', 'daily', 'weekly'] as const" :key="option" :active="values.frequency === option" :aria-pressed="values.frequency === option" @click="values.frequency = option">
            {{ t(`enum.schedule_frequency.${option}`) }}
          </SegmentedOption>
        </SegmentedControl>
      </Field>
      <Field v-if="values.frequency === 'weekly'" :label="t('form.scheduled_task.weekday')" :errors="form.fieldErrors('weekday')">
        <SegmentedControl>
          <SegmentedOption v-for="day in weekdayOrder" :key="day" class="capitalize" :active="values.weekday === day" :aria-pressed="values.weekday === day" @click="values.weekday = day">{{ weekdayShort(day) }}</SegmentedOption>
        </SegmentedControl>
      </Field>
      <div class="field-grid">
        <Field v-if="values.frequency === 'once'" :label="t('form.scheduled_task.once_date')" for="once_date" required :errors="form.fieldErrors('once_at')">
          <Input id="once_date" v-model="values.once_date" type="date" required :invalid="form.fieldErrors('once_at').length > 0" />
        </Field>
        <Field :label="t('form.scheduled_task.time')" for="time" required :errors="form.fieldErrors('time')">
          <Input id="time" v-model="values.time" type="time" required :invalid="form.fieldErrors('time').length > 0" />
        </Field>
      </div>
      <p v-if="summary && !fieldsLoading" role="status" class="flex items-start gap-2 rounded-lg bg-fill px-3.5 py-2.5 text-sm text-ink">
        <Icon name="lucide:calendar-check" class="mt-0.5 h-4 w-4 shrink-0 text-brand-ink" />{{ summary }}
      </p>
    </FormSection>
  </FormPage>
</template>
