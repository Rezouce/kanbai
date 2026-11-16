<script setup lang="ts">
import { computed, inject, ref, watch, type Ref } from 'vue'
import { SELECTED_TEAM_ID_KEY } from '../api/account'
import { fetchClosedSprint, fetchClosedSprints, type ClosedSprintDetail, type ClosedSprintSummary } from '../api/sprints'
import { filtersToRouteQuery, sessionViewFilters, type TaskFilters } from '../api/taskFilters'
import TaskFilterBar from '../components/task/TaskFilterBar.vue'
import { useTaskFilterOptions } from '../components/task/useTaskFilterOptions'
import ClosedSprintView from '../components/sprint/ClosedSprintView.vue'

/**
 * Read-only consultation of the closed sprints of the team selected in the header: the list, most
 * recently closed first, and the opened sprint shown with ClosedSprintView.
 */
const shellTeamId = inject<Ref<number | null> | null>(SELECTED_TEAM_ID_KEY, null)

const filters = ref<TaskFilters>(sessionViewFilters.get('closed-sprints'))
const globalFilterOptions = useTaskFilterOptions({ teams: true })
let openedId: number | null = null

const opened = ref<ClosedSprintDetail | null>(null)

/** Global options plus the types at entry of the opened sprint (deleted ones included), TASK 168. */
const filterOptions = computed(() => {
  const types = [...globalFilterOptions.value.types]
  for (const type of opened.value?.types ?? []) {
    if (!types.some((known) => known.id === type.id)) types.push({ id: type.id, name: type.name })
  }
  return { ...globalFilterOptions.value, types }
})

const noTeam = ref(false)
const sprints = ref<ClosedSprintSummary[]>([])
const loading = ref(false)
const loadError = ref<string | null>(null)
const openError = ref<string | null>(null)

let listRequest = 0
let openRequest = 0

async function loadList(teamId: number | null): Promise<void> {
  const request = ++listRequest
  openRequest++
  openedId = null
  opened.value = null
  openError.value = null
  loadError.value = null
  sprints.value = []

  if (teamId === null) {
    noTeam.value = true
    loading.value = false
    return
  }

  noTeam.value = false
  loading.value = true
  try {
    const list = await fetchClosedSprints(teamId)
    if (request === listRequest) {
      sprints.value = list.sprints
    }
  } catch (e) {
    if (request === listRequest) {
      loadError.value = e instanceof Error ? e.message : 'Impossible de charger les sprints clôturés.'
    }
  } finally {
    if (request === listRequest) {
      loading.value = false
    }
  }
}

async function openSprint(sprintId: number): Promise<void> {
  const request = ++openRequest
  openedId = sprintId
  openError.value = null
  try {
    const detail = await fetchClosedSprint(sprintId, filters.value)
    if (request === openRequest) {
      opened.value = detail
    }
  } catch (e) {
    if (request === openRequest) {
      opened.value = null
      openError.value = e instanceof Error ? e.message : 'Impossible de charger le sprint.'
    }
  }
}

/** Meeting view of the sprint, carrying the active filters in the route query. */
function meetingLocation(sprintId: number) {
  return { name: 'sprint-meeting', params: { id: sprintId }, query: filtersToRouteQuery(filters.value) }
}

watch(filters, (value) => {
  sessionViewFilters.set('closed-sprints', value)
  if (openedId !== null) void openSprint(openedId)
})

if (shellTeamId !== null) {
  watch(shellTeamId, (teamId) => void loadList(teamId), { immediate: true })
} else {
  void loadList(null)
}
</script>

<template>
  <section data-testid="view-closed-sprints">
    <TaskFilterBar v-model="filters" :options="filterOptions" />

    <p v-if="noTeam" data-testid="closed-sprints-no-team">Aucune équipe sélectionnée.</p>
    <p v-else-if="loadError !== null" role="alert">{{ loadError }}</p>
    <p v-else-if="loading">Chargement…</p>
    <p v-else-if="sprints.length === 0" data-testid="closed-sprints-empty">Aucun sprint clôturé.</p>
    <ul v-else>
      <li v-for="sprint in sprints" :key="sprint.id" :data-testid="`closed-sprint-row-${sprint.id}`">
        <span>{{ sprint.name }}</span>
        <button type="button" :data-testid="`closed-sprint-open-${sprint.id}`" @click="openSprint(sprint.id)">Consulter</button>
        <RouterLink :to="meetingLocation(sprint.id)" :data-testid="`closed-sprint-meeting-${sprint.id}`">Vue de réunion</RouterLink>
      </li>
    </ul>

    <p v-if="openError !== null" role="alert">{{ openError }}</p>
    <ClosedSprintView v-if="opened !== null" :sprint="opened" />
  </section>
</template>
