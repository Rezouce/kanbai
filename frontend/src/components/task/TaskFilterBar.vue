<script setup lang="ts">
import { computed } from 'vue'
import { emptyTaskFilters, hasActiveFilters, toggleFilterValue, type TaskFilters, type TaskStatusFilter } from '../../api/taskFilters'

/**
 * Reusable filter bar of the backlog, the Kanban and the closed sprints: presentational, the
 * filters live in the parent (v-model). The team group is shown only when `options.teams` is given
 * (closed sprints, where it means the current team of the task).
 */
export interface TaskFilterChoice {
  id: number
  name: string
}

export interface TaskFilterOptions {
  projects: TaskFilterChoice[]
  types: TaskFilterChoice[]
  assignees: TaskFilterChoice[]
  teams?: TaskFilterChoice[]
}

type IdFilterKey = 'projectIds' | 'typeIds' | 'assigneeIds' | 'teamIds'

const props = defineProps<{ modelValue: TaskFilters; options: TaskFilterOptions }>()
const emit = defineEmits<{ 'update:modelValue': [filters: TaskFilters] }>()

const STATUSES: Array<{ value: TaskStatusFilter; label: string }> = [
  { value: 'todo', label: 'To do' },
  { value: 'in_progress', label: 'In progress' },
  { value: 'done', label: 'Done' },
]

const idGroups = computed<Array<{ name: string; title: string; key: IdFilterKey; choices: TaskFilterChoice[] }>>(() => {
  const groups: Array<{ name: string; title: string; key: IdFilterKey; choices: TaskFilterChoice[] }> = [
    { name: 'project', title: 'Projet', key: 'projectIds', choices: props.options.projects },
    { name: 'type', title: 'Type', key: 'typeIds', choices: props.options.types },
    { name: 'assignee', title: 'Assigné', key: 'assigneeIds', choices: props.options.assignees },
  ]
  if (props.options.teams !== undefined) {
    groups.push({ name: 'team', title: 'Équipe', key: 'teamIds', choices: props.options.teams })
  }
  return groups
})

/** Selected ids (restored from the session, for instance) that the choices no longer hold. */
function unknownIds(group: { key: IdFilterKey; choices: TaskFilterChoice[] }): number[] {
  return props.modelValue[group.key].filter((id) => !group.choices.some((choice) => choice.id === id))
}

function toggleId(key: IdFilterKey, id: number): void {
  emit('update:modelValue', toggleFilterValue(props.modelValue, key, id))
}

function toggleStatus(status: TaskStatusFilter): void {
  emit('update:modelValue', toggleFilterValue(props.modelValue, 'statuses', status))
}

function reset(): void {
  emit('update:modelValue', emptyTaskFilters())
}
</script>

<template>
  <div class="task-filter-bar" data-testid="task-filter-bar">
    <fieldset v-for="group in idGroups" :key="group.name" :data-testid="`task-filter-group-${group.name}`">
      <legend>{{ group.title }}</legend>
      <label v-for="choice in group.choices" :key="choice.id">
        <input
          type="checkbox"
          :data-testid="`task-filter-${group.name}-${choice.id}`"
          :checked="modelValue[group.key].includes(choice.id)"
          @click="toggleId(group.key, choice.id)"
        />
        {{ choice.name }}
      </label>
      <label v-for="id in unknownIds(group)" :key="`unknown-${id}`">
        <input type="checkbox" :data-testid="`task-filter-${group.name}-${id}`" checked @click="toggleId(group.key, id)" />
        #{{ id }} (introuvable)
      </label>
    </fieldset>
    <fieldset data-testid="task-filter-group-status">
      <legend>Statut</legend>
      <label v-for="status in STATUSES" :key="status.value">
        <input
          type="checkbox"
          :data-testid="`task-filter-status-${status.value}`"
          :checked="modelValue.statuses.includes(status.value)"
          @click="toggleStatus(status.value)"
        />
        {{ status.label }}
      </label>
    </fieldset>
    <button type="button" data-testid="task-filter-reset" :disabled="!hasActiveFilters(modelValue)" @click="reset">
      Réinitialiser les filtres
    </button>
  </div>
</template>

<style scoped>
.task-filter-bar {
  display: flex;
  flex-wrap: wrap;
  gap: 0.75rem;
  align-items: flex-start;
  margin: 0.5rem 0;
}
.task-filter-bar fieldset {
  display: flex;
  flex-wrap: wrap;
  gap: 0.5rem;
}
</style>
