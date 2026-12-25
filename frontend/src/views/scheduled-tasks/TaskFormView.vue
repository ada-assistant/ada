<script setup lang="ts">
import { computed, nextTick, onMounted, reactive, ref, watch } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { api, ApiError, call } from '@/api/client'
import FormPage from '@/components/layout/FormPage.vue'
import Banner from '@/components/ui/Banner.vue'
import Button from '@/components/ui/Button.vue'
import Field from '@/components/ui/Field.vue'
import FormSection from '@/components/ui/FormSection.vue'
import Icon from '@/components/ui/Icon.vue'
import Input from '@/components/ui/Input.vue'
import SegmentedControl from '@/components/ui/SegmentedControl.vue'
import SegmentedOption from '@/components/ui/SegmentedOption.vue'
import SwitchField from '@/components/ui/SwitchField.vue'
import Select from '@/components/ui/Select.vue'
import Skeleton from '@/components/ui/Skeleton.vue'
import Textarea from '@/components/ui/Textarea.vue'
import { confirm } from '@/composables/useConfirm'
import { useForm } from '@/composables/useForm'
import { useTrans } from '@/composables/useTrans'
import { keepScroll } from '@/lib/pageScroll'
import { instantToWallClock, wallClockToInstant } from '@/lib/schedule'
import { formatDayTime } from '@/lib/dates'
import { useAuthStore } from '@/stores/auth'
import { defaultMode, useTiersStore } from '@/stores/tiers'
import { useToastStore } from '@/stores/toasts'

type Frequency = 'once' | 'hourly' | 'daily' | 'weekly' | 'monthly' | 'custom'
type Trigger = 'schedule' | 'feed' | 'calendar' | 'webhook'
type Source = { id?: number | null; label: string }
type Preset = { id: string; icon: string; title: string; description: string; prompt: string; frequency: string; time?: string | null; weekdays?: number[] }

const { t, locale } = useTrans()
const route = useRoute()
const router = useRouter()
const toasts = useToastStore()
const tiers = useTiersStore()
const auth = useAuthStore()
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
  weekdays: [1] as number[],
  interval_hours: 4,
  minute: 0,
  day_of_month: '1',
  timezone: '',
  ends_on: '',
  trigger: 'schedule' as Trigger,
  notify: 'always' as 'always' | 'when_relevant',
  remember: false,
  // '' is "all of them", as the API's null
  feed_id: '' as number | '',
  calendar_id: '' as number | '',
  minutes_before: 15,
  keywords: '',
})
const feeds = ref<Source[]>([])
const calendars = ref<Source[]>([])
const triggerIcons: Record<Trigger, string> = { schedule: 'lucide:clock', feed: 'lucide:rss', calendar: 'lucide:calendar', webhook: 'lucide:webhook' }
// the schedule sentence of a task whose cron the form cannot express
const customLabel = ref('')
const hadCustom = ref(false)
const timezoneOpen = ref(false)
const summary = ref('')
const browserTimezone = Intl.DateTimeFormat().resolvedOptions().timeZone
const timezones = computed(() => {
  const all = typeof Intl.supportedValuesOf === 'function' ? Intl.supportedValuesOf('timeZone') : []
  return all.includes(values.timezone) || !values.timezone ? all : [values.timezone, ...all]
})
const intervals = [1, 2, 3, 4, 6, 8, 12]
const monthDays = Array.from({ length: 28 }, (_, i) => String(i + 1))
const frequencies = computed<Frequency[]>(() => ['once', 'hourly', 'daily', 'weekly', 'monthly', ...(hadCustom.value ? (['custom'] as const) : [])])
// loading: the models and the presets; fieldsLoading: the values of a task being edited or copied
const loading = ref(true)
const modelsPending = computed(() => loading.value && !tiers.loaded)
const fieldsLoading = computed(() => (loading.value && (id.value !== null || typeof route.query.from === 'string' || typeof route.query.from_message === 'string')) || drafting.value)
// a task drafted from a sentence or a message: what the model deduced is marked, and says so when it deduced nothing
const describe = ref('')
const drafting = ref(false)
// the draft of a message is what the page is waiting for: the sentence box and the presets would only suggest a blank form
const draftingMessage = ref(false)
const understood = ref<string[]>([])
const draftedBlind = ref(false)
const deduced = (fields: string[]) => fields.some((field) => understood.value.includes(field))
const presets = ref<Preset[]>([])
const selectedPreset = ref<string | null>(null)

// Monday first, as the design lays the week out; the values are the API's (0 = Sunday)
const weekdayOrder = [1, 2, 3, 4, 5, 6, 0]
const weekdayShort = (day: number) => new Intl.DateTimeFormat(locale.value, { weekday: 'short' }).format(new Date(2026, 9, 4 + day))

// the reasoning field lists only the modes the selected tier declares, and vanishes when it declares none
const tier = computed(() => tiers.byName(values.model))
const modes = computed(() => tier.value?.reasoning ?? [])
const mode = computed(() => modes.value.find((m) => m.name === values.reasoning))

// the date and time typed are the task's own wall clock, whatever the browser's zone
const onceAt = computed(() => (values.once_date && values.time ? wallClockToInstant(values.once_date, values.time, values.timezone || browserTimezone) : null))
const recurring = computed(() => values.frequency !== 'once' && values.frequency !== 'custom')
const timeShown = computed(() => ['daily', 'weekly', 'monthly', 'once'].includes(values.frequency))
const workdays = [1, 2, 3, 4, 5]
const sameDays = (a: number[], b: number[]) => a.length === b.length && b.every((day) => a.includes(day))

function toggleDay(day: number): void {
  const next = values.weekdays.includes(day) ? values.weekdays.filter((d) => d !== day) : [...values.weekdays, day]
  // a weekly task needs a day: the last one cannot be switched off
  if (next.length > 0) values.weekdays = next
}

// the schedule fields as the API reads them, shared by the preview and the save; null while they cannot describe a run
function scheduleBody(): Record<string, unknown> | null {
  const frequency = values.frequency
  if (frequency === 'custom') return null
  if (frequency === 'once' && !onceAt.value) return null
  return {
    frequency,
    once_at: frequency === 'once' ? onceAt.value?.toISOString() : null,
    time: timeShown.value && frequency !== 'once' ? values.time : null,
    weekdays: frequency === 'weekly' ? values.weekdays : [],
    interval_hours: frequency === 'hourly' ? Number(values.interval_hours) : null,
    minute: frequency === 'hourly' ? Number(values.minute) : null,
    day_of_month: frequency === 'monthly' ? values.day_of_month : null,
    timezone: values.timezone || null,
    ends_on: recurring.value && values.ends_on ? values.ends_on : null,
  }
}

let previewTimer: ReturnType<typeof setTimeout> | undefined
let previewSeq = 0
watch(
  () => (values.trigger === 'schedule' && !loading.value ? JSON.stringify(scheduleBody()) : 'null'),
  (key) => {
    clearTimeout(previewTimer)
    const body = JSON.parse(key) as Record<string, unknown> | null
    if (!body) {
      summary.value = values.frequency === 'custom' ? customLabel.value : ''
      return
    }
    const seq = ++previewSeq
    previewTimer = setTimeout(async () => {
      try {
        const preview = await call(api.POST('/api/web/scheduled-tasks/preview', { body: body as never }))
        if (seq !== previewSeq) return
        const next = preview.upcoming_run_at.slice(0, 3).map((iso) => formatDayTime(iso, locale.value)).join(' · ')
        summary.value = next ? `${preview.label}. ${t('scheduled_task.upcoming', { dates: next })}` : preview.label
      } catch {
        // an incomplete or refused schedule has no sentence; the save reports the fields
        if (seq === previewSeq) summary.value = ''
      }
    }, 300)
  },
)

const keywordList = computed(() => values.keywords.split(',').map((keyword) => keyword.trim()).filter(Boolean))
// a violation on one keyword comes back as `keywords[0]`
const keywordErrors = computed(() => Object.entries(form.errors).filter(([field]) => field.startsWith('keywords')).flatMap(([, messages]) => messages))

function fill(source: Record<string, unknown>): void {
  const task = source as Partial<Record<'title' | 'description' | 'prompt' | 'model' | 'reasoning' | 'frequency' | 'once_at' | 'time' | 'timezone' | 'ends_on' | 'day_of_month' | 'schedule_label' | 'trigger' | 'feed_id' | 'calendar_id' | 'minutes_before' | 'interval_hours' | 'minute', string | number | null>>
  values.trigger = (task.trigger as Trigger) ?? 'schedule'
  values.feed_id = typeof task.feed_id === 'number' ? task.feed_id : ''
  values.calendar_id = typeof task.calendar_id === 'number' ? task.calendar_id : ''
  values.minutes_before = Number(task.minutes_before ?? 15)
  values.keywords = Array.isArray(source.keywords) ? source.keywords.join(', ') : ''
  values.notify = source.notify === 'when_relevant' ? 'when_relevant' : 'always'
  values.remember = source.remember === true
  values.title = String(task.title ?? '')
  values.description = String(task.description ?? '')
  values.prompt = String(task.prompt ?? '')
  values.model = String(task.model ?? values.model)
  values.reasoning = String(task.reasoning ?? '')
  values.frequency = (task.frequency as Frequency) ?? 'daily'
  values.time = String(task.time ?? '09:00').slice(0, 5)
  values.weekdays = Array.isArray(source.weekdays) && source.weekdays.length > 0 ? (source.weekdays as number[]) : [1]
  values.interval_hours = Number(task.interval_hours ?? 4)
  values.minute = Number(task.minute ?? 0)
  values.day_of_month = String(task.day_of_month ?? '1')
  values.timezone = String(task.timezone ?? values.timezone)
  values.ends_on = String(task.ends_on ?? '')
  if (task.once_at) {
    const wall = instantToWallClock(String(task.once_at), values.timezone || browserTimezone)
    values.once_date = wall.date
    values.time = wall.time
  } else {
    values.once_date = ''
  }
}

const dirty = () => values.title.trim() !== '' || values.prompt.trim() !== ''

type DraftBody = { text: string } | { message_id: number }
const requestDraft = (body: DraftBody) => call(api.POST('/api/web/scheduled-tasks/draft', { body: body as never }))

// `started` is a request already on its way: the draft does not depend on the models and the sources loading beside it
async function draft(body: DraftBody, started?: ReturnType<typeof requestDraft>): Promise<void> {
  drafting.value = true
  try {
    const result = await (started ?? requestDraft(body))
    // the draft carries no tier unless the conversation had one: the chosen tier stays
    const { model, reasoning } = values
    fill({ ...Object.fromEntries(Object.entries(result.draft).filter(([, value]) => value !== null)) })
    if (!result.draft.model) {
      values.model = model
      values.reasoning = reasoning
    }
    understood.value = result.understood
    draftedBlind.value = result.understood.length === 0
    selectedPreset.value = null
    await nextTick()
    document.getElementById(result.understood.includes('title') ? 'prompt' : 'title')?.focus()
  } catch (e) {
    if (!(e instanceof ApiError)) throw e
    toasts.error(e.message)
  } finally {
    drafting.value = false
    draftingMessage.value = false
  }
}

async function prepare(): Promise<void> {
  const text = describe.value.trim()
  if (text === '' || drafting.value) return
  if (dirty() && !(await confirm(t('scheduled_task.draft_overwrite'), { variant: 'neutral', label: t('scheduled_task.prepare') }))) return
  await draft({ text })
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
  const messageId = typeof route.query.from_message === 'string' ? Number(route.query.from_message) : 0
  let started: ReturnType<typeof requestDraft> | undefined
  if (!id.value && messageId > 0) {
    drafting.value = true
    draftingMessage.value = true
    started = requestDraft({ message_id: messageId })
    // the failure is reported where the draft is applied, not as an unhandled rejection in between
    started.catch(() => undefined)
  }
  try {
    const [feedList, calendarList] = await Promise.all([call(api.GET('/api/web/feeds')), call(api.GET('/api/web/calendars')), tiers.load()])
    feeds.value = feedList.feeds
    calendars.value = calendarList.calendars
    values.model = tiers.resolve()?.name ?? ''
    values.timezone = auth.session?.user.timezone ?? browserTimezone
    if (id.value) {
      const { task } = await call(api.GET('/api/web/scheduled-tasks/{id}', { params: { path: { id: id.value } } }))
      fill(task as unknown as Record<string, unknown>)
      hadCustom.value = task.frequency === 'custom'
      customLabel.value = task.schedule_label
      if (hadCustom.value) summary.value = customLabel.value
      return
    }
    if (typeof route.query.from === 'string') {
      const { task } = await call(api.GET('/api/web/scheduled-tasks/{id}', { params: { path: { id: route.query.from } } }))
      fill(task as unknown as Record<string, unknown>)
      // a copy has no cron to keep
      if (values.frequency === 'custom') values.frequency = 'daily'
    }
    if (started) await draft({ message_id: messageId }, started)
    presets.value = (await call(api.GET('/api/web/scheduled-tasks'))).presets
    const wanted = typeof route.query.preset === 'string' ? presets.value.find((p) => p.id === route.query.preset) : undefined
    if (wanted) applyPreset(wanted)
  } finally {
    loading.value = false
  }
})

// a task that is only told when there is something new has to compare: memory comes with it, and can be switched off again
function chooseNotify(mode: 'always' | 'when_relevant'): void {
  values.notify = mode
  if (mode === 'when_relevant') values.remember = true
}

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
    notify: values.notify,
    remember: values.remember,
    frequency: clock ? values.frequency : null,
    once_at: clock && values.frequency === 'once' && onceAt.value ? onceAt.value.toISOString() : null,
    time: clock && timeShown.value && values.frequency !== 'once' ? values.time : null,
    weekdays: clock && values.frequency === 'weekly' ? values.weekdays : [],
    interval_hours: clock && values.frequency === 'hourly' ? Number(values.interval_hours) : null,
    minute: clock && values.frequency === 'hourly' ? Number(values.minute) : null,
    day_of_month: clock && values.frequency === 'monthly' ? values.day_of_month : null,
    timezone: clock ? values.timezone || null : null,
    ends_on: clock && recurring.value && values.ends_on ? values.ends_on : null,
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
    <Banner v-if="drafting" data-drafting tone="info" icon="lucide:loader-circle">{{ t(draftingMessage ? 'scheduled_task.drafting_message' : 'scheduled_task.drafting_text') }}</Banner>
    <div v-if="!id && !draftingMessage" data-describe class="flex flex-col gap-2 rounded-xl bg-fill px-3.5 py-3">
      <label for="describe" class="flex items-center gap-1.5 text-meta font-medium text-ink-secondary"><Icon name="lucide:wand-sparkles" class="h-3.5 w-3.5" />{{ t('scheduled_task.describe_label') }}</label>
      <div class="flex flex-col gap-2 sm:flex-row sm:items-start">
        <Textarea id="describe" v-model="describe" class="min-w-0 flex-1" :rows="2" maxlength="2000" :placeholder="t('scheduled_task.describe_placeholder')" />
        <Button type="button" data-prepare class="max-sm:self-end" :disabled="describe.trim() === '' || drafting" @click="prepare">{{ t('scheduled_task.prepare') }}</Button>
      </div>
    </div>
    <Banner v-if="draftedBlind" data-draft-blind tone="info" icon="lucide:info">{{ t('scheduled_task.draft_fallback') }}</Banner>

    <div v-if="!id && !draftingMessage && (loading || presets.length > 0)" class="flex flex-wrap items-center gap-2 rounded-xl bg-fill px-3.5 py-3">
      <span class="flex items-center gap-1.5 pr-1 text-meta font-medium text-ink-secondary"><Icon name="lucide:sparkles" class="h-3.5 w-3.5" />{{ t('scheduled_task.from_preset') }}</span>
      <template v-if="loading">
        <Skeleton v-for="i in 3" :key="i" data-skeleton-preset class="h-8 w-28 rounded-lg bg-fill-strong" />
      </template>
      <Button v-for="preset in presets" :key="preset.id" type="button" :variant="selectedPreset === preset.id ? 'tinted' : 'secondary'" :aria-pressed="selectedPreset === preset.id" @click="applyPreset(preset)">
        <Icon :name="preset.icon" class="h-3.5 w-3.5" />{{ preset.title }}
      </Button>
    </div>

    <FormSection :title="t('scheduled_task.form.section_task')" :description="t('scheduled_task.form.section_task_help')">
      <p v-if="deduced(['title', 'description'])" data-deduced class="text-caption text-ink-tertiary">{{ t('scheduled_task.draft_deduced') }}</p>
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
        <SegmentedControl class="segmented-track--wrap">
          <SegmentedOption v-for="option in modes" :key="option.name" :active="values.reasoning === option.name" :aria-pressed="values.reasoning === option.name" @click="values.reasoning = option.name">{{ option.label }}</SegmentedOption>
        </SegmentedControl>
      </Field>
    </FormSection>

    <FormSection :title="t('scheduled_task.form.section_trigger')" :description="t('scheduled_task.form.section_trigger_help')">
      <p v-if="deduced(['trigger', 'feed_id', 'calendar_id', 'minutes_before', 'keywords'])" data-deduced class="text-caption text-ink-tertiary">{{ t('scheduled_task.draft_deduced') }}</p>
      <Field :label="t('form.scheduled_task.trigger')" skeleton="segmented" required :help="t(`scheduled_task.trigger_help.${values.trigger}`)" :errors="form.fieldErrors('trigger')">
        <SegmentedControl class="segmented-track--wrap">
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

    <FormSection :title="t('scheduled_task.form.section_notification')" :description="t('scheduled_task.form.section_notification_help')">
      <p v-if="deduced(['notify', 'remember'])" data-deduced class="text-caption text-ink-tertiary">{{ t('scheduled_task.draft_deduced') }}</p>
      <Field :label="t('form.scheduled_task.notify')" skeleton="segmented" :help="t('form.scheduled_task.notify_help')" :errors="form.fieldErrors('notify')">
        <SegmentedControl class="segmented-track--wrap">
          <SegmentedOption v-for="option in ['always', 'when_relevant'] as const" :key="option" :data-notify="option" :active="values.notify === option" :aria-pressed="values.notify === option" @click="chooseNotify(option)">{{ t(`form.scheduled_task.notify_${option}`) }}</SegmentedOption>
        </SegmentedControl>
      </Field>
      <div class="flex items-start justify-between gap-4">
        <div class="min-w-0">
          <label for="remember" class="text-sm font-medium text-ink">{{ t('form.scheduled_task.remember') }}</label>
          <p class="text-caption text-ink-secondary">{{ t('form.scheduled_task.remember_help') }}</p>
        </div>
        <SwitchField id="remember" v-model="values.remember" />
      </div>
    </FormSection>

    <FormSection v-if="values.trigger === 'schedule'" :title="t('scheduled_task.form.section_schedule')" :description="t('scheduled_task.form.section_schedule_help')">
      <p v-if="deduced(['frequency', 'time', 'weekdays', 'interval_hours', 'minute', 'day_of_month', 'once_at', 'ends_on'])" data-deduced class="text-caption text-ink-tertiary">{{ t('scheduled_task.draft_deduced') }}</p>
      <Field :label="t('form.scheduled_task.frequency')" skeleton="segmented" required :errors="form.fieldErrors('frequency')">
        <SegmentedControl class="segmented-track--wrap">
          <SegmentedOption v-for="option in frequencies" :key="option" :data-frequency="option" :active="values.frequency === option" :aria-pressed="values.frequency === option" @click="values.frequency = option">
            {{ t(`enum.schedule_frequency.${option}`) }}
          </SegmentedOption>
        </SegmentedControl>
      </Field>
      <Banner v-if="values.frequency === 'custom'" data-custom-notice tone="info" icon="lucide:info">{{ t('form.scheduled_task.custom_notice', { label: customLabel }) }}</Banner>

      <Field v-if="values.frequency === 'weekly'" :label="t('form.scheduled_task.weekdays')" :errors="form.fieldErrors('weekdays')">
        <div class="flex flex-wrap items-center gap-2">
          <SegmentedControl inline>
            <SegmentedOption v-for="day in weekdayOrder" :key="day" :data-weekday="day" class="capitalize" :active="values.weekdays.includes(day)" :aria-pressed="values.weekdays.includes(day)" @click="toggleDay(day)">{{ weekdayShort(day) }}</SegmentedOption>
          </SegmentedControl>
          <Button type="button" variant="ghost" size="sm" data-weekdays-workdays :aria-pressed="sameDays(values.weekdays, workdays)" @click="values.weekdays = [...workdays]">{{ t('form.scheduled_task.weekdays_workdays') }}</Button>
          <Button type="button" variant="ghost" size="sm" data-weekdays-all :aria-pressed="values.weekdays.length === 7" @click="values.weekdays = [...weekdayOrder]">{{ t('form.scheduled_task.weekdays_all') }}</Button>
        </div>
      </Field>

      <div v-if="values.frequency === 'hourly'" class="field-grid">
        <Field :label="t('form.scheduled_task.interval_hours')" for="interval_hours" required :errors="form.fieldErrors('interval_hours')">
          <Select id="interval_hours" v-model="values.interval_hours">
            <option v-for="hours in intervals" :key="hours" :value="hours">{{ t('form.scheduled_task.interval_hours_option', { hours }) }}</option>
          </Select>
        </Field>
        <Field :label="t('form.scheduled_task.minute')" for="minute" required :errors="form.fieldErrors('minute')">
          <Input id="minute" v-model="values.minute" type="number" min="0" max="59" required :invalid="form.fieldErrors('minute').length > 0" />
        </Field>
      </div>

      <div class="field-grid">
        <Field v-if="values.frequency === 'once'" :label="t('form.scheduled_task.once_date')" for="once_date" required :errors="form.fieldErrors('once_at')">
          <Input id="once_date" v-model="values.once_date" type="date" required :invalid="form.fieldErrors('once_at').length > 0" />
        </Field>
        <Field v-if="values.frequency === 'monthly'" :label="t('form.scheduled_task.day_of_month')" for="day_of_month" required :errors="form.fieldErrors('day_of_month')">
          <Select id="day_of_month" v-model="values.day_of_month">
            <option v-for="day in monthDays" :key="day" :value="day">{{ day }}</option>
            <option value="last">{{ t('form.scheduled_task.day_last') }}</option>
          </Select>
        </Field>
        <Field v-if="timeShown" :label="t('form.scheduled_task.time')" for="time" required :errors="form.fieldErrors('time')">
          <Input id="time" v-model="values.time" type="time" required :invalid="form.fieldErrors('time').length > 0" />
        </Field>
      </div>

      <Field v-if="recurring" :label="t('form.scheduled_task.ends_on')" for="ends_on" :errors="form.fieldErrors('ends_on')">
        <Input id="ends_on" v-model="values.ends_on" type="date" :invalid="form.fieldErrors('ends_on').length > 0" />
      </Field>

      <p class="text-meta text-ink-secondary">
        <template v-if="!timezoneOpen">
          {{ t('form.scheduled_task.timezone_current', { timezone: values.timezone || browserTimezone }) }}
          · <button type="button" data-timezone-change class="font-medium text-brand-ink hover:underline" @click="timezoneOpen = true">{{ t('form.scheduled_task.timezone_change') }}</button>
        </template>
      </p>
      <Field v-if="timezoneOpen" :label="t('form.scheduled_task.timezone')" for="timezone" :errors="form.fieldErrors('timezone')">
        <Select id="timezone" v-model="values.timezone" :invalid="form.fieldErrors('timezone').length > 0">
          <option v-for="zone in timezones" :key="zone" :value="zone">{{ zone }}</option>
        </Select>
      </Field>

      <p v-if="summary && !fieldsLoading" role="status" class="flex items-start gap-2 rounded-lg bg-fill px-3.5 py-2.5 text-sm text-ink">
        <Icon name="lucide:calendar-check" class="mt-0.5 h-4 w-4 shrink-0 text-brand-ink" />{{ summary }}
      </p>
    </FormSection>
  </FormPage>
</template>
