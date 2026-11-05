<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { fetchHealth } from './api/health'
import {
  fetchCurrentDeveloper,
  fetchSelectedTeamId,
  fetchTeams,
  selectTeam,
  type CurrentDeveloper,
  type TeamSummary,
} from './api/account'

const SECTIONS = [
  { key: 'backlog', label: 'Backlog' },
  { key: 'kanban', label: 'Kanban' },
  { key: 'closed-sprints', label: 'Sprints clôturés' },
  { key: 'teams', label: 'Équipes' },
  { key: 'projects', label: 'Projets' },
  { key: 'task-types', label: 'Types' },
  { key: 'account', label: 'Paramètres du compte' },
] as const

type SectionKey = (typeof SECTIONS)[number]['key']

const apiStatus = ref('loading')
const databaseStatus = ref('loading')

const developer = ref<CurrentDeveloper | null>(null)
const teams = ref<TeamSummary[]>([])
const selectedTeamId = ref<number | null>(null)
const currentSection = ref<SectionKey>('backlog')
const teamError = ref('')

const currentLabel = computed(() => SECTIONS.find((section) => section.key === currentSection.value)?.label ?? '')
const selectedTeamName = computed(() => teams.value.find((team) => team.id === selectedTeamId.value)?.name ?? '')

async function loadSession(): Promise<void> {
  try {
    developer.value = await fetchCurrentDeveloper()
    if (developer.value === null) {
      return
    }
    const [teamId, activeTeams] = await Promise.all([fetchSelectedTeamId(), fetchTeams()])
    teams.value = activeTeams
    selectedTeamId.value = teamId
  } catch {
    // Not connected or backend unreachable: no navigation is shown.
  }
}

async function changeTeam(event: Event): Promise<void> {
  const value = (event.target as HTMLSelectElement).value
  const teamId = value === '' ? null : Number(value)
  teamError.value = ''
  try {
    await selectTeam(teamId)
    selectedTeamId.value = teamId
  } catch {
    teamError.value = 'Impossible de changer d\'équipe.'
  }
}

onMounted(async () => {
  await Promise.all([
    (async () => {
      try {
        const health = await fetchHealth()
        apiStatus.value = health.status
        databaseStatus.value = health.database
      } catch {
        apiStatus.value = 'error'
        databaseStatus.value = 'unknown'
      }
    })(),
    loadSession(),
  ])
})
</script>

<template>
  <div class="layout">
    <header class="topbar">
      <h1>Kanbai</h1>
      <div v-if="developer" class="team">
        <span>Équipe :</span>
        <strong data-testid="selected-team">{{ selectedTeamName }}</strong>
        <select data-testid="team-switcher" aria-label="Changer d'équipe" :value="selectedTeamId ?? ''" @change="changeTeam">
          <option value="">Aucune équipe</option>
          <option v-for="team in teams" :key="team.id" :value="team.id">{{ team.name }}</option>
        </select>
        <span v-if="teamError" role="alert">{{ teamError }}</span>
      </div>
    </header>

    <div class="body">
      <nav v-if="developer" aria-label="Navigation principale" class="nav">
        <ul>
          <li v-for="section in SECTIONS" :key="section.key">
            <button
              type="button"
              :data-testid="`nav-${section.key}`"
              :aria-current="currentSection === section.key ? 'page' : undefined"
              @click="currentSection = section.key"
            >
              {{ section.label }}
            </button>
          </li>
        </ul>
      </nav>

      <main>
        <template v-if="developer">
          <h2 data-testid="section-title">{{ currentLabel }}</h2>
        </template>
        <dl>
          <dt>API</dt>
          <dd data-testid="api-status">{{ apiStatus }}</dd>
          <dt>Database</dt>
          <dd data-testid="database-status">{{ databaseStatus }}</dd>
        </dl>
      </main>
    </div>
  </div>
</template>

<style scoped>
.topbar { display: flex; align-items: center; gap: 2rem; padding: 0.5rem 1.5rem; border-bottom: 1px solid #ddd; }
.topbar h1 { margin: 0; font-size: 1.25rem; }
.team { display: flex; align-items: center; gap: 0.5rem; }
.body { display: flex; min-height: calc(100vh - 3rem); }
.nav { width: 14rem; padding: 1rem; border-right: 1px solid #ddd; }
.nav ul { list-style: none; margin: 0; padding: 0; }
.nav button { width: 100%; text-align: left; padding: 0.5rem 0.75rem; background: none; border: 0; cursor: pointer; }
.nav button[aria-current='page'] { font-weight: 600; background: #eef2ff; }
main { flex: 1; padding: 1rem 1.5rem; }
</style>
