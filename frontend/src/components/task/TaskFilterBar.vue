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
  gap: 10px;
  align-items: stretch;
  margin: 0 0 16px;
  padding: 10px 12px;
  background: var(--surface);
  border: 1px solid var(--border);
  border-radius: var(--radius-card);
}
.task-filter-bar fieldset {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 6px;
  border: 0;
  padding: 0 12px 0 0;
  margin: 0;
  border-right: 1px solid var(--border);
}
.task-filter-bar legend {
  float: left;
  padding: 0;
  margin-right: 4px;
  font-size: 11px;
  font-weight: 600;
  text-transform: uppercase;
  letter-spacing: 0.04em;
  color: var(--text-muted);
}
.task-filter-bar label {
  position: relative;
  flex-direction: row;
  align-items: center;
  gap: 6px;
  padding: 3px 10px;
  border: 1px solid var(--border-strong);
  border-radius: 999px;
  font-size: 12px;
  color: var(--text-secondary);
  cursor: pointer;
  user-select: none;
}
.task-filter-bar label:hover {
  background: var(--surface-hover);
}
.task-filter-bar label:has(input:checked) {
  background: var(--accent-soft);
  border-color: transparent;
  color: var(--accent-text);
  font-weight: 500;
}
.task-filter-bar label:focus-within {
  outline: 2px solid var(--accent);
  outline-offset: 1px;
}
.task-filter-bar input[type='checkbox'] {
  position: absolute;
  inset: 0;
  margin: 0;
  cursor: pointer;
  opacity: 0;
  width: 100%;
  height: 100%;
}
.task-filter-bar > button {
  margin-left: auto;
  align-self: center;
  border-color: transparent;
  background: transparent;
  color: var(--text-secondary);
}
</style>
