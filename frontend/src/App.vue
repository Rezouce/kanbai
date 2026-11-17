<script setup lang="ts">
import { computed, onMounted, onUnmounted, provide, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import LoginView from './views/LoginView.vue'
import { SECTIONS } from './router'
import { fetchHealth } from './api/health'
import { logout } from './api/auth'
import { onUnauthorized } from './api/http'
import { sessionViewFilters } from './api/taskFilters'
import {
  CURRENT_DEVELOPER_KEY,
  RELOAD_TEAMS_KEY,
  SELECTED_TEAM_ARCHIVED_KEY,
  SELECTED_TEAM_ID_KEY,
  fetchCurrentDeveloper,
  fetchSelectedTeamId,
  fetchTeams,
  selectTeam,
  type CurrentDeveloper,
  type TeamSummary,
} from './api/account'

const apiStatus = ref('loading')
const databaseStatus = ref('loading')
// TASK 188: French wording of the health statuses (any other value is shown as is).
const HEALTH_LABELS: Record<string, string> = { ok: 'disponible', error: 'indisponible', loading: 'vérification…', unknown: 'inconnu' }
function healthLabel(status: string): string {
  return Object.hasOwn(HEALTH_LABELS, status) ? HEALTH_LABELS[status] : status
}

const developer = ref<CurrentDeveloper | null>(null)
provide(CURRENT_DEVELOPER_KEY, developer)
const teams = ref<TeamSummary[]>([])
const selectedTeamId = ref<number | null>(null)
provide(SELECTED_TEAM_ID_KEY, selectedTeamId)
const activeTeams = computed(() => teams.value.filter((team) => !team.archived))
const archivedTeams = computed(() => teams.value.filter((team) => team.archived))
const selectedTeamArchived = computed(() => teams.value.find((team) => team.id === selectedTeamId.value)?.archived === true)
provide(SELECTED_TEAM_ARCHIVED_KEY, selectedTeamArchived)
const route = useRoute()
const router = useRouter()
const sessionChecked = ref(false)
const isPublic = computed(() => route.meta.public === true)
const teamError = ref('')
const sessionExpired = ref(false)

const currentLabel = computed(() => SECTIONS.find((section) => section.path === route.path)?.label ?? '')
const selectedTeamName = computed(() => teams.value.find((team) => team.id === selectedTeamId.value)?.name ?? '')

function applyTeams(allTeams: TeamSummary[], teamId: number | null): void {
  teams.value = allTeams
  // The server is the authority, but never keep a team that does not exist.
  selectedTeamId.value = allTeams.some((team) => team.id === teamId) ? teamId : null
}

/** Refreshes the header team list (TASK 189); errors are silent. */
async function reloadTeams(): Promise<void> {
  try {
    applyTeams(await fetchTeams({ includeArchived: true }), selectedTeamId.value)
  } catch {
    // The list keeps its previous content.
  }
}
provide(RELOAD_TEAMS_KEY, reloadTeams)

async function loadSession(): Promise<void> {
  try {
    developer.value = await fetchCurrentDeveloper()
    if (developer.value === null) {
      return
    }
    const [teamId, allTeams] = await Promise.all([fetchSelectedTeamId(), fetchTeams({ includeArchived: true })])
    applyTeams(allTeams, teamId)
  } catch {
    // Not connected or backend unreachable: no navigation is shown.
  } finally {
    sessionChecked.value = true
  }
}

function clearSession(): void {
  developer.value = null
  teams.value = []
  selectedTeamId.value = null
  teamError.value = ''
  sessionViewFilters.clear()
}

async function leaveSession(expired: boolean): Promise<void> {
  clearSession()
  sessionExpired.value = expired
  sessionChecked.value = true
  if (route.path !== '/login') {
    await router.push('/login')
  }
}

async function signOut(): Promise<void> {
  try {
    await logout()
  } catch {
    // The session is dropped on the client side anyway.
  }
  await leaveSession(false)
}

const stopUnauthorized = onUnauthorized(() => {
  // Only a session that was open is lost; the 401 of an anonymous start is expected.
  if (developer.value !== null) {
    void leaveSession(true)
  }
})
onUnmounted(stopUnauthorized)

async function onLoggedIn(): Promise<void> {
  sessionExpired.value = false
  await loadSession()
  if (route.path === '/login') {
    await router.push('/')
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
      <div v-if="developer && !isPublic" class="team">
        <span>Équipe :</span>
        <strong data-testid="selected-team">{{ selectedTeamName }}</strong>
        <span v-if="selectedTeamArchived" data-testid="selected-team-archived">(archivée, consultation)</span>
        <select data-testid="team-switcher" aria-label="Changer d'équipe" :value="selectedTeamId ?? ''" @change="changeTeam">
          <option value="">Aucune équipe</option>
          <option v-for="team in activeTeams" :key="team.id" :value="team.id">{{ team.name }}</option>
          <optgroup v-if="archivedTeams.length > 0" label="Équipes archivées">
            <option v-for="team in archivedTeams" :key="team.id" :value="team.id">{{ team.name }}</option>
          </optgroup>
        </select>
        <span v-if="selectedTeamId === null" data-testid="team-invitation">Choisissez une équipe</span>
        <span v-if="teamError" role="alert">{{ teamError }}</span>
        <button type="button" data-testid="logout-button" @click="signOut">Se déconnecter</button>
      </div>
    </header>

    <div class="body">
      <nav v-if="developer && !isPublic" aria-label="Navigation principale" class="nav">
        <ul>
          <li v-for="section in SECTIONS" :key="section.key">
            <RouterLink :to="section.path" :data-testid="`nav-${section.key}`">
              {{ section.label }}
            </RouterLink>
          </li>
        </ul>
      </nav>

      <main>
        <p v-if="sessionExpired && !developer" role="alert" data-testid="session-expired">Votre session a expiré ou votre compte a été désactivé</p>
        <RouterView v-if="isPublic" @logged-in="onLoggedIn" />
        <LoginView v-else-if="sessionChecked && !developer" @logged-in="onLoggedIn" />
        <template v-else-if="developer && sessionChecked">
          <h2 data-testid="section-title">{{ currentLabel }}</h2>
          <RouterView />
        </template>
        <dl>
          <dt>API</dt>
          <dd data-testid="api-status">{{ healthLabel(apiStatus) }}</dd>
          <dt>Base de données</dt>
          <dd data-testid="database-status">{{ healthLabel(databaseStatus) }}</dd>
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
.nav a { width: 100%; text-align: left; display: block; padding: 0.5rem 0.75rem; color: inherit; text-decoration: none; }
.nav a[aria-current='page'] { font-weight: 600; background: #eef2ff; }
main { flex: 1; padding: 1rem 1.5rem; }
</style>
