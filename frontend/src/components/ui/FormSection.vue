<script setup lang="ts">
withDefaults(defineProps<{ title?: string | null; description?: string | null; accent?: boolean; as?: string }>(), { as: 'section', accent: false })
</script>

<template>
  <component :is="as" :class="['form-section', accent && 'form-section--accent']">
    <header v-if="title || description || $slots.description || $slots.aside" class="form-section-head">
      <div class="min-w-0">
        <h2 v-if="title" class="form-section-title">{{ title }}</h2>
        <p v-if="description || $slots.description" class="form-section-description"><slot name="description">{{ description }}</slot></p>
      </div>
      <div v-if="$slots.aside" class="shrink-0"><slot name="aside" /></div>
    </header>
    <slot />
    <div v-if="$slots.footer" class="form-section-footer"><slot name="footer" /></div>
  </component>
</template>
