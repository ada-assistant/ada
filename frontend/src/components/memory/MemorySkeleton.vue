<script setup lang="ts">
import SplitLayout from '@/components/layout/SplitLayout.vue'
import SectionHeading from '@/components/ui/SectionHeading.vue'
import Skeleton from '@/components/ui/Skeleton.vue'
import SkeletonGroup from '@/components/ui/SkeletonGroup.vue'
import SkeletonText from '@/components/ui/SkeletonText.vue'
import { useTrans } from '@/composables/useTrans'

// the two columns of the page: the themes (with the interview card, whose title and help are static) and the open theme's facts
defineProps<{ desktop: boolean }>()
const { t } = useTrans()
const themes = ['w-2/3', 'w-1/2', 'w-3/5', 'w-4/5', 'w-2/5', 'w-1/2']
const facts = [['w-full', 'w-2/3'], ['w-5/6'], ['w-full', 'w-1/2'], ['w-3/4'], ['w-full']]
</script>

<template>
  <SkeletonGroup>
    <SplitLayout :split="desktop" list-as="aside">
      <template #list>
        <div>
          <SectionHeading class="mb-2 px-2.5">{{ t('memory.themes') }}</SectionHeading>
          <ul class="flex flex-col gap-0.5">
            <li v-for="(width, i) in themes" :key="i" data-skeleton-theme class="flex h-11 items-center gap-2 px-2.5 text-sm md:h-8.5">
              <SkeletonText class="min-w-0 flex-1" :width="width" />
              <Skeleton class="h-3 w-4 shrink-0" />
            </li>
          </ul>
        </div>
        <div class="rounded-xl bg-fill p-3.5">
          <p class="text-body-sm font-semibold text-ink">{{ t('memory.interview.title') }}</p>
          <p class="mt-1 mb-3 text-caption text-ink-secondary">{{ t('memory.interview.help') }}</p>
          <Skeleton class="h-9 w-36 rounded-lg bg-fill-strong" />
        </div>
      </template>

      <section v-if="desktop" class="min-w-0">
        <header class="mb-3 flex items-center gap-3">
          <div class="min-w-0 flex-1">
            <SkeletonText class="text-xl font-semibold tracking-[-0.015em]" width="w-1/3" />
            <SkeletonText class="text-caption" width="w-1/4" />
          </div>
          <Skeleton class="h-7 w-7 shrink-0" />
        </header>
        <div class="mb-6 rounded-xl bg-fill p-4">
          <SkeletonText class="text-body-sm" width="w-1/3" />
          <SkeletonText class="text-caption" width="w-2/3" />
          <SkeletonText class="mt-3 text-body" width="w-full" />
          <SkeletonText class="text-body" width="w-4/5" />
        </div>
        <ul class="divide-y divide-line overflow-hidden rounded-xl bg-field shadow-xs ring-1 ring-line">
          <li v-for="(lines, i) in facts" :key="i" data-skeleton-fact class="flex items-start gap-3 px-4 py-3">
            <div class="min-w-0 flex-1 text-sm leading-[1.55]">
              <SkeletonText v-for="(width, j) in lines" :key="j" :width="width" />
            </div>
            <Skeleton class="mt-0.5 h-5 w-16 shrink-0 rounded-md" />
            <Skeleton class="h-7 w-7 shrink-0" />
          </li>
        </ul>
      </section>
    </SplitLayout>
  </SkeletonGroup>
</template>
