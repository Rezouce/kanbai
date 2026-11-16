<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useRoute, type LocationQueryValue } from 'vue-router'
import { fetchMeetingReport, type MeetingReport } from '../api/sprints'
import type { TaskFilters, TaskStatusFilter } from '../api/taskFilters'
import MeetingReportView from '../components/sprint/MeetingReportView.vue'

/**
 * Manager meeting view of a closed sprint: the sprint is the route parameter and the active task
 * filters are the route query (project, type, assignee, team, status, repeatable), passed as is to
 * the API. Read only.
 */
const route = useRoute()

const report = ref<MeetingReport | null>(null)
const error = ref<string | null>(null)
const loading = ref(false)

let request = 0

function values(raw: LocationQueryValue | LocationQueryValue[] | undefined): string[] {
  return (Array.isArray(raw) ? raw : [raw]).filter((value): value is string => typeof value === 'string' && value !== '')
}

const STATUS_LABELS: Record<TaskStatusFilter, string> = { todo: 'To do', in_progress: 'In progress', done: 'Done' }

/** Strictly positive integers only: anything else would be refused by the API (422). */
function ids(raw: LocationQueryValue | LocationQueryValue[] | undefined): number[] {
  return values(raw)
    .filter((value) => /^[1-9]\d*$/.test(value))
    .map(Number)
}

function statuses(raw: LocationQueryValue | LocationQueryValue[] | undefined): TaskStatusFilter[] {
  return values(raw).filter((value): value is TaskStatusFilter => Object.hasOwn(STATUS_LABELS, value))
}

function filtersFromQuery(query: typeof route.query): TaskFilters {
  return {
    projectIds: ids(query.project),
    typeIds: ids(query.type),
    assigneeIds: ids(query.assignee),
    teamIds: ids(query.team),
    statuses: statuses(query.status),
  }
}

const activeFilters = computed(() => filtersFromQuery(route.query))

/** Name of a value known from the rows of the report, else its id. */
const activeFilterLabels = computed<string[]>(() => {
  const filters = activeFilters.value
  const rows = report.value?.rows ?? []
  const nameOf = (id: number, known: Array<{ id: number; name: string } | undefined>): string =>
    known.find((entry) => entry?.id === id)?.name ?? `#${id}`
  const team = report.value?.sprint.team
  return [
    ...filters.projectIds.map((id) => `Projet : ${nameOf(id, rows.map((row) => row.project))}`),
    ...filters.typeIds.map((id) => `Type : ${nameOf(id, rows.map((row) => row.type))}`),
    ...filters.assigneeIds.map((id) => `Assigné : ${nameOf(id, rows.flatMap((row) => row.assignees))}`),
    ...filters.teamIds.map((id) => `Équipe : ${nameOf(id, [team])}`),
    ...filters.statuses.map((status) => `Statut : ${STATUS_LABELS[status]}`),
  ]
})

async function load(sprintId: number, filters: Partial<TaskFilters>): Promise<void> {
  const current = ++request
  loading.value = true
  error.value = null
  try {
    const result = await fetchMeetingReport(sprintId, filters)
    if (current === request) report.value = result
  } catch (e) {
    if (current === request) {
      report.value = null
      error.value = e instanceof Error ? e.message : 'Impossible de charger la vue de réunion.'
    }
  } finally {
    if (current === request) loading.value = false
  }
}

watch(
  () => [route.params.id, route.query] as const,
  () => {
    if (route.name !== 'sprint-meeting') return
    report.value = null
    void load(Number(route.params.id), filtersFromQuery(route.query))
  },
  { immediate: true },
)
</script>

<template>
  <section data-testid="view-sprint-meeting">
    <h1>Vue de réunion</h1>
    <p v-if="error !== null" role="alert">{{ error }}</p>
    <p v-else-if="loading && report === null">Chargement…</p>
    <div v-if="activeFilterLabels.length > 0">
      <ul data-testid="meeting-active-filters">
        <li v-for="label in activeFilterLabels" :key="label">{{ label }}</li>
      </ul>
      <RouterLink :to="{ name: 'sprint-meeting', params: { id: route.params.id } }" data-testid="meeting-clear-filters">Voir sans filtre</RouterLink>
    </div>
    <MeetingReportView v-if="report !== null && error === null" :report="report" />
  </section>
</template>
