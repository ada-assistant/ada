<script setup lang="ts">
import SectionsLayout from '@/components/layout/SectionsLayout.vue'
import { useTrans } from '@/composables/useTrans'
import { profileSections } from './sections'

const { t } = useTrans()
</script>

<template>
  <SectionsLayout :sections="profileSections" prefix="profile" :heading="t('profile.heading')" />
</template>
