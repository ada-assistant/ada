<script setup lang="ts">
import { computed } from 'vue'
import { useTrans } from '@/composables/useTrans'
import { refreshStatusBarTint } from '@/lib/statusBarTint'
import { type ThemeMode, useThemeStore } from '@/stores/theme'
import Button from '../ui/Button.vue'
import Icon from '../ui/Icon.vue'

const { t } = useTrans()
const theme = useThemeStore()
const order: ThemeMode[] = ['system', 'light', 'dark']
const icon = computed(() => ({ system: 'lucide:monitor', light: 'lucide:sun', dark: 'lucide:moon' })[theme.mode])
function cycle(): void {
  theme.set(order[(order.indexOf(theme.mode) + 1) % order.length])
  refreshStatusBarTint()
}
</script>

<template>
  <Button variant="ghost" size="icon" :title="t('common.toggle_theme')" @click="cycle">
    <Icon :name="icon" class="h-4 w-4" />
  </Button>
</template>
