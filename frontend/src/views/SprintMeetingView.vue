<script setup lang="ts">
import { ref, watch } from 'vue'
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

function filtersFromQuery(query: typeof route.query): Partial<TaskFilters> {
  return {
    projectIds: values(query.project).map(Number),
    typeIds: values(query.type).map(Number),
    assigneeIds: values(query.assignee).map(Number),
    teamIds: values(query.team).map(Number),
    statuses: values(query.status) as TaskStatusFilter[],
  }
}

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
    <MeetingReportView v-if="report !== null && error === null" :report="report" />
  </section>
</template>
