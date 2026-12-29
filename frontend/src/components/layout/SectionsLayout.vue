<script setup lang="ts">
import { computed, watchEffect } from 'vue'
import { RouterLink, RouterView, useRoute, useRouter } from 'vue-router'
import SplitLayout from '@/components/layout/SplitLayout.vue'
import Icon from '@/components/ui/Icon.vue'
import PageBody from '@/components/ui/PageBody.vue'
import PageHeader from '@/components/ui/PageHeader.vue'
import SectionHeading from '@/components/ui/SectionHeading.vue'
import { useMediaQuery } from '@/composables/useMediaQuery'
import { useTrans } from '@/composables/useTrans'
import { cn } from '@/lib/cn'

// a list of pages rather than one scrolled page: the route `<prefix>` is the list, `<prefix>-<id>` a page of it.
// With `param`, every page is the one route `<prefix>-section` and its id is that route parameter.
const props = defineProps<{ sections: readonly { id: string; icon: string; label: string }[]; prefix: string; heading: string; param?: string }>()

const { t } = useTrans()
const route = useRoute()
const router = useRouter()

// room for the list beside a form once the sidebar has taken its share; below, it is a list that leads to pages
const wide = useMediaQuery('(min-width: 1280px)')
const isIndex = computed(() => route.name === props.prefix)
const to = (id: string) => (props.param ? { name: `${props.prefix}-section`, params: { [props.param]: id } } : { name: `${props.prefix}-${id}` })
const current = computed(() => (props.param ? route.params[props.param] : String(route.name).slice(props.prefix.length + 1)))
const title = computed(() => {
  const section = props.param ? props.sections.find((s) => s.id === current.value) : undefined
  return section ? t(section.label) : route.meta.titleKey ? t(route.meta.titleKey) : props.heading
})

watchEffect(() => {
  if (wide.value && isIndex.value) void router.replace({ ...to(props.sections[0].id), query: route.query, hash: route.hash })
})
</script>

<template>
  <PageHeader :leading="isIndex || wide ? 'menu' : 'back'" :back-to="{ name: prefix }" :title="title" :title-on-scroll="isIndex" />
  <!-- keyed: a page starts at its top, whatever the one before was scrolled to -->
  <PageBody :key="`${String(route.name)}/${String(current)}`" width="split">
    <SplitLayout :split="wide" list-as="nav" :list-label="heading">
      <template v-if="wide" #list>
        <div>
          <SectionHeading class="mb-2 px-2.5">{{ heading }}</SectionHeading>
          <ul class="flex flex-col gap-0.5">
            <li v-for="section in sections" :key="section.id">
              <RouterLink
                :to="to(section.id)"
                :aria-current="current === section.id ? 'page' : undefined"
                :class="cn('flex h-8.5 w-full items-center gap-2 rounded-md px-2.5 text-sm transition-colors hover:bg-hover', current === section.id ? 'bg-selected font-medium text-ink' : 'text-ink-secondary')"
              >
                <Icon :name="section.icon" class="h-3.5 w-3.5 shrink-0" />{{ t(section.label) }}
              </RouterLink>
            </li>
          </ul>
        </div>
      </template>

      <!-- alone in its column, a page is held to the width it has beside the list -->
      <div :class="cn('flex min-w-0 flex-col gap-4 [&>.form-section]:mt-0!', !wide && 'mx-auto max-w-[52rem]')">
        <!-- a page has its title in the header bar, always shown -->
        <h1 v-if="isIndex" class="mb-1 font-semibold text-title text-ink tracking-[-0.022em]">{{ title }}</h1>
        <RouterView />
      </div>
    </SplitLayout>
  </PageBody>
</template>
