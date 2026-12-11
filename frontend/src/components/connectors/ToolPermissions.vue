<script setup lang="ts">
import { computed, ref } from 'vue'
import Badge from '@/components/ui/Badge.vue'
import Icon from '@/components/ui/Icon.vue'
import SegmentedControl from '@/components/ui/SegmentedControl.vue'
import SegmentedOption from '@/components/ui/SegmentedOption.vue'
import Select from '@/components/ui/Select.vue'
import { useTrans } from '@/composables/useTrans'
import { groupTools, PERMISSION_ICONS, PERMISSIONS, permissionsOf, sharedPermission, type ConnectorTool, type Permission } from '@/lib/connectors'

const props = defineProps<{ tools: ConnectorTool[] }>()
const emit = defineEmits<{ change: [change: { tools: Record<string, Permission>; readOnlyDefault?: Permission; writeDefault?: Permission }] }>()
const { t } = useTrans()

const closed = ref<Record<string, boolean>>({})

const groups = computed(() => {
  const { readOnly, write } = groupTools(props.tools)
  return [
    { key: 'read_only', title: t('connector.permissions.read_only'), tools: readOnly },
    { key: 'write', title: t('connector.permissions.write'), tools: write },
  ].filter((group) => group.tools.length > 0)
})

const labels = (): Record<Permission, string> => ({
  allow: t('connector.permissions.allow'),
  ask_user: t('connector.permissions.ask'),
  deny: t('connector.permissions.deny'),
})

// the group's choice also becomes the default for the tools a later refresh discovers in it
function setGroup(key: string, tools: ConnectorTool[], permission: Permission): void {
  emit('change', { tools: permissionsOf(tools, permission), ...(key === 'read_only' ? { readOnlyDefault: permission } : { writeDefault: permission }) })
}

const setTool = (tool: ConnectorTool, permission: Permission): void => {
  if (tool.permission !== permission) emit('change', { tools: { [tool.name]: permission } })
}
</script>

<template>
  <div class="flex flex-col gap-6">
    <section v-for="group in groups" :key="group.key" :aria-label="group.title">
      <div class="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between sm:gap-3">
        <button type="button" class="flex min-h-8 items-center gap-2 text-left text-body-sm font-semibold text-ink" :aria-expanded="!closed[group.key]" @click="closed[group.key] = !closed[group.key]">
          <Icon name="lucide:chevron-down" :class="['h-4 w-4 shrink-0 text-ink-tertiary transition-transform', closed[group.key] && '-rotate-90']" />
          {{ group.title }}
          <Badge>{{ group.tools.length }}</Badge>
        </button>
        <Select
          compact
          class="w-full shrink-0 sm:w-auto"
          :model-value="sharedPermission(group.tools)"
          :aria-label="t('connector.permissions.group_choice', { group: group.title })"
          @update:model-value="(value) => value !== 'mixed' && setGroup(group.key, group.tools, value as Permission)"
        >
          <option v-if="sharedPermission(group.tools) === 'mixed'" value="mixed" disabled>{{ t('connector.permissions.mixed') }}</option>
          <option v-for="permission in PERMISSIONS" :key="permission" :value="permission">{{ labels()[permission] }}</option>
        </Select>
      </div>

      <ul v-show="!closed[group.key]" class="mt-2 divide-y divide-line">
        <li v-for="tool in group.tools" :key="tool.name" class="flex items-center justify-between gap-3 py-2.5">
          <div class="min-w-0">
            <p class="line-clamp-2 break-words text-body-sm text-ink">{{ tool.title ?? tool.name }}</p>
            <p v-if="tool.description" class="line-clamp-2 text-caption text-ink-secondary">{{ tool.description }}</p>
          </div>
          <SegmentedControl as="div" inline role="radiogroup" :aria-label="tool.title ?? tool.name" class="shrink-0">
            <SegmentedOption
              v-for="permission in PERMISSIONS"
              :key="permission"
              role="radio"
              :active="tool.permission === permission"
              :aria-checked="tool.permission === permission"
              :aria-label="labels()[permission]"
              :title="labels()[permission]"
              @click="setTool(tool, permission)"
            >
              <Icon :name="PERMISSION_ICONS[permission]" class="h-4 w-4" />
            </SegmentedOption>
          </SegmentedControl>
        </li>
      </ul>
    </section>
  </div>
</template>
