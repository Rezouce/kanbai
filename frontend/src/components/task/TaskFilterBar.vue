<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { emptyTaskFilters, hasActiveFilters, toggleFilterValue, type TaskFilters, type TaskStatusFilter } from '../../api/taskFilters'

/**
 * Reusable filter bar of the backlog, the Kanban and the closed sprints: presentational, the
 * filters live in the parent (v-model). The team group is shown only when `options.teams` is given
 * (closed sprints, where it means the current team of the task).
 *
 * Compact: one drop-down per filter (a `<details>`) whose button names the selected value, or
 * counts them; the choices stay in the DOM while closed. One drop-down is open at a time, and it
 * closes on a click outside or on Escape.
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

interface IdGroup {
  name: string
  title: string
  key: IdFilterKey
  choices: TaskFilterChoice[]
}

const props = defineProps<{ modelValue: TaskFilters; options: TaskFilterOptions }>()
const emit = defineEmits<{ 'update:modelValue': [filters: TaskFilters] }>()

const STATUSES: Array<{ value: TaskStatusFilter; label: string }> = [
  { value: 'todo', label: 'To do' },
  { value: 'in_progress', label: 'In progress' },
  { value: 'done', label: 'Done' },
]

const idGroups = computed<IdGroup[]>(() => {
  const groups: IdGroup[] = [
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
function unknownIds(group: IdGroup): number[] {
  return props.modelValue[group.key].filter((id) => !group.choices.some((choice) => choice.id === id))
}

/** Name of the single selected value, shown on the drop-down button; empty otherwise. */
function selectionLabel(group: IdGroup): string {
  const ids = props.modelValue[group.key]
  if (ids.length !== 1) {
    return ''
  }
  return group.choices.find((choice) => choice.id === ids[0])?.name ?? `#${ids[0]}`
}

const statusSelectionLabel = computed(() =>
  props.modelValue.statuses.length === 1
    ? (STATUSES.find((status) => status.value === props.modelValue.statuses[0])?.label ?? '')
    : '',
)

function toggleId(key: IdFilterKey, id: number): void {
  emit('update:modelValue', toggleFilterValue(props.modelValue, key, id))
}

function toggleStatus(status: TaskStatusFilter): void {
  emit('update:modelValue', toggleFilterValue(props.modelValue, 'statuses', status))
}

function reset(): void {
  emit('update:modelValue', emptyTaskFilters())
}

const bar = ref<HTMLElement | null>(null)

function dropdowns(): HTMLDetailsElement[] {
  return Array.from(bar.value?.querySelectorAll<HTMLDetailsElement>('details') ?? [])
}

/** Opening a drop-down closes the others. */
function onToggle(event: Event): void {
  const opened = event.target as HTMLDetailsElement
  if (!opened.open) {
    return
  }
  for (const details of dropdowns()) {
    if (details !== opened) {
      details.open = false
    }
  }
}

function onDocumentPointerDown(event: PointerEvent): void {
  for (const details of dropdowns()) {
    if (details.open && !details.contains(event.target as Node)) {
      details.open = false
    }
  }
}

function onKeydown(event: KeyboardEvent): void {
  if (event.key !== 'Escape') {
    return
  }
  const opened = dropdowns().find((details) => details.open)
  if (opened !== undefined) {
    opened.open = false
    opened.querySelector('summary')?.focus()
  }
}

onMounted(() => document.addEventListener('pointerdown', onDocumentPointerDown))
onBeforeUnmount(() => document.removeEventListener('pointerdown', onDocumentPointerDown))
</script>

<template>
  <div ref="bar" class="task-filter-bar" data-testid="task-filter-bar" @keydown="onKeydown">
    <span class="task-filter-bar__label">Filtres</span>
    <details
      v-for="group in idGroups"
      :key="group.name"
      class="task-filter-dropdown"
      :class="{ 'task-filter-dropdown--active': modelValue[group.key].length > 0 }"
      @toggle="onToggle"
    >
      <summary :data-testid="`task-filter-toggle-${group.name}`">
        <span class="task-filter-summary-text">
          {{ group.title }}<template v-if="selectionLabel(group)"> : {{ selectionLabel(group) }}</template>
        </span>
        <span v-if="modelValue[group.key].length > 1" class="task-filter-count">{{ modelValue[group.key].length }}</span>
      </summary>
      <fieldset class="task-filter-panel" :data-testid="`task-filter-group-${group.name}`">
        <legend>{{ group.title }}</legend>
        <p v-if="group.choices.length === 0 && unknownIds(group).length === 0" class="task-filter-empty">Aucun choix</p>
        <label v-for="choice in group.choices" :key="choice.id">
          <input
            type="checkbox"
            :data-testid="`task-filter-${group.name}-${choice.id}`"
            :checked="modelValue[group.key].includes(choice.id)"
            @click="toggleId(group.key, choice.id)"
          />
          <span>{{ choice.name }}</span>
        </label>
        <label v-for="id in unknownIds(group)" :key="`unknown-${id}`">
          <input type="checkbox" :data-testid="`task-filter-${group.name}-${id}`" checked @click="toggleId(group.key, id)" />
          <span>#{{ id }} (introuvable)</span>
        </label>
      </fieldset>
    </details>
    <details
      class="task-filter-dropdown"
      :class="{ 'task-filter-dropdown--active': modelValue.statuses.length > 0 }"
      @toggle="onToggle"
    >
      <summary data-testid="task-filter-toggle-status">
        <span class="task-filter-summary-text">
          Statut<template v-if="statusSelectionLabel"> : {{ statusSelectionLabel }}</template>
        </span>
        <span v-if="modelValue.statuses.length > 1" class="task-filter-count">{{ modelValue.statuses.length }}</span>
      </summary>
      <fieldset class="task-filter-panel" data-testid="task-filter-group-status">
        <legend>Statut</legend>
        <label v-for="status in STATUSES" :key="status.value">
          <input
            type="checkbox"
            :data-testid="`task-filter-status-${status.value}`"
            :checked="modelValue.statuses.includes(status.value)"
            @click="toggleStatus(status.value)"
          />
          <span>{{ status.label }}</span>
        </label>
      </fieldset>
    </details>
    <button
      type="button"
      class="task-filter-reset"
      data-testid="task-filter-reset"
      :disabled="!hasActiveFilters(modelValue)"
      @click="reset"
    >
      Réinitialiser
    </button>
  </div>
</template>

<style scoped>
.task-filter-bar {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
  align-items: center;
  margin: 0 0 12px;
}
.task-filter-bar__label {
  margin-right: 2px;
  font-size: 11px;
  font-weight: 600;
  text-transform: uppercase;
  letter-spacing: 0.04em;
  color: var(--text-muted);
}
.task-filter-dropdown {
  position: relative;
}
.task-filter-dropdown summary {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 3px 10px;
  border: 1px solid var(--border-strong);
  border-radius: 999px;
  background: var(--surface);
  font-size: 12px;
  color: var(--text-secondary);
  white-space: nowrap;
  cursor: pointer;
  user-select: none;
  list-style: none;
}
.task-filter-dropdown summary::-webkit-details-marker {
  display: none;
}
.task-filter-dropdown summary::after {
  content: '';
  flex: none;
  border-left: 4px solid transparent;
  border-right: 4px solid transparent;
  border-top: 4px solid currentColor;
  opacity: 0.7;
}
.task-filter-summary-text {
  max-width: 200px;
  overflow: hidden;
  text-overflow: ellipsis;
}
.task-filter-dropdown summary:hover {
  background: var(--surface-hover);
}
.task-filter-dropdown summary:focus-visible {
  outline: 2px solid var(--accent);
  outline-offset: 1px;
}
.task-filter-dropdown--active summary {
  background: var(--accent-soft);
  border-color: transparent;
  color: var(--accent-text);
  font-weight: 500;
}
.task-filter-count {
  flex: none;
  min-width: 16px;
  padding: 0 4px;
  border-radius: 999px;
  background: var(--accent);
  color: var(--surface);
  font-size: 10px;
  font-weight: 600;
  line-height: 16px;
  text-align: center;
}
.task-filter-panel {
  position: absolute;
  top: calc(100% + 4px);
  left: 0;
  z-index: 20;
  display: flex;
  flex-direction: column;
  gap: 1px;
  min-width: 180px;
  max-width: 300px;
  max-height: 320px;
  overflow-y: auto;
  margin: 0;
  padding: 4px;
  background: var(--surface);
  border: 1px solid var(--border);
  border-radius: var(--radius-card);
  box-shadow: var(--shadow-popover);
}
.task-filter-panel legend {
  position: absolute;
  width: 1px;
  height: 1px;
  overflow: hidden;
  clip: rect(0 0 0 0);
}
.task-filter-panel label {
  display: flex;
  flex-direction: row;
  align-items: center;
  gap: 8px;
  padding: 5px 8px;
  border-radius: 6px;
  font-size: 13px;
  color: var(--text);
  cursor: pointer;
  user-select: none;
}
.task-filter-panel label:hover {
  background: var(--surface-hover);
}
.task-filter-panel input[type='checkbox'] {
  margin: 0;
  cursor: pointer;
}
.task-filter-empty {
  margin: 0;
  padding: 5px 8px;
  font-size: 12px;
  color: var(--text-muted);
}
.task-filter-reset {
  min-height: 0;
  padding: 3px 8px;
  border-color: transparent;
  background: transparent;
  font-size: 12px;
  color: var(--text-secondary);
}
.task-filter-reset:disabled {
  display: none;
}
</style>
