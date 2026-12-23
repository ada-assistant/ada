<script setup lang="ts">
import SectionsIndex from '@/components/layout/SectionsIndex.vue'
import { useTrans } from '@/composables/useTrans'
import { adminSections } from './sections'

const { t } = useTrans()
</script>

<template>
  <p class="max-w-[56ch] text-ui text-ink-secondary text-pretty">{{ t('admin.help') }}</p>
  <SectionsIndex :sections="adminSections" prefix="admin" param="section" />
</template>
