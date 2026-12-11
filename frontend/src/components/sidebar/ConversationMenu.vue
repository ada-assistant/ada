<script setup lang="ts">
import { computed, ref, useTemplateRef } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import Icon from '@/components/ui/Icon.vue'
import Menu from '@/components/ui/Menu.vue'
import MenuFlyout from '@/components/ui/menu/MenuFlyout.vue'
import MenuFlyoutTrigger from '@/components/ui/menu/MenuFlyoutTrigger.vue'
import MenuItem from '@/components/ui/menu/MenuItem.vue'
import MenuSeparator from '@/components/ui/menu/MenuSeparator.vue'
import MenuTrigger from '@/components/ui/menu/MenuTrigger.vue'
import { confirm } from '@/composables/useConfirm'
import { useTrans } from '@/composables/useTrans'
import { normalize } from '@/lib/text'
import { useSidebarStore } from '@/stores/sidebar'

// the ⋮ menu of a conversation, shared by the sidebar rows and the conversation header
const props = defineProps<{
  conversation: { id?: number | null; uuid: string; favorite: boolean; scheduled: boolean; project_id?: number | null; temporary?: boolean; archived?: boolean }
  triggerClass: string
  iconClass?: string
  menuClass?: string
  flyoutPrefix: string
  // on a project page the row is already in the project: "remove" is one click, no flyout
  inProject?: boolean
}>()
// `changed`: the conversation was archived, unarchived, moved or deleted, for a list that is not the sidebar's
const emit = defineEmits<{ rename: []; removed: []; changed: [] }>()
const { t } = useTrans()
const sidebar = useSidebarStore()
const route = useRoute()
const router = useRouter()

const menu = useTemplateRef<InstanceType<typeof Menu>>('menu')
const projectFilter = ref('')
const flyoutId = computed(() => `${props.flyoutPrefix}-projects-${props.conversation.id}`)
const current = computed(() => props.conversation.project_id ?? null)
// a scheduled channel belongs to its task, a temporary conversation to no list: neither is renamed, pinned or moved,
// and only the first can be archived
const fixed = computed(() => props.conversation.scheduled || props.conversation.temporary === true)
const projects = computed(() => sidebar.projects.filter((p) => normalize(p.name).includes(normalize(projectFilter.value))))

async function remove(): Promise<void> {
  if (!(await confirm(t('js.confirm.delete_conversation')))) return
  await sidebar.remove(props.conversation.uuid)
  emit('changed')
  if (route.params.uuid === props.conversation.uuid) await router.push({ name: 'new' })
}

async function setArchived(archived: boolean): Promise<void> {
  await sidebar.setArchived(props.conversation.uuid, archived)
  emit('changed')
}

async function move(projectId: number | null): Promise<void> {
  await sidebar.moveToProject(props.conversation.uuid, projectId)
  emit('changed')
}

async function removeFromProject(): Promise<void> {
  await sidebar.moveToProject(props.conversation.uuid, null)
  emit('removed')
}

defineExpose({ open: () => menu.value?.open() })
</script>

<template>
  <Menu ref="menu" :class="menuClass" :label="t('sidebar.conversation.options')">
    <template #trigger>
      <MenuTrigger :aria-label="t('sidebar.conversation.options')" :title="t('sidebar.conversation.options')" :class="triggerClass">
        <Icon name="lucide:ellipsis" :class="iconClass ?? 'h-4 w-4'" />
      </MenuTrigger>
    </template>

    <template v-if="!fixed">
      <MenuItem @click="emit('rename')"><Icon name="lucide:pencil" class="h-4 w-4 shrink-0" />{{ t('sidebar.conversation.rename') }}</MenuItem>
      <MenuItem @click="sidebar.setFavorite(conversation.uuid, !conversation.favorite)">
        <Icon :name="conversation.favorite ? 'lucide:star-off' : 'lucide:star'" class="h-4 w-4 shrink-0" />
        {{ conversation.favorite ? t('sidebar.conversation.unfavorite') : t('sidebar.conversation.favorite') }}
      </MenuItem>
      <template v-if="inProject">
        <MenuItem @click="removeFromProject">
          <Icon name="lucide:folder-minus" class="h-4 w-4 shrink-0" />{{ t('sidebar.conversation.remove_from_project') }}
        </MenuItem>
      </template>
      <template v-else>
        <MenuSeparator />
        <MenuFlyoutTrigger v-if="sidebar.projects.length > 0" :flyout-id="flyoutId" :label="t('sidebar.conversation.move_to_project')" />
        <MenuItem v-else :as="RouterLink" :to="{ name: 'project-new' }">
          <Icon name="lucide:folder-plus" class="h-4 w-4 shrink-0" />{{ t('sidebar.conversation.create_project') }}
        </MenuItem>
      </template>
      <MenuSeparator />
    </template>
    <MenuItem v-if="conversation.temporary !== true" data-archive @click="setArchived(!conversation.archived)">
      <Icon :name="conversation.archived ? 'lucide:archive-restore' : 'lucide:archive'" class="h-4 w-4 shrink-0" />
      {{ conversation.archived ? t('sidebar.conversation.unarchive') : t('sidebar.conversation.archive') }}
    </MenuItem>
    <MenuItem destructive @click="remove"><Icon name="lucide:trash-2" class="h-4 w-4 shrink-0" />{{ t('sidebar.conversation.delete') }}</MenuItem>

    <template #flyout>
      <MenuFlyout v-if="!fixed && !inProject && sidebar.projects.length > 0" :id="flyoutId" panel-width="w-64" :label="t('sidebar.conversation.move_to_project')">
        <div role="none" class="z-10 border-line border-b bg-surface px-2 py-2 md:sticky md:top-0">
          <div class="relative">
            <Icon name="lucide:search" class="absolute left-2.5 top-1/2 h-4 w-4 text-ink-tertiary -translate-y-1/2 pointer-events-none" />
            <input
              v-model="projectFilter"
              type="search"
              autocomplete="off"
              data-menu-autofocus
              :placeholder="t('sidebar.conversation.project_search')"
              :aria-label="t('sidebar.conversation.project_search')"
              class="field-control field-control--compact field-control--leading-icon"
            />
          </div>
        </div>
        <MenuItem v-for="project in projects" :key="project.id ?? project.name" @click="move(project.id as number)">
          <Icon name="lucide:folder" :class="['h-4 w-4 shrink-0', current === project.id && 'text-brand']" />
          <span class="truncate flex-1 min-w-0 text-left">{{ project.name }}</span>
          <Icon v-if="current === project.id" name="lucide:check" class="h-3.5 w-3.5 shrink-0 text-brand" />
        </MenuItem>
        <p v-if="projects.length === 0" role="none" class="px-3 py-3 text-sm text-ink-secondary">{{ t('sidebar.conversation.project_search_empty') }}</p>
        <template v-if="current !== null">
          <MenuSeparator />
          <MenuItem @click="move(null)">
            <Icon name="lucide:folder-minus" class="h-4 w-4 shrink-0" />{{ t('sidebar.conversation.remove_from_project') }}
          </MenuItem>
        </template>
      </MenuFlyout>
    </template>
  </Menu>
</template>
