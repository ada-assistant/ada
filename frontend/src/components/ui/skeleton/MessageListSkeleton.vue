<script setup lang="ts">
import Skeleton from '../Skeleton.vue'
import SkeletonGroup from '../SkeletonGroup.vue'
import SkeletonText from '../SkeletonText.vue'

// the box model of MessageList: exchanges 44px apart, user turn and answer 22px apart
const markUrl = `url(${import.meta.env.BASE_URL}icons/logo.svg)`
const exchanges = [
  { question: 'w-2/5', lines: ['w-full', 'w-11/12', 'w-3/5'] },
  { question: 'w-1/3', lines: ['w-full', 'w-4/5'] },
  { question: 'w-1/2', lines: ['w-full', 'w-full', 'w-2/3'] },
]
</script>

<template>
  <SkeletonGroup class="mx-auto flex w-full max-w-3xl flex-col gap-11 px-5 pt-7 pb-8">
    <section v-for="(exchange, i) in exchanges" :key="i" class="flex flex-col gap-5.5">
      <div class="flex justify-end">
        <Skeleton :class="['h-11 rounded-[14px] rounded-br-[4px]', exchange.question]" />
      </div>
      <div>
        <div class="mb-2.5 flex items-center gap-x-2 text-meta text-ink-secondary">
          <span class="ada-logo__mark text-brand-ink" :style="{ '--ada-mark-url': markUrl }" aria-hidden="true" />
          <span class="font-semibold text-ink">Ada</span>
        </div>
        <SkeletonText v-for="(width, j) in exchange.lines" :key="j" class="text-body leading-[1.75] md:text-base md:leading-[1.75]" :width="width" />
      </div>
    </section>
  </SkeletonGroup>
</template>
