<script setup lang="ts">
import SectionsLayout from '@/components/layout/SectionsLayout.vue'
import { useTrans } from '@/composables/useTrans'
import { adminSections } from './sections'

const { t } = useTrans()
</script>

<template>
  <SectionsLayout :sections="adminSections" prefix="admin" param="section" :heading="t('admin.heading')" />
</template>
