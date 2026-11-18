<script setup lang="ts">
import { computed, onMounted, onUnmounted, provide, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import LoginView from './views/LoginView.vue'
import AppIcon, { type IconName } from './components/ui/AppIcon.vue'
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

// Sidebar grouping of the sections (presentation only; SECTIONS stays the single source).
const NAV_GROUPS: Array<{ title: string; keys: string[] }> = [
  { title: 'Travail', keys: ['backlog', 'kanban', 'closed-sprints'] },
  { title: 'Administration', keys: ['teams', 'developers', 'projects', 'task-types', 'invite'] },
  { title: 'Compte', keys: ['account'] },
]
const NAV_ICONS: Record<string, IconName> = {
  backlog: 'backlog',
  kanban: 'kanban',
  'closed-sprints': 'sprints',
  teams: 'teams',
  developers: 'developers',
  projects: 'projects',
  'task-types': 'types',
  account: 'settings',
  invite: 'invite',
}
const navGroups = computed(() =>
  NAV_GROUPS.map((group) => ({
    title: group.title,
    sections: SECTIONS.filter((section) => group.keys.includes(section.key)),
  })),
)
const developerInitials = computed(() =>
  (developer.value?.name ?? '')
    .split(/\s+/)
    .filter((part) => part !== '')
    .slice(0, 2)
    .map((part) => part[0].toUpperCase())
    .join(''),
)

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
  <div class="layout" :class="{ 'layout--app': developer && !isPublic }">
    <aside v-if="developer && !isPublic" class="sidebar">
      <div class="brand">
        <span class="brand__mark"><AppIcon name="layout" :size="18" /></span>
        <h1>Kanbai</h1>
      </div>

      <nav aria-label="Navigation principale" class="nav">
        <div v-for="group in navGroups" :key="group.title" class="nav__group">
          <p class="nav__title">{{ group.title }}</p>
          <ul>
            <li v-for="section in group.sections" :key="section.key">
              <RouterLink :to="section.path" :data-testid="`nav-${section.key}`">
                <AppIcon :name="NAV_ICONS[section.key]" />
                {{ section.label }}
              </RouterLink>
            </li>
          </ul>
        </div>
      </nav>
    </aside>

    <div class="workspace">
      <header v-if="developer && !isPublic" class="topbar">
        <h2 class="topbar__title" data-testid="section-title">{{ currentLabel }}</h2>
        <div class="team">
          <span class="visually-hidden">Équipe :</span>
          <strong class="visually-hidden" data-testid="selected-team">{{ selectedTeamName }}</strong>
          <span v-if="selectedTeamArchived" class="pill" data-testid="selected-team-archived">(archivée, consultation)</span>
          <select data-testid="team-switcher" aria-label="Changer d'équipe" :value="selectedTeamId ?? ''" @change="changeTeam">
            <option value="">Aucune équipe</option>
            <option v-for="team in activeTeams" :key="team.id" :value="team.id">{{ team.name }}</option>
            <optgroup v-if="archivedTeams.length > 0" label="Équipes archivées">
              <option v-for="team in archivedTeams" :key="team.id" :value="team.id">{{ team.name }}</option>
            </optgroup>
          </select>
          <span v-if="selectedTeamId === null" class="pill pill--accent" data-testid="team-invitation">Choisissez une équipe</span>
          <span v-if="teamError" role="alert">{{ teamError }}</span>
        </div>
        <div class="me">
          <span class="me__avatar" :title="developer.name" aria-hidden="true">{{ developerInitials }}</span>
          <button type="button" class="btn-ghost" data-testid="logout-button" @click="signOut">
            <AppIcon name="logout" />
            Se déconnecter
          </button>
        </div>
      </header>

      <main :class="{ 'main--public': !developer || isPublic }">
        <p v-if="sessionExpired && !developer" role="alert" data-testid="session-expired">Votre session a expiré ou votre compte a été désactivé</p>
        <div v-if="isPublic || (sessionChecked && !developer)" class="auth-card">
          <div class="brand brand--center">
            <span class="brand__mark"><AppIcon name="layout" :size="18" /></span>
            <span class="brand__name">Kanbai</span>
          </div>
          <RouterView v-if="isPublic" @logged-in="onLoggedIn" />
          <LoginView v-else @logged-in="onLoggedIn" />
        </div>
        <RouterView v-else-if="developer && sessionChecked" />
        <dl class="health">
          <div :class="`health__item health__item--${apiStatus}`">
            <dt>API</dt>
            <dd data-testid="api-status">{{ healthLabel(apiStatus) }}</dd>
          </div>
          <div :class="`health__item health__item--${databaseStatus}`">
            <dt>Base de données</dt>
            <dd data-testid="database-status">{{ healthLabel(databaseStatus) }}</dd>
          </div>
        </dl>
      </main>
    </div>
  </div>
</template>

<style scoped>
.layout {
  min-height: 100vh;
}
.layout--app {
  display: grid;
  grid-template-columns: 232px minmax(0, 1fr);
}

.sidebar {
  position: sticky;
  top: 0;
  height: 100vh;
  display: flex;
  flex-direction: column;
  gap: 20px;
  padding: 18px 12px;
  background: var(--surface);
  border-right: 1px solid var(--border);
  overflow-y: auto;
}
.brand {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 0 8px;
}
.brand--center {
  justify-content: center;
  margin-bottom: 20px;
}
.brand h1,
.brand__name {
  margin: 0;
  font-size: 18px;
  font-weight: 600;
}
.brand__mark {
  width: 32px;
  height: 32px;
  border-radius: 9px;
  background: var(--accent);
  color: var(--on-accent);
  display: inline-flex;
  align-items: center;
  justify-content: center;
}
.nav {
  display: flex;
  flex-direction: column;
  gap: 16px;
}
.nav__title {
  margin: 0 0 4px;
  padding: 0 10px;
  font-size: 11px;
  font-weight: 600;
  letter-spacing: 0.04em;
  text-transform: uppercase;
  color: var(--text-muted);
}
.nav ul {
  list-style: none;
  margin: 0;
  padding: 0;
  display: flex;
  flex-direction: column;
  gap: 2px;
}
.nav a {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 7px 10px;
  border-radius: var(--radius);
  color: var(--text-secondary);
  font-size: 13px;
  text-decoration: none;
}
.nav a:hover {
  background: var(--surface-hover);
  color: var(--text);
}
.nav a[aria-current='page'] {
  background: var(--accent-soft);
  color: var(--accent-text);
  font-weight: 600;
}

.topbar {
  position: sticky;
  top: 0;
  z-index: 20;
  display: flex;
  align-items: center;
  gap: 16px;
  padding: 12px 28px;
  background: var(--page);
  border-bottom: 1px solid var(--border);
}
.topbar__title {
  margin: 0;
  font-size: 18px;
  flex: 1;
}
.team {
  display: flex;
  align-items: center;
  gap: 8px;
  font-size: 13px;
}
.team select {
  min-width: 190px;
  font-weight: 500;
}
.me {
  display: flex;
  align-items: center;
  gap: 6px;
}
.me__avatar {
  width: 32px;
  height: 32px;
  border-radius: 50%;
  background: var(--tint-blue-bg);
  color: var(--tint-blue-fg);
  font-size: 12px;
  font-weight: 600;
  display: inline-flex;
  align-items: center;
  justify-content: center;
}

main {
  padding: 22px 28px 40px;
}
.main--public {
  min-height: 100vh;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 12px;
}
.auth-card {
  width: min(420px, 100%);
  background: var(--surface);
  border: 1px solid var(--border);
  border-radius: 16px;
  padding: 28px;
}

.health {
  display: flex;
  justify-content: flex-end;
  gap: 16px;
  margin: 28px 0 0;
}
.main--public .health {
  justify-content: center;
  margin: 0;
}
.health__item {
  display: flex;
  align-items: center;
  gap: 6px;
}
.health__item::before {
  content: '';
  width: 7px;
  height: 7px;
  border-radius: 50%;
  background: var(--text-muted);
}
.health__item--ok::before {
  background: var(--success);
}
.health__item--error::before {
  background: var(--danger);
}
.health dt,
.health dd {
  font-size: 11px;
  color: var(--text-muted);
}
.health dt::after {
  content: ' :';
}

@media (max-width: 860px) {
  .layout--app {
    grid-template-columns: 1fr;
  }
  .sidebar {
    position: static;
    height: auto;
  }
  .topbar {
    flex-wrap: wrap;
    padding: 12px 16px;
  }
  main {
    padding: 16px;
  }
}
</style>
